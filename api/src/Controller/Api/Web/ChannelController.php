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

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ChannelAccountListResource;
use App\Api\Resource\ChannelAccountResource;
use App\Api\Resource\ChannelLinkResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Channel\ChannelLinkTokens;
use App\Channel\ChannelRegistry;
use App\Dto\ChannelLinkRequest;
use App\Dto\Web\ChannelAccountRequest;
use App\Entity\ChannelAccount;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Message\ChannelInbound;
use App\Message\ChannelPrivateNotice;
use App\Repository\ChannelAccountRepository;
use App\Security\FreshAuthentication;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The accounts of messaging apps tied to the signed-in account. A link is never asked from here:
 * it starts from a message written to the bot, and this is where the person confirms it is theirs.
 */
#[Route('/api/web/channels', name: 'api_web_channels_', defaults: ['_format' => 'json'])]
final class ChannelController extends AbstractController
{
    public function __construct(
        private readonly ChannelLinkTokens $tokens,
        private readonly ChannelAccountRepository $accounts,
        private readonly ChannelRegistry $registry,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly FreshAuthentication $freshAuthentication,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_channel_link')]
        private readonly RateLimiterFactory $linkLimiter,
        private readonly TranslatorInterface $translator,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/link', name: 'link_show', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The account of a messaging app the token would link', content: new OA\JsonContent(ref: new Model(type: ChannelLinkResource::class)))]
    #[OA\Response(response: 404, description: '`link_expired`: the link was used, is older than ten minutes or never existed', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function show(#[MapQueryParameter] string $token, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->linkLimiter, (string) $user->getId());

        // shown, not spent: the page may load again after the person proved who they are
        $pending = $this->tokens->peek($token) ?? throw new ApiProblemException(Response::HTTP_NOT_FOUND, 'link_expired');

        return $this->json(new ChannelLinkResource($pending->channel, $pending->user->displayName));
    }

    #[Route('/link', name: 'link_confirm', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The account of the messaging app is linked', content: new OA\JsonContent(ref: new Model(type: ChannelAccountResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: linking an account that will read the memory needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 404, description: '`link_expired`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`already_linked`: that account belongs to someone else, who must unlink it first', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: 'Validation failed', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function confirm(#[MapRequestPayload] ChannelLinkRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        // before the token is spent: a stale session must not burn it
        $this->freshAuthentication->require();
        $this->rateLimit->consume($this->linkLimiter, (string) $user->getId());

        $pending = $this->tokens->consume($payload->token) ?? throw new ApiProblemException(Response::HTTP_NOT_FOUND, 'link_expired');

        $account = $this->accounts->findOneByExternal($pending->channel, $pending->user->id);
        if (null !== $account && $account->getUser() !== $user) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_linked');
        }

        if (null === $account) {
            $account = new ChannelAccount($user, $pending->channel, $pending->user->id, $pending->user->displayName);
            $this->em->persist($account);
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                // two confirmations of two links of the same account, at the same instant
                throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_linked');
            }
            $this->audit->record(AuditAction::CHANNEL_LINKED, $user, target: new AuditTarget('channel', $account->getId(), $account->getDisplayName()), context: ['channel' => $account->getChannel()]);
        }

        // said in the app, then the message that was waiting gets its answer there
        $this->bus->dispatch(new ChannelPrivateNotice($pending->channel, $pending->user->id, $this->translator->trans('channel.link.done', [], null, $user->getLocale())));
        if (null !== $pending->parked) {
            $this->bus->dispatch(new ChannelInbound($pending->parked->replayed()));
        }

        return $this->json($this->present($account));
    }

    #[Route('/accounts', name: 'accounts', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The accounts of messaging apps linked to the account', content: new OA\JsonContent(ref: new Model(type: ChannelAccountListResource::class)))]
    public function accounts(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new ChannelAccountListResource(array_map($this->present(...), $this->accounts->findBy(['user' => $user], ['linkedAt' => 'ASC', 'id' => 'ASC']))));
    }

    #[Route('/accounts/{id}', name: 'account_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The account is unlinked: what it writes is no longer answered')]
    #[OA\Response(response: 404, description: 'No such linked account', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function delete(ChannelAccount $account, #[CurrentUser] User $user): Response
    {
        // someone else's account answers like one that does not exist
        if ($account->getUser() !== $user) {
            throw $this->createNotFoundException();
        }

        $target = new AuditTarget('channel', $account->getId(), $account->getDisplayName());
        $this->em->remove($account);
        $this->em->flush();
        $this->audit->record(AuditAction::CHANNEL_UNLINKED, $user, target: $target, context: ['channel' => $account->getChannel()]);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/accounts/{id}', name: 'account_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The linked account with its new settings', content: new OA\JsonContent(ref: new Model(type: ChannelAccountResource::class)))]
    #[OA\Response(response: 404, description: 'No such linked account', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: 'Validation failed', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function update(ChannelAccount $account, #[MapRequestPayload] ChannelAccountRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        if ($account->getUser() !== $user) {
            throw $this->createNotFoundException();
        }

        $account->setNotifications($payload->notifications);
        $this->em->flush();

        return $this->json($this->present($account));
    }

    private function present(ChannelAccount $account): ChannelAccountResource
    {
        return new ChannelAccountResource(
            $account->getId() ?? throw new \LogicException('A stored account has an id.'),
            $account->getChannel(),
            $account->getDisplayName(),
            $account->getLinkedAt()->format(\DATE_ATOM),
            $this->registry->isActive($account->getChannel()),
            $account->receivesNotifications(),
        );
    }
}
