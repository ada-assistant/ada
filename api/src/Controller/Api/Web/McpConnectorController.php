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

use App\Api\Presenter\IntegrationPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\McpAuthorizeResource;
use App\Api\Resource\McpConnectorDetailResource;
use App\Api\Resource\McpConnectorListResource;
use App\Api\Resource\McpConnectorResource;
use App\Api\Resource\McpProbeResource;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Dto\Web\McpAuthorizeRequest;
use App\Dto\Web\McpConnectorRequest;
use App\Dto\Web\McpConnectorSettingsRequest;
use App\Dto\Web\McpPermissionsRequest;
use App\Dto\Web\McpProbeRequest;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\McpAuthMode;
use App\Enum\McpOAuthClientMode;
use App\Enum\PolicyDecision;
use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Mcp\Exception\McpException;
use App\Mcp\McpProbe;
use App\Mcp\McpSnapshotRefresher;
use App\Mcp\OAuth\OAuthAuthorizer;
use App\Mcp\OAuth\OAuthException;
use App\Repository\McpConnectorRepository;
use App\Security\FreshAuthentication;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/api/web/connectors', name: 'api_web_connectors_', defaults: ['_format' => 'json'])]
final class McpConnectorController extends AbstractController
{
    // `mcp_<slug>_<tool>` must stay under the 64 characters a model API accepts for a tool name
    private const int SLUG_MAX_LENGTH = 24;

    // set by the transport or by the protocol: letting a user override them would break the connection
    private const array RESERVED_HEADERS = ['host', 'content-length', 'content-type', 'accept', 'connection', 'transfer-encoding', 'mcp-session-id', 'mcp-protocol-version'];

    public function __construct(
        private readonly IntegrationPresenter $presenter,
        private readonly McpSnapshotRefresher $refresher,
        private readonly McpProbe $prober,
        private readonly OAuthAuthorizer $authorizer,
        private readonly GuardedFetcher $fetcher,
        private readonly McpConnectorRepository $connectors,
        private readonly ViolationFactory $violations,
        private readonly SluggerInterface $slugger,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        private readonly FreshAuthentication $freshAuthentication,
        private readonly AuditLogger $audit,
        #[Autowire(service: 'limiter.web_source_check')]
        private readonly RateLimiterFactory $sourceCheckLimiter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s MCP connectors (host only: the URL, header values and tokens are secrets)', content: new OA\JsonContent(ref: new Model(type: McpConnectorListResource::class)))]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new McpConnectorListResource(array_map($this->presenter->mcpConnector(...), $this->connectors->findByOwner($user))));
    }

    #[Route('/probe', name: 'probe', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'What the MCP endpoint asks for (OAuth or nothing); nothing is saved', content: new OA\JsonContent(ref: new Model(type: McpProbeResource::class)))]
    #[OA\Response(response: 422, description: '`probe_failed`: the endpoint could not be reached', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function probe(#[MapRequestPayload] McpProbeRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        try {
            $detected = $this->prober->detect(trim($payload->url));
        } catch (SourceFetchException $e) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'probe_failed', $e->getReason());
        }

        return $this->json(new McpProbeResource($detected['auth'], $detected['registration']));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new connector. Unless it signs in with OAuth right away, it has answered a tool discovery', content: new OA\JsonContent(ref: new Model(type: McpConnectorResource::class)))]
    public function create(#[MapRequestPayload] McpConnectorRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        if ('' === trim((string) $payload->url)) {
            throw $this->violations->unprocessable('url', 'This value should not be blank.');
        }

        $connector = (new McpConnector())->setOwner($user)->setSlug($this->uniqueSlug($user, $payload->label));
        $this->apply($connector, $payload);

        // an OAuth-now connector has nothing to read until the user signed in
        if (McpAuthMode::OAUTH_NOW !== $connector->getAuthMode()) {
            $this->violations->probe(fn () => $this->refresher->refresh($connector), 'url', 'mcp_connector.flash.invalid_connector');
        }

        $this->em->persist($connector);
        $this->em->flush();
        $this->record(AuditAction::CONNECTOR_CREATED, $connector);

        return $this->json($this->presenter->mcpConnector($connector), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The connector with its discovered tools and what each one is allowed to do', content: new OA\JsonContent(ref: new Model(type: McpConnectorDetailResource::class)))]
    public function show(McpConnector $connector): JsonResponse
    {
        return $this->json($this->presenter->mcpConnectorDetail($connector));
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The updated connector; a missing `url`, header value or client secret keeps the stored one. A new address or authentication signs the connector out', content: new OA\JsonContent(ref: new Model(type: McpConnectorResource::class)))]
    public function update(McpConnector $connector, #[MapRequestPayload] McpConnectorRequest $payload): JsonResponse
    {
        $before = [$connector->getUrl(), $connector->getAuthMode(), $connector->getHeaders()];
        $this->apply($connector, $payload);
        $connectionChanged = $before !== [$connector->getUrl(), $connector->getAuthMode(), $connector->getHeaders()];

        if ($before[0] !== $connector->getUrl() || $before[1] !== $connector->getAuthMode()) {
            // tokens and discovery belong to the server they were issued by
            $connector->setTokens(null, null, null)->setOauthMetadata(null);
            if (McpOAuthClientMode::DYNAMIC === $connector->getOauthClientMode()) {
                $connector->setOauthClientId(null)->setOauthClientSecret(null);
            }
        }

        if ($connectionChanged && McpAuthMode::OAUTH_NOW !== $connector->getAuthMode()) {
            // read on a throwaway copy: a rejected address must not mark the stored connector as failing
            $probe = $this->copyForProbe($connector);
            $this->violations->probe(fn () => $this->refresher->refresh($probe), 'url', 'mcp_connector.flash.invalid_connector');
            $connector->setToolsSnapshot($probe->getToolsSnapshot())->setInstructions($probe->getInstructions());
            $connector->recordSync($probe->getLastCheckedAt() ?? new \DateTimeImmutable(), $probe->getLastError(), $probe->getItemCount());
        }
        $this->em->flush();
        $this->record(AuditAction::CONNECTOR_UPDATED, $connector);

        return $this->json($this->presenter->mcpConnector($connector));
    }

    #[Route('/{id}/refresh', name: 'refresh', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The connector detail with a fresh tool list', content: new OA\JsonContent(ref: new Model(type: McpConnectorDetailResource::class)))]
    #[OA\Response(response: 422, description: '`refresh_failed`: the server did not answer; the reason is stored on the connector', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function refresh(McpConnector $connector, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        try {
            $this->refresher->refresh($connector);
        } catch (McpException $e) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'refresh_failed', $e->reason());
        }
        $this->em->flush();

        return $this->json($this->presenter->mcpConnectorDetail($connector));
    }

    #[Route('/{id}/permissions', name: 'permissions', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The connector detail with the new permissions', content: new OA\JsonContent(ref: new Model(type: McpConnectorDetailResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: asking less often before a tool runs needs a login less than 15 minutes old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function permissions(McpConnector $connector, #[MapRequestPayload] McpPermissionsRequest $payload): JsonResponse
    {
        $known = array_column($connector->getToolsSnapshot() ?? [], 'name');
        $permissions = array_map(PolicyDecision::from(...), $connector->getToolPermissions());

        $readOnlyDefault = null === $payload->readOnlyDefault ? $connector->getReadOnlyDefault() : PolicyDecision::from($payload->readOnlyDefault);
        $writeDefault = null === $payload->writeDefault ? $connector->getWriteDefault() : PolicyDecision::from($payload->writeDefault);
        // a tool that runs unasked also runs on a scheduled turn: as for a device, that is worth a fresh login
        $widens = self::loosens($connector->getReadOnlyDefault(), $readOnlyDefault) || self::loosens($connector->getWriteDefault(), $writeDefault);

        foreach ($payload->tools ?? [] as $name => $decision) {
            if (!\in_array($name, $known, true)) {
                throw $this->violations->unprocessable('tools', 'This value is not valid.', $name);
            }
            $widens = $widens || self::loosens($permissions[$name] ?? null, PolicyDecision::from($decision));
            $permissions[$name] = PolicyDecision::from($decision);
        }
        if ($widens) {
            $this->freshAuthentication->require();
        }

        $connector->setToolPermissions($permissions)->setReadOnlyDefault($readOnlyDefault)->setWriteDefault($writeDefault);
        $this->em->flush();
        $this->record(AuditAction::CONNECTOR_PERMISSIONS_CHANGED, $connector);

        return $this->json($this->presenter->mcpConnectorDetail($connector));
    }

    #[Route('/{id}/settings', name: 'settings', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The connector with its new settings', content: new OA\JsonContent(ref: new Model(type: McpConnectorResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: opening a connector to the terminal needs a login less than 15 minutes old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function settings(McpConnector $connector, #[MapRequestPayload] McpConnectorSettingsRequest $payload): JsonResponse
    {
        $changed = $payload->allowTerminal !== $connector->isAllowTerminal();
        // what a terminal reads may steer the model: lending it the account's tokens is worth a fresh login
        if ($changed && $payload->allowTerminal) {
            $this->freshAuthentication->require();
        }

        $connector->setAllowTerminal($payload->allowTerminal);
        $this->em->flush();
        if ($changed) {
            $this->audit->record(AuditAction::CONNECTOR_UPDATED, $connector->getOwner(), target: new AuditTarget('connector', $connector->getId(), $connector->getLabel()), context: ['allow_terminal' => $payload->allowTerminal]);
        }

        return $this->json($this->presenter->mcpConnector($connector));
    }

    // a tool with no choice of its own is judged against the strictest one
    private static function loosens(?PolicyDecision $from, PolicyDecision $to): bool
    {
        $rank = static fn (?PolicyDecision $decision): int => match ($decision) {
            PolicyDecision::ALLOW => 2,
            PolicyDecision::ASK_USER => 1,
            PolicyDecision::DENY, null => 0,
        };

        return $rank($to) > $rank($from);
    }

    #[Route('/{id}/authorize', name: 'authorize', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'Where to send the browser so the user signs in to the connector; it comes back to the callback', content: new OA\JsonContent(ref: new Model(type: McpAuthorizeResource::class)))]
    #[OA\Response(response: 422, description: '`oauth_discovery_failed`, `oauth_registration_unavailable`, `oauth_registration_failed` or `oauth_client_required`: the server cannot be signed in to yet', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function authorize(McpConnector $connector, #[MapRequestPayload] McpAuthorizeRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        if (!$connector->getAuthMode()->usesOAuth()) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'oauth_not_enabled');
        }

        try {
            $url = $this->authorizer->begin($connector, $user, $payload->returnTo);
        } catch (OAuthException $e) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, $e->errorCode, $e->getMessage());
        }
        $this->em->flush();

        return $this->json(new McpAuthorizeResource($url));
    }

    #[Route('/oauth/callback', name: 'oauth_callback', methods: ['GET'])]
    #[OA\Response(response: 302, description: 'Back to the SPA: the connector page (or the `return_to` of the authorization) with `connected=1`, or `oauth_error=<code>` when signing in failed')]
    public function callback(Request $request, #[CurrentUser] ?User $user): RedirectResponse
    {
        // public in security.yaml: a missing session sends the user to the login page rather than a JSON 401
        if (null === $user) {
            return new RedirectResponse('/login?'.http_build_query(['redirect' => '/settings/connectors']));
        }

        $state = (string) $request->query->get('state', '');
        if ($request->query->has('error')) {
            $connector = $this->authorizer->abort($user, $state);

            return $this->back($connector, null, 'oauth_error', 'access_denied' === $request->query->get('error') ? 'access_denied' : 'oauth_failed');
        }

        try {
            $done = $this->authorizer->complete($user, (string) $request->query->get('code', ''), $state);
        } catch (OAuthException $e) {
            return $this->back(null, null, 'oauth_error', $e->errorCode);
        }

        $connector = $done['connector'];
        try {
            $this->refresher->refresh($connector);
        } catch (McpException) {
            // the sign-in itself worked: the failed read is recorded on the connector and shown there
        }
        $this->em->flush();
        $this->record(AuditAction::CONNECTOR_AUTHORIZED, $connector);

        return $this->back($connector, $done['return_to'], 'connected', '1');
    }

    #[Route('/{id}/disconnect', name: 'disconnect', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 200, description: 'The connector, signed out', content: new OA\JsonContent(ref: new Model(type: McpConnectorResource::class)))]
    public function disconnect(McpConnector $connector): JsonResponse
    {
        $this->revoke($connector);
        $connector->setTokens(null, null, null);
        // a client registered on the fly belongs to this sign-in: the next one registers again
        if (McpOAuthClientMode::DYNAMIC === $connector->getOauthClientMode()) {
            $connector->setOauthClientId(null)->setOauthClientSecret(null);
        }
        $this->em->flush();
        $this->record(AuditAction::CONNECTOR_DISCONNECTED, $connector);

        return $this->json($this->presenter->mcpConnector($connector));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'connector')]
    #[OA\Response(response: 204, description: 'The connector is deleted')]
    public function delete(McpConnector $connector): void
    {
        $target = new AuditTarget('connector', $connector->getId(), $connector->getLabel());
        $this->em->remove($connector);
        $this->em->flush();
        $this->audit->record(AuditAction::CONNECTOR_DELETED, $connector->getOwner(), target: $target);
    }

    // the routes are all the owner's (OWNER voter, or the pending sign-in of the session's user)
    private function record(AuditAction $action, McpConnector $connector): void
    {
        $this->audit->record($action, $connector->getOwner(), target: new AuditTarget('connector', $connector->getId(), $connector->getLabel()));
    }

    private function apply(McpConnector $connector, McpConnectorRequest $payload): void
    {
        $previousMode = $connector->getOauthClientMode();
        $mode = $payload->authMode->usesOAuth() ? ($payload->oauthClientMode ?? McpOAuthClientMode::DYNAMIC) : null;
        $connector
            ->setLabel(trim($payload->label))
            ->setAuthMode($payload->authMode)
            ->setPrivacy($payload->privacy)
            ->setOauthClientMode($mode);

        if ('' !== trim((string) $payload->url)) {
            $connector->setUrl(trim((string) $payload->url));
        }
        if (McpOAuthClientMode::MANUAL === $mode) {
            if ('' !== trim((string) $payload->oauthClientId)) {
                $connector->setOauthClientId(trim((string) $payload->oauthClientId));
            }
            if ('' !== (string) $payload->oauthClientSecret) {
                $connector->setOauthClientSecret($payload->oauthClientSecret);
            }
        } elseif ($previousMode !== $mode) {
            // a registration made for another way of signing in is not this connector's any more
            $connector->setOauthClientId(null)->setOauthClientSecret(null);
        }
        if (null !== $payload->headers) {
            $connector->setHeaders($this->mergeHeaders($connector->getHeaders(), $payload->headers));
        }
    }

    /**
     * @param array<string, string> $stored
     * @param array<string, string> $submitted an empty value keeps the stored one (values are never shown again)
     *
     * @return array<string, string>
     */
    private function mergeHeaders(array $stored, array $submitted): array
    {
        $merged = [];
        foreach ($submitted as $name => $value) {
            $name = trim((string) $name);
            if (1 !== preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) || \in_array(strtolower($name), self::RESERVED_HEADERS, true)) {
                throw $this->violations->unprocessable('headers', 'mcp_connector.form.headers_invalid', $name, [], 'messages');
            }
            $value = trim($value);
            if ('' === $value) {
                if (!isset($stored[$name])) {
                    throw $this->violations->unprocessable('headers', 'mcp_connector.form.headers_invalid', $name, [], 'messages');
                }
                $value = $stored[$name];
            }
            $merged[$name] = $value;
        }

        return $merged;
    }

    /** best effort (RFC 7009): a server that cannot revoke still has its tokens forgotten here */
    private function revoke(McpConnector $connector): void
    {
        $endpoint = $connector->getOauthMetadata()['revocation_endpoint'] ?? null;
        $clientId = $connector->getOauthClientId();
        if (null === $endpoint || null === $clientId) {
            return;
        }

        foreach ([$connector->getRefreshToken(), $connector->getAccessToken()] as $token) {
            if (null === $token) {
                continue;
            }
            try {
                $this->fetcher->post($endpoint, http_build_query(['token' => $token, 'client_id' => $clientId]), ['Content-Type' => 'application/x-www-form-urlencoded']);
            } catch (\Throwable) {
            }
        }
    }

    private function back(?McpConnector $connector, ?string $returnTo, string $param, string $value): RedirectResponse
    {
        $path = $returnTo ?? (null === $connector ? '/settings/connectors' : '/settings/connectors/'.$connector->getId());

        return new RedirectResponse($path.(str_contains($path, '?') ? '&' : '?').http_build_query([$param => $value]));
    }

    private function uniqueSlug(User $user, string $label): string
    {
        $base = strtolower((string) $this->slugger->slug(trim($label)));
        $base = rtrim(substr($base, 0, self::SLUG_MAX_LENGTH), '-');
        $base = '' === $base ? 'connector' : $base;

        $slug = $base;
        for ($suffix = 2; $this->connectors->slugExistsForUser($user, $slug); ++$suffix) {
            $slug = substr($base, 0, self::SLUG_MAX_LENGTH - \strlen((string) $suffix) - 1).'-'.$suffix;
        }

        return $slug;
    }

    private function copyForProbe(McpConnector $connector): McpConnector
    {
        $copy = (new McpConnector())
            ->setLabel((string) $connector->getLabel())
            ->setSlug((string) $connector->getSlug())
            ->setUrl((string) $connector->getUrl())
            ->setAuthMode($connector->getAuthMode())
            ->setHeaders($connector->getHeaders())
            ->setTokens($connector->getAccessToken(), $connector->getRefreshToken(), $connector->getTokenExpiresAt())
            ->setOauthMetadata($connector->getOauthMetadata());

        return $copy;
    }
}
