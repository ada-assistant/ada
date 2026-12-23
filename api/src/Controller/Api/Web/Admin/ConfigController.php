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

namespace App\Controller\Api\Web\Admin;

use App\Api\Problem\ApiProblemException;
use App\Api\Resource\AdminConfigReportResource;
use App\Api\Resource\AdminConfigResource;
use App\Api\Resource\AdminConfigTierResource;
use App\Api\Resource\AdminPlatformTestResource;
use App\Api\Resource\AdminProviderCatalogResource;
use App\Api\Resource\AdminProviderModelResource;
use App\Api\Resource\AdminProviderTypeResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Config\AdaConfig;
use App\Config\ConfigConflictException;
use App\Config\ConfigReport;
use App\Config\InstanceConfigStore;
use App\Config\InvalidConfigException;
use App\Config\PlatformProbe;
use App\Config\ProviderCatalog;
use App\Config\SecretPaths;
use App\Dto\Web\AdminConfigSectionRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Repository\UserIdentityRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The configuration of the instance: providers, models, tiers, web search, SSO, messaging apps and
 * limits. ROLE_ADMIN comes from `access_control`, fresh credentials for every write from
 * AdminFreshAuthenticationListener. A secret is written here and never read back.
 */
#[Route('/api/web/admin/config', name: 'api_web_admin_config_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator; `reauth_required` on a write: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
final class ConfigController extends AbstractController
{
    public function __construct(
        private readonly InstanceConfigStore $store,
        private readonly ConfigReport $report,
        private readonly UserIdentityRepository $identities,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The stored configuration without its secrets, and what it resolves to', content: new OA\JsonContent(ref: new Model(type: AdminConfigResource::class)))]
    public function show(): JsonResponse
    {
        return $this->json($this->present());
    }

    #[Route('/provider-catalog', name: 'provider_catalog', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The types a provider can be of, and the chat models each is known to serve: suggestions, a model may be named freely', content: new OA\JsonContent(ref: new Model(type: AdminProviderCatalogResource::class)))]
    public function providerCatalog(ProviderCatalog $catalog): JsonResponse
    {
        return $this->json(new AdminProviderCatalogResource(array_map(
            static fn (array $entry): AdminProviderTypeResource => new AdminProviderTypeResource(
                $entry['type']->value,
                $entry['type']->label(),
                $entry['type']->defaultBaseUrl(),
                $entry['type']->acceptsBaseUrl(),
                $entry['type']->servesMedia(),
                array_map(static fn (array $model): AdminProviderModelResource => new AdminProviderModelResource($model['model'], $model['vision'], $model['tool_disclosure'], [] === $model['reasoning'] ? new \stdClass() : $model['reasoning']), $entry['models']),
            ),
            $catalog->types(),
        )));
    }

    #[Route('/{section}', name: 'save', requirements: ['section' => 'platforms|models|agents|sso|channels|web_search|advanced'], methods: ['PUT'])]
    #[OA\Response(response: 200, description: 'The section is replaced and the whole configuration validated; the workers restart after their current message', content: new OA\JsonContent(ref: new Model(type: AdminConfigResource::class)))]
    #[OA\Response(response: 409, description: '`config_conflict`: someone else saved the configuration since `revision` was read', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: '`invalid_config`: the detail names the key and what is wrong with it', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function save(string $section, #[MapRequestPayload] AdminConfigSectionRequest $payload, LoggerInterface $logger, AuditLogger $audit, #[CurrentUser] User $actor): JsonResponse
    {
        \assert(\in_array($section, AdaConfig::SECTIONS, true));

        $stored = $this->store->current()->toArray();
        $document = $stored;
        if ([] === $payload->value) {
            unset($document[$section]);
        } else {
            $document[$section] = $payload->value;
        }

        $this->pinSsoIssuers($stored['sso'] ?? [], $document['sso'] ?? []);
        $journal = $this->store->current()->audit();

        try {
            $this->store->save(SecretPaths::keep($document, $stored), $payload->revision, $actor);
        } catch (InvalidConfigException $e) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_config', (string) preg_replace('/^Ada config: /', '', $e->getMessage()), $e);
        } catch (ConfigConflictException $e) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'config_conflict', $e->getMessage(), $e);
        }

        // which section and who, never a value
        $logger->info('A section of the instance configuration was changed.', ['section' => $section, 'actor_id' => $actor->getId(), 'revision' => $this->store->revision()]);

        $audit->record(AuditAction::ADMIN_CONFIG_CHANGED, $actor, target: new AuditTarget('config', label: $section), context: [
            'sections' => $section,
            'revision' => $this->store->revision(),
            // the two settings that decide what the journal itself keeps: a shorter retention erases lines tonight
            'audit_retention_lowered' => $this->store->current()->audit()['retention_days'] < $journal['retention_days'] ?: null,
            'audit_ip_storage_changed' => $this->store->current()->audit()['store_ip'] !== $journal['store_ip'] ?: null,
        ]);

        return $this->json($this->present());
    }

    #[Route('/platforms/{name}/test', name: 'test_platform', requirements: ['name' => '[a-z0-9][a-z0-9-]*'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Whether the saved provider lists its models when asked with its key', content: new OA\JsonContent(ref: new Model(type: AdminPlatformTestResource::class)))]
    #[OA\Response(response: 404, description: 'No provider of that name is saved', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function testPlatform(string $name, PlatformProbe $probe): JsonResponse
    {
        $outcome = $probe->probe($name) ?? throw $this->createNotFoundException();

        return $this->json(new AdminPlatformTestResource($outcome['ok'], $outcome['status'], $outcome['duration_ms'], $outcome['models']));
    }

    /**
     * A provider about to answer for another issuer, or to go: the identities that never recorded theirs are
     * given the one they were made under, so the next issuer cannot sign in as them. Done before the save, and
     * right even when the save is refused.
     */
    private function pinSsoIssuers(mixed $before, mixed $after): void
    {
        foreach (\is_array($before) ? $before : [] as $id => $provider) {
            $issuer = \is_array($provider) ? ($provider['issuer'] ?? null) : null;
            $next = \is_array($after) && \is_array($after[$id] ?? null) ? ($after[$id]['issuer'] ?? null) : null;
            if (\is_string($issuer) && '' !== $issuer && $issuer !== $next) {
                $this->identities->pinIssuer((string) $id, $issuer);
            }
        }
    }

    private function present(): AdminConfigResource
    {
        $masked = SecretPaths::mask($this->store->current()->toArray());
        $report = $this->report->build();

        return new AdminConfigResource(
            $this->store->revision(),
            // an empty document must read as {} and not []
            [] === $masked['document'] ? new \stdClass() : $masked['document'],
            $masked['secrets'],
            new AdminConfigReportResource(
                $report['error'],
                array_map(static fn (array $tier): AdminConfigTierResource => new AdminConfigTierResource($tier['name'], $tier['label'], $tier['platform'], $tier['model'], $tier['privacy'], $tier['is_default']), $report['tiers']),
                $report['memory_model'],
                $report['warnings'],
                $report['known_channels'],
                $report['known_tools'],
            ),
        );
    }
}
