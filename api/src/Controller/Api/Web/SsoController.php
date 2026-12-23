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
use App\Api\Resource\ProblemResource;
use App\Api\Resource\SsoLinkResource;
use App\Api\Resource\SsoProviderListResource;
use App\Api\Resource\SsoProviderResource;
use App\Api\Resource\UserIdentityListResource;
use App\Api\Resource\UserIdentityResource;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Entity\UserIdentity;
use App\Enum\AuditAction;
use App\Repository\PasskeyRepository;
use App\Repository\UserIdentityRepository;
use App\Security\FreshAuthentication;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoLoginIntent;
use App\Security\Sso\SsoProviderRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Sign-in through the SSO providers of the configuration. `start` and `callback` are browser navigations, not API
 * calls: they answer with a redirect, to the provider or back to the login page with an `sso_error` code.
 * The callback is really handled by `SsoAuthenticator`, in the firewall, before it gets here.
 */
#[Route('/api/web', name: 'api_web_sso_', defaults: ['_format' => 'json'])]
final class SsoController extends AbstractController
{
    public function __construct(
        private readonly SsoProviderRegistry $providers,
        private readonly UserIdentityRepository $identities,
        private readonly PasskeyRepository $passkeys,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        private readonly FreshAuthentication $freshAuthentication,
        #[Autowire(service: 'limiter.web_sso_start')]
        private readonly RateLimiterFactory $startLimiter,
    ) {
    }

    #[Route('/login/sso', name: 'providers', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The SSO providers an operator set up, for the login page', content: new OA\JsonContent(ref: new Model(type: SsoProviderListResource::class)))]
    public function providers(): JsonResponse
    {
        return $this->json(new SsoProviderListResource(array_map(
            static fn ($p): SsoProviderResource => new SsoProviderResource($p->id(), $p->label(), $p->icon()),
            $this->providers->configured(),
        )));
    }

    #[Route('/login/sso/{provider}', name: 'start', requirements: ['provider' => '[a-z0-9][a-z0-9-]*'], methods: ['GET'])]
    #[OA\Parameter(name: 'redirect', in: 'query', description: 'A path of the SPA to land on after signing in', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'remember', in: 'query', description: '`1` keeps the session open for a week', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'reauth', in: 'query', description: '`1` asks the provider to authenticate the person again', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 302, description: 'To the provider, or back to `/login?sso_error=<code>`')]
    public function start(string $provider, Request $request): Response
    {
        $intent = new SsoLoginIntent(
            $provider,
            SsoLoginIntent::safeRedirect($request->query->get('redirect')),
            '1' === $request->query->get('remember'),
            '1' === $request->query->get('reauth'),
        );

        try {
            $this->rateLimit->consume($this->startLimiter, (string) $request->getClientIp());
        } catch (ApiProblemException) {
            return new RedirectResponse(SsoLoginIntent::failureUrl(SsoException::THROTTLED, $intent));
        }

        $sso = $this->providers->get($provider);
        if (null === $sso) {
            return new RedirectResponse(SsoLoginIntent::failureUrl(SsoException::FAILED, $intent));
        }

        try {
            $response = $sso->start($request, $intent->reauth);
        } catch (SsoException $e) {
            return new RedirectResponse(SsoLoginIntent::failureUrl($e->errorCode(), $intent));
        }

        // stored once the provider agreed to start: a refused start leaves nothing behind
        $intent->store($request->getSession());

        return $response;
    }

    #[Route('/login/sso/{provider}/callback', name: 'callback', requirements: ['provider' => '[a-z0-9][a-z0-9-]*'], methods: ['GET'])]
    #[OA\Response(response: 302, description: 'Back to the SPA: the page the person was going to, or `/login?sso_error=<code>`')]
    public function callback(): Response
    {
        // SsoAuthenticator answers every request on this path; reaching the controller means it did not
        return new RedirectResponse(SsoLoginIntent::failureUrl(SsoException::FAILED, null));
    }

    #[Route('/me/identities', name: 'identities', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The SSO identities attached to the account', content: new OA\JsonContent(ref: new Model(type: UserIdentityListResource::class)))]
    public function identities(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new UserIdentityListResource(array_map($this->present(...), $this->identities->findAllForUser($user))));
    }

    /**
     * Attaching is asked here, by the account itself, and never by a link someone could be sent: the provider's
     * answer comes back to the same callback as a sign-in.
     */
    #[Route('/me/identities/{provider}/link', name: 'identity_link', requirements: ['provider' => '[a-z0-9][a-z0-9-]*'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Where to send the browser so the person signs in at the provider; it comes back to `/profile/security`, with `?sso_error=<code>` on a failure', content: new OA\JsonContent(ref: new Model(type: SsoLinkResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: attaching a way to sign in needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 404, description: 'No such provider is set up', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: 'The provider could not be reached (an `sso_*` code)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function link(string $provider, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->startLimiter, (string) $request->getClientIp());

        $sso = $this->providers->get($provider) ?? throw $this->createNotFoundException();

        try {
            // the person types their credentials at the provider again: an identity that merely happens to be
            // signed in there, in this browser, is never attached unseen
            $response = $sso->start($request, true);
        } catch (SsoException $e) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, $e->errorCode());
        }

        (new SsoLoginIntent($provider, SsoLoginIntent::PROFILE_SECURITY, reauth: true, linkUserId: $user->getId()))->store($request->getSession());

        return $this->json(new SsoLinkResource($response->getTargetUrl()));
    }

    #[Route('/me/identities/{id}', name: 'identity_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The identity is detached from the account')]
    #[OA\Response(response: 403, description: '`reauth_required`: removing a way to sign in needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`last_login_method`: it is the only way left to sign in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function delete(UserIdentity $identity, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        if ($identity->getUser() !== $user) {
            throw $this->createAccessDeniedException();
        }
        $this->freshAuthentication->require();

        // detaching the last way in would lock the person out
        if (!$user->hasPassword() && 0 === $this->passkeys->count(['user' => $user]) && $this->identities->count(['user' => $user]) < 2) {
            throw new ApiProblemException(409, 'last_login_method', 'This is your only way to sign in: set a password or add a passkey first.');
        }

        $provider = (string) $identity->getProvider();
        $this->em->remove($identity);
        $this->em->flush();
        $audit->record(AuditAction::IDENTITY_UNLINKED, $user, context: ['provider' => $provider]);
    }

    private function present(UserIdentity $identity): UserIdentityResource
    {
        $provider = $this->providers->get((string) $identity->getProvider());

        return new UserIdentityResource(
            (int) $identity->getId(),
            (string) $identity->getProvider(),
            $provider?->label() ?? (string) $identity->getProvider(),
            $identity->getEmail(),
            $identity->getCreatedAt()?->format(\DATE_ATOM),
            $identity->getLastUsedAt()?->format(\DATE_ATOM),
        );
    }
}
