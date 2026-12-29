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

namespace App\Controller\Api\Web;

use App\Ai\MessageSubmitter;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\ToolApprovalResolver;
use App\Api\Presenter\ConversationPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ApprovalDecisionResource;
use App\Api\Resource\BulkConversationResultResource;
use App\Api\Resource\ConversationDetailResource;
use App\Api\Resource\ConversationListResource;
use App\Api\Resource\ConversationPageResource;
use App\Api\Resource\ConversationSummaryResource;
use App\Api\Resource\MessagePageResource;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Attachment\AttachmentException;
use App\Attachment\AttachmentRequestHandler;
use App\Conversation\ConversationBulkProcessor;
use App\Dto\CliApprovalDecisionRequest;
use App\Dto\Web\BulkConversationRequest;
use App\Dto\Web\EditMessageRequest;
use App\Dto\Web\RegenerateRequest;
use App\Dto\Web\WebMessageRequest;
use App\Entity\Conversation;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ApprovalStatus;
use App\Enum\ConversationBulkAction;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TierSurface;
use App\Mercure\UserEventPublisher;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\NotificationRepository;
use App\Repository\ProjectRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Repository\ToolApprovalRequestRepository;
use App\Schedule\TaskRunQuote;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\AI\Platform\Message\Role;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The web conversation API: App\Ai\MessageSubmitter / ToolApprovalResolver underneath, JSON on top. Live updates come
 * from Mercure (`user/{id}` and `user/{id}/conversation/{id}/events`), not from these answers.
 *
 * A refused guard answers a 409 problem+json whose `code` is: `read_only` (scheduled conversation), `turn_in_progress`,
 * `not_editable`, `not_regenerable`, `already_resolved`.
 */
#[Route('/api/web/conversations', name: 'api_web_conversations_', defaults: ['_format' => 'json'])]
final class ConversationController extends AbstractController
{
    private const int MAX_PAGE_SIZE = 100;

    // the LLM-cost operations are bounded per user, same window as the CLI's device_message
    public function __construct(
        private readonly ConversationPresenter $presenter,
        private readonly MessageSubmitter $messageSubmitter,
        private readonly ConfiguredTiers $configuredTiers,
        private readonly ConversationRepository $conversationRepository,
        private readonly ProjectRepository $projectRepository,
        private readonly ViolationFactory $violations,
        private readonly RateLimitGuard $rateLimit,
        private readonly ScheduledTaskRunRepository $taskRuns,
        private readonly AttachmentRequestHandler $attachmentRequests,
        #[Autowire(service: 'limiter.web_message')]
        private readonly RateLimiterFactory $messageLimiter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'One page of recents, plus the favourites on the first page', content: new OA\JsonContent(ref: new Model(type: ConversationListResource::class)))]
    public function list(
        #[CurrentUser] User $user,
        NotificationRepository $notifications,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $offset = 0,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1, 'max_range' => self::MAX_PAGE_SIZE])] int $limit = ConversationRepository::PAGE_SIZE,
    ): JsonResponse {
        // one row over the page: cheaper than a second COUNT
        $rows = $this->conversationRepository->searchByOwner($user, favorite: false, limit: $limit + 1, offset: $offset, type: null);

        return $this->json(new ConversationListResource(
            0 === $offset ? $this->presenter->summaries($this->conversationRepository->findFavoritesByOwner($user)) : [],
            $this->presenter->summaries(\array_slice($rows, 0, $limit)),
            \count($rows) > $limit,
            $this->conversationRepository->countUnreadByOwner($user),
            $notifications->countAttentionByOwner($user),
        ));
    }

    /**
     * The listing: every conversation in one flat list, favourites and scheduled channels included.
     */
    #[Route('/all', name: 'all', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'One page of the active or archived conversations matching `q`', content: new OA\JsonContent(ref: new Model(type: ConversationPageResource::class)))]
    public function all(
        #[CurrentUser] User $user,
        #[MapQueryParameter] string $q = '',
        #[MapQueryParameter] bool $archived = false,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $offset = 0,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1, 'max_range' => self::MAX_PAGE_SIZE])] int $limit = ConversationRepository::PAGE_SIZE,
    ): JsonResponse {
        $rows = $this->conversationRepository->searchByOwner($user, $q, limit: $limit + 1, offset: $offset, type: null, archived: $archived);

        return $this->json(new ConversationPageResource(
            $this->presenter->summaries(\array_slice($rows, 0, $limit)),
            \count($rows) > $limit,
            $this->conversationRepository->countByOwner($user, $q, $archived),
        ));
    }

    /**
     * A uuid that is unknown, someone else's or not concerned by the action comes back in `skipped`,
     * without saying which.
     */
    #[Route('/bulk', name: 'bulk', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'What the action was applied to', content: new OA\JsonContent(ref: new Model(type: BulkConversationResultResource::class)))]
    #[OA\Response(response: 429, description: 'Too many bulk actions', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function bulk(
        #[MapRequestPayload] BulkConversationRequest $payload,
        #[CurrentUser] User $user,
        ConversationBulkProcessor $processor,
        #[Autowire(service: 'limiter.web_bulk')] RateLimiterFactory $bulkLimiter,
    ): JsonResponse {
        $this->rateLimit->consume($bulkLimiter, (string) $user->getId());

        $project = ConversationBulkAction::MOVE === $payload->action ? $this->ownedProject($payload->projectId, $user) : null;

        return $this->json($processor->apply($user, $payload->action, $payload->uuids, $project));
    }

    /**
     * @param list<UploadedFile> $attachments
     */
    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new conversation, already awaiting its reply', content: new OA\JsonContent(ref: new Model(type: ConversationDetailResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function create(
        #[MapRequestPayload] WebMessageRequest $payload,
        #[CurrentUser] User $user,
        #[MapUploadedFile] array $attachments = [],
    ): JsonResponse {
        $this->rateLimit->consume($this->messageLimiter, (string) $user->getId());

        $quote = $this->quoteOf($payload, $user);
        $content = $this->attachmentRequests->content($payload->message, $attachments);
        // a result produced by a private model is first talked about on that model, not a public one
        $tier = $this->configuredTiers->resolve($payload->tier ?? $quote?->run->getTask()?->getModel(), TierSurface::WEB);
        $prepared = $this->attachmentRequests->prepare($attachments, $tier);

        $project = null;
        if (null !== $payload->projectId) {
            $project = $this->projectRepository->findOneByIdAndOwner($payload->projectId, $user)
                ?? throw $this->violations->unprocessable('project_id', 'This value is not valid.', $payload->projectId);
        }

        // a project lists its conversations and lends them its context: neither fits one meant to vanish
        if ($payload->temporary && $project instanceof Project) {
            throw $this->violations->unprocessable('temporary', 'This value is not valid.', true);
        }

        try {
            $conversation = $this->messageSubmitter->startConversation($content, $user, $tier->name, $project, $payload->reasoning, attachments: $prepared, temporary: $payload->temporary, quote: $quote);
        } catch (AttachmentException $e) {
            throw $this->attachmentRequests->problem($e);
        }

        return $this->json($this->presenter->detail($conversation, $user), Response::HTTP_CREATED);
    }

    #[Route('/{uuid}', name: 'show', requirements: ['uuid' => Requirement::UUID], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The conversation with its latest messages and pending approvals', content: new OA\JsonContent(ref: new Model(type: ConversationDetailResource::class)))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation, #[CurrentUser] User $user): JsonResponse
    {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        // a GET stays free of side effects: the SPA marks the conversation read through POST …/read
        return $this->json($this->presenter->detail($conversation, $user));
    }

    #[Route('/{uuid}/messages', name: 'messages', requirements: ['uuid' => Requirement::UUID], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'A page of messages older than `before`, oldest first', content: new OA\JsonContent(ref: new Model(type: MessagePageResource::class)))]
    public function messages(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])] ?int $before = null,
    ): JsonResponse {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        return $this->json($this->presenter->messages($conversation, $before));
    }

    /**
     * @param list<UploadedFile> $attachments
     */
    #[Route('/{uuid}/messages', name: 'append', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 202, description: 'The message is queued for the worker')]
    #[OA\Response(response: 409, description: '`read_only`: a scheduled or terminal conversation', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function append(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[MapRequestPayload] WebMessageRequest $payload,
        #[CurrentUser] User $user,
        #[MapUploadedFile] array $attachments = [],
    ): Response {
        $this->denyAccessUnlessGranted('OWNER', $conversation);
        if ($conversation->isReadOnly()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'read_only');
        }
        // a result is quoted when a conversation starts, not added to one
        if (null !== $payload->taskRunId) {
            throw $this->violations->unprocessable('task_run_id', 'This value is not valid.', $payload->taskRunId);
        }
        $this->rateLimit->consume($this->messageLimiter, (string) $user->getId());

        $content = $this->attachmentRequests->content($payload->message, $attachments);
        $tier = $this->configuredTiers->resolve($payload->tier ?? $conversation->getModel(), TierSurface::WEB);
        $prepared = $this->attachmentRequests->prepare($attachments, $tier);

        try {
            $this->messageSubmitter->appendMessage($this->idOf($conversation), $content, $user->getId(), $tier->name, $payload->reasoning ?? $conversation->getReasoning(), $prepared);
        } catch (AttachmentException $e) {
            throw $this->attachmentRequests->problem($e);
        }

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    #[Route('/{uuid}/messages/{id}', name: 'edit', requirements: ['uuid' => Requirement::UUID, 'id' => Requirement::DIGITS], methods: ['PUT'])]
    #[OA\Response(response: 202, description: 'The last user message is replaced and its answer regenerated')]
    #[OA\Response(response: 409, description: '`read_only`, `turn_in_progress` or `not_editable` (only the last user message can be edited)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function edit(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        int $id,
        #[MapRequestPayload] EditMessageRequest $payload,
        #[CurrentUser] User $user,
        ChatMessageRepository $chatMessageRepository,
    ): Response {
        $this->denyAccessUnlessGranted('OWNER', $conversation);
        if ($conversation->isReadOnly()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'read_only');
        }
        if (Role::User->value === $chatMessageRepository->findLastRole($conversation)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'turn_in_progress');
        }
        // the id is client-supplied, so the editable row is re-derived rather than trusted
        if ($id !== $chatMessageRepository->findLastUserMessage($conversation)?->getId()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_editable');
        }
        $this->rateLimit->consume($this->messageLimiter, (string) $user->getId());

        if (!$this->messageSubmitter->replaceLastUserMessage($this->idOf($conversation), $user->getId(), trim($payload->content))) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_editable');
        }

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    #[Route('/{uuid}/stop', name: 'stop', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The running turn is asked to stop')]
    #[OA\Response(response: 409, description: '`read_only`: a terminal conversation is stopped from its terminal', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function stop(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation, ChatCancellation $cancellation): void
    {
        $this->denyAccessUnlessGranted('OWNER', $conversation);
        self::refuseATerminal($conversation);

        $cancellation->request($this->idOf($conversation));
    }

    #[Route('/{uuid}/regenerate', name: 'regenerate', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 202, description: 'The last answer is queued for regeneration')]
    #[OA\Response(response: 409, description: '`read_only` (scheduled or terminal conversation) or `not_regenerable`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many messages', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function regenerate(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] RegenerateRequest $payload = new RegenerateRequest(),
    ): Response {
        $this->denyAccessUnlessGranted('OWNER', $conversation);
        if ($conversation->isReadOnly()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'read_only');
        }
        if (null !== $payload->tier && null === $this->configuredTiers->get($payload->tier, TierSurface::WEB)) {
            throw $this->violations->unprocessable('tier', 'This value is not valid.', $payload->tier);
        }
        $this->rateLimit->consume($this->messageLimiter, (string) $user->getId());

        if (!$this->messageSubmitter->regenerateLastResponse($this->idOf($conversation), $user->getId(), $payload->tier)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_regenerable');
        }

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    // an assistant reply streaming in bumps lastActivityAt past lastReadAt, so the SPA pings this
    // while the conversation is open and visible; body-less so navigator.sendBeacon can send it
    #[Route('/{uuid}/read', name: 'read', requirements: ['uuid' => Requirement::UUID], methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The conversation is marked read')]
    public function read(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation, UserEventPublisher $userEventPublisher, NotificationRepository $notifications, #[CurrentUser] User $user): void
    {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        $wasUnread = $conversation->isUnread();

        $conversation->markRead();
        $this->conversationRepository->persistReadMark($conversation);
        // before any event, so the badge each one carries already ignores what this reading cleared
        $notificationsRead = $notifications->markReadForConversation($conversation) > 0;

        // only when it *was* unread: the published event makes the client ping again, and an
        // unconditional publish would make the two bounce off each other forever
        if ($wasUnread) {
            $userEventPublisher->conversationActivity($conversation, false);
        }

        // the same guard for the inbox: what the conversation said is read with it
        if ($notificationsRead) {
            $userEventPublisher->notification($user);
        }
    }

    /**
     * A key left out is left unchanged; `project_id: null` detaches. A scheduled conversation
     * ignores `favorite` and `project_id`, and can be archived like any other.
     */
    #[Route('/{uuid}', name: 'update', requirements: ['uuid' => Requirement::UUID], methods: ['PATCH'])]
    #[OA\RequestBody(content: new OA\JsonContent(properties: [
        new OA\Property(property: 'title', type: 'string', maxLength: 255),
        new OA\Property(property: 'favorite', type: 'boolean'),
        new OA\Property(property: 'project_id', type: 'integer', nullable: true),
        new OA\Property(property: 'archived', type: 'boolean'),
    ]))]
    #[OA\Response(response: 200, description: 'The updated conversation', content: new OA\JsonContent(ref: new Model(type: ConversationSummaryResource::class)))]
    #[OA\Response(response: 409, description: '`temporary`: a temporary conversation has no title, favourite or project', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function update(
        Request $request,
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        #[CurrentUser] User $user,
        ValidatorInterface $validator,
        EntityManagerInterface $em,
        UserEventPublisher $userEventPublisher,
    ): JsonResponse {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        // no title, favourite or project: each would put it in a list
        if ($conversation->isTemporary()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'temporary');
        }

        $data = $request->getPayload()->all();
        $violations = $validator->validate($data, new Assert\Collection(fields: [
            'title' => new Assert\Optional([new Assert\Type('string'), new Assert\NotBlank(normalizer: 'trim'), new Assert\Length(max: 255)]),
            'favorite' => new Assert\Optional(new Assert\Type('bool')),
            'project_id' => new Assert\Optional(new Assert\Type('int')),
            'archived' => new Assert\Optional(new Assert\Type('bool')),
        ]));
        if ($violations->count() > 0) {
            throw $this->violations->fromList($data, $violations);
        }

        $changed = false;

        if (!$conversation->isScheduled()) {
            if (\array_key_exists('favorite', $data)) {
                $conversation->setFavorite($data['favorite']);
                $this->conversationRepository->persistFavoriteMark($conversation);
                $changed = true;
            }

            if (\array_key_exists('project_id', $data)) {
                $conversation->setProject($this->ownedProject($data['project_id'], $user));
                $this->conversationRepository->persistProjectMark($conversation);
                $changed = true;
            }
        }

        if (\array_key_exists('archived', $data) && $data['archived'] !== $conversation->isArchived()) {
            $conversation->setArchivedAt($data['archived'] ? new \DateTimeImmutable() : null);
            $this->conversationRepository->persistArchiveMark($conversation);
            $changed = true;
        }

        if (\array_key_exists('title', $data)) {
            $conversation->setTitle(trim($data['title']));
            // a manually-chosen title is final: stop GenerateConversationTitleHandler from ever
            // overwriting it if the LLM generation is still in flight
            $conversation->setTitlePending(false);
            $em->flush();
            $changed = true;
        }

        if ($changed) {
            $userEventPublisher->conversationUpdated($conversation);
        }

        return $this->json($this->presenter->summary($conversation));
    }

    #[Route('/{uuid}', name: 'delete', requirements: ['uuid' => Requirement::UUID], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The conversation is deleted')]
    public function delete(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        EntityManagerInterface $em,
        UserEventPublisher $userEventPublisher,
    ): void {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        // captured before removal: the entity is gone when the sidebar is told
        $conversationId = $this->idOf($conversation);
        $owner = $conversation->getOwner();

        $em->remove($conversation);
        $em->flush();

        if ($owner instanceof User) {
            $userEventPublisher->conversationRemoved($conversationId, $owner);
        }
    }

    #[Route('/{uuid}/approvals/{id}', name: 'approval', requirements: ['uuid' => Requirement::UUID, 'id' => Requirement::DIGITS], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The decision is recorded', content: new OA\JsonContent(ref: new Model(type: ApprovalDecisionResource::class)))]
    #[OA\Response(response: 409, description: '`read_only` (a terminal conversation: its approvals are decided in the terminal) or `already_resolved`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function approval(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        int $id,
        #[MapRequestPayload] CliApprovalDecisionRequest $payload,
        #[CurrentUser] User $user,
        ToolApprovalRequestRepository $approvalRepository,
        ToolApprovalResolver $resolver,
    ): Response {
        $this->denyAccessUnlessGranted('OWNER', $conversation);
        self::refuseATerminal($conversation);

        $request = $approvalRepository->find($id);
        if (null === $request || $request->getConversation() !== $conversation) {
            throw $this->createNotFoundException('No matching approval request.');
        }
        if (ApprovalStatus::PENDING !== $request->getStatus()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_resolved');
        }

        $decided = 'approve' === $payload->decision
            ? $resolver->approve($request, $payload->remember, $user->getId())
            : $resolver->deny($request);
        if (!$decided) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_resolved');
        }

        return $this->json(new ApprovalDecisionResource($request->getStatus()->value));
    }

    // what runs on a machine is decided on that machine: a browser session never drives a terminal's turn
    private static function refuseATerminal(Conversation $conversation): void
    {
        if ($conversation->isCli()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'read_only');
        }
    }

    private function ownedProject(?int $projectId, User $user): ?Project
    {
        if (null === $projectId) {
            return null;
        }

        return $this->projectRepository->findOneByIdAndOwner($projectId, $user)
            ?? throw $this->violations->unprocessable('project_id', 'This value is not valid.', $projectId);
    }

    /**
     * The result a new conversation asks about: the owner's own run, one that delivered a text.
     */
    private function quoteOf(WebMessageRequest $payload, User $user): ?TaskRunQuote
    {
        if (null === $payload->taskRunId) {
            return null;
        }

        $run = $this->taskRuns->findOneByIdAndOwner($payload->taskRunId, $user) ?? throw new NotFoundHttpException();
        // a run still going, a silent one and a failure have no result to ask about, and the question is the point
        if (ScheduledTaskRunStatus::SUCCESS !== $run->getStatus() || '' === trim((string) $run->getOutput()) || '' === trim($payload->message)) {
            throw $this->violations->unprocessable('task_run_id', 'This value is not valid.', $payload->taskRunId);
        }
        if ($payload->temporary) {
            throw $this->violations->unprocessable('temporary', 'This value is not valid.', true);
        }

        return TaskRunQuote::of($run);
    }

    private function idOf(Conversation $conversation): int
    {
        $id = $conversation->getId();
        \assert(null !== $id);

        return $id;
    }
}
