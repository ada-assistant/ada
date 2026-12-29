<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller\Api;

use App\Ai\CliOrigin;
use App\Ai\MessageSubmitter;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Tier\ConfiguredTiers;
use App\Api\Presenter\ConversationPresenter;
use App\Api\Presenter\MessagePresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\Cli\CliCompactResource;
use App\Api\Resource\Cli\CliConversationListResource;
use App\Api\Resource\Cli\CliConversationResource;
use App\Api\Resource\Cli\CliConversationStartedResource;
use App\Api\Resource\Cli\CliConversationSummaryResource;
use App\Api\Resource\Cli\CliMercureResource;
use App\Api\Resource\Cli\CliWebVisibilityResource;
use App\Api\Resource\ProblemResource;
use App\Attachment\AttachmentException;
use App\Attachment\AttachmentRequestHandler;
use App\Cli\CurrentDevice;
use App\Cli\DeviceConversationGuard;
use App\Dto\CliMessageRequest;
use App\Dto\CliStartRequest;
use App\Dto\CliWebVisibilityRequest;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\TierSurface;
use App\Memory\WorkingMemoryRefresher;
use App\Mercure\DeviceMercureTokenFactory;
use App\Mercure\UserEventPublisher;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\AI\Platform\Message\Role;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The CLI's own chat API — opens/continues a device-linked conversation, reusing
 * App\Ai\MessageSubmitter exactly as the web conversation API does. A conversation
 * created here is the terminal's: the web app neither lists nor reads it until its owner
 * shares it from here (`POST …/web-visibility`), and only the linked device may act on it.
 */
#[Route('/api/cli/conversations', name: 'api_cli_conversations_')]
final class CliConversationController extends AbstractController
{
    // start()/append()/compact() are the LLM-cost operations — show()/stop() stay unbounded
    // (a GET and a cheap cancellation flag write carry no such cost)
    public function __construct(
        private readonly CurrentDevice $currentDevice,
        private readonly DeviceConversationGuard $deviceGuard,
        private readonly MessageSubmitter $messageSubmitter,
        private readonly RateLimitGuard $rateLimit,
        private readonly ConfiguredTiers $configuredTiers,
        private readonly ChatMessageRepository $chatMessageRepository,
        private readonly ConversationRepository $conversationRepository,
        private readonly MessagePresenter $messagePresenter,
        private readonly ConversationPresenter $conversationPresenter,
        private readonly ChatCancellation $cancellation,
        private readonly DeviceMercureTokenFactory $tokenFactory,
        private readonly WorkingMemoryRefresher $workingMemoryRefresher,
        private readonly AttachmentRequestHandler $attachmentRequests,
        #[Autowire(service: 'limiter.device_message')]
        private readonly RateLimiterFactory $messageLimiter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Parameter(name: 'limit', in: 'query', description: 'How many conversations to return, 1 to 50', schema: new OA\Schema(type: 'integer', default: 20, minimum: 1, maximum: 50))]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Parameter(name: 'workspace', in: 'query', required: false, description: 'Only the conversations started in this folder: the SHA-256 the CLI sent as `workspace` when it started them', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'The conversations linked to this device, most recent activity first', content: new OA\JsonContent(ref: new Model(type: CliConversationListResource::class)))]
    public function list(#[MapQueryParameter] int $limit = 20, #[MapQueryParameter] ?string $workspace = null): JsonResponse
    {
        $device = $this->currentDevice->requireDevice();
        // anything that is not a hash matches nothing, like a folder no conversation was started in
        $conversations = $this->conversationRepository->findRecentByDevice($device, clamp($limit, 1, 50), $workspace);

        return $this->json(new CliConversationListResource(array_map($this->summary(...), $conversations)));
    }

    /**
     * @param list<UploadedFile> $attachments
     */
    #[Route('', name: 'start', methods: ['POST'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 201, description: 'The conversation is started and its first message queued', content: new OA\JsonContent(ref: new Model(type: CliConversationStartedResource::class)))]
    #[OA\Response(response: 422, description: 'A blank message without files, or a refused file (type, size, count, an image on a tier without vision): the whole batch is refused', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function start(
        #[MapRequestPayload] CliStartRequest $payload,
        #[CurrentUser] User $user,
        #[MapUploadedFile] array $attachments = [],
    ): JsonResponse {
        $device = $this->currentDevice->requireDevice();
        $session = $this->currentDevice->requireSessionIfSent();
        $this->rateLimit->consume($this->messageLimiter, (string) $device->getPublicId());

        $content = $this->attachmentRequests->content($payload->message, $attachments);
        $tier = $this->configuredTiers->resolve($payload->tier, TierSurface::CLI);
        $prepared = $this->attachmentRequests->prepare($attachments, $tier);
        // an older CLI sends one prompt only
        $prompt = $tier->compactPrompt && '' !== trim((string) $payload->promptCompact) ? (string) $payload->promptCompact : $payload->prompt;

        try {
            $conversation = $this->messageSubmitter->startConversation($content, $user, $tier->name, null, $payload->reasoning, new CliOrigin($device, $prompt, $payload->context, session: $session, workspaceKey: $payload->workspace), attachments: $prepared);
        } catch (AttachmentException $e) {
            throw $this->attachmentRequests->problem($e);
        }
        $privacy = $tier->privacy;

        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $subscription = $this->tokenFactory->forConversation($device, $conversationId, $session);

        return $this->json(new CliConversationStartedResource(
            (string) $conversation->getUuid(),
            $conversationId,
            $privacy->value,
            new CliMercureResource($subscription->jwt, $subscription->topics),
            true,
            $tier->name,
            $conversation->getReasoning(),
        ), Response::HTTP_CREATED);
    }

    /**
     * @param list<UploadedFile> $attachments
     */
    #[Route('/{uuid}/messages', name: 'append', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 202, description: 'The message is queued for the worker')]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: 'A blank message without files, or a refused file (type, size, count, an image on a tier without vision): the whole batch is refused', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function append(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[MapRequestPayload] CliMessageRequest $payload,
        #[CurrentUser] User $user,
        #[MapUploadedFile] array $attachments = [],
    ): Response {
        $device = $this->deviceGuard->requireOwn($conversation);
        $this->rateLimit->consume($this->messageLimiter, (string) $device->getPublicId());
        $this->deviceGuard->bindToCurrentSession($conversation);

        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $content = $this->attachmentRequests->content($payload->message, $attachments);
        $tier = $this->configuredTiers->resolve($payload->tier ?? $conversation->getModel(), TierSurface::CLI);
        $prepared = $this->attachmentRequests->prepare($attachments, $tier);
        $reasoning = $payload->reasoning ?? $conversation->getReasoning();

        try {
            $this->messageSubmitter->appendMessage($conversationId, $content, $user->getId(), $tier->name, $reasoning, $prepared);
        } catch (AttachmentException $e) {
            throw $this->attachmentRequests->problem($e);
        }

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    #[Route('/{uuid}', name: 'show', requirements: ['uuid' => Requirement::UUID], methods: ['GET'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The conversation with its recent messages and pending approvals', content: new OA\JsonContent(ref: new Model(type: CliConversationResource::class)))]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation): JsonResponse
    {
        $device = $this->deviceGuard->requireOwn($conversation);

        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $messages = $this->messagePresenter->presentAll($this->chatMessageRepository->findRecentForDisplay($conversation));
        $approvals = $this->conversationPresenter->pendingApprovals($conversation, $conversation->getOwner()?->getLocale());

        $subscription = $this->tokenFactory->forConversation($device, $conversationId, $this->currentDevice->requireSessionIfSent());

        return $this->json(new CliConversationResource(
            (string) $conversation->getUuid(),
            $conversationId,
            $conversation->getTitle(),
            $conversation->getModel(),
            $conversation->getReasoning(),
            $this->configuredTiers->resolveFor($conversation)->privacy->value,
            $messages,
            $approvals,
            Role::User->value === $this->chatMessageRepository->findLastRole($conversation),
            new CliMercureResource($subscription->jwt, $subscription->topics),
            $conversation->getContextTokens(),
            $this->deviceGuard->isOpenElsewhere($conversation),
            $conversation->getWorkspaceKey(),
            $conversation->isWebVisible(),
        ));
    }

    // synchronous on purpose: one memory-model call (bounded by http_timeout), no worker involved.
    // Not activity — see ConversationRunner::runTurn() for why a fold never moves lastActivityAt.
    #[Route('/{uuid}/compact', name: 'compact', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The older messages were folded into the conversation summary (`folded` is 0 when there was nothing to fold)', content: new OA\JsonContent(ref: new Model(type: CliCompactResource::class)))]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: 'A turn is running (`turn_in_progress`)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many requests', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function compact(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation): JsonResponse
    {
        $device = $this->deviceGuard->requireOwn($conversation);
        if (Role::User->value === $this->chatMessageRepository->findLastRole($conversation)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'turn_in_progress', 'A turn is running: wait for the answer before compacting.');
        }
        $this->rateLimit->consume($this->messageLimiter, (string) $device->getPublicId());

        return $this->json(new CliCompactResource($this->workingMemoryRefresher->compact($conversation)));
    }

    #[Route('/{uuid}/stop', name: 'stop', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 204, description: 'The running turn is asked to stop')]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function stop(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation): void
    {
        $this->deviceGuard->requireOwn($conversation);

        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $this->cancellation->request($conversationId);
    }

    // the one way a terminal conversation reaches the web app, and the way back: the owner's own gesture, here
    #[Route('/{uuid}/web-visibility', name: 'web_visibility', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'Whether the web app now lists and reads this conversation', content: new OA\JsonContent(ref: new Model(type: CliWebVisibilityResource::class)))]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function webVisibility(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[MapRequestPayload] CliWebVisibilityRequest $payload,
        EntityManagerInterface $entityManager,
        UserEventPublisher $userEventPublisher,
    ): JsonResponse {
        $this->deviceGuard->requireOwn($conversation);

        $owner = $conversation->getOwner();
        $conversationId = $conversation->getId();
        \assert($owner instanceof User && null !== $conversationId);

        if ($payload->visible !== $conversation->isWebVisible()) {
            $conversation->setWebVisible($payload->visible);
            $entityManager->flush();
            // an open browser learns it at once, in both directions
            $payload->visible ? $userEventPublisher->conversationUpdated($conversation) : $userEventPublisher->conversationRemoved($conversationId, $owner);
        }

        return $this->json(new CliWebVisibilityResource($conversation->isWebVisible()));
    }

    private function summary(Conversation $conversation): CliConversationSummaryResource
    {
        $id = $conversation->getId();
        \assert(null !== $id);

        return new CliConversationSummaryResource(
            (string) $conversation->getUuid(),
            $id,
            $conversation->getTitle(),
            $conversation->isTitlePending(),
            $conversation->getModel(),
            $conversation->getLastActivityAt()?->format(\DATE_ATOM),
            $conversation->getCreatedAt()?->format(\DATE_ATOM),
            $conversation->getWorkspaceKey(),
            $conversation->isWebVisible(),
        );
    }
}
