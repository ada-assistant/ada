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

use App\Api\RateLimitGuard;
use App\Api\Resource\AdminDiagnosticFindingResource;
use App\Api\Resource\AdminDiagnosticResultResource;
use App\Api\Resource\AdminDiagnosticsResource;
use App\Api\Resource\ProblemResource;
use App\Config\DiagnosticProbe;
use App\Config\Diagnostics;
use App\Entity\User;
use App\Repository\UserPushSubscriptionRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What is missing from the installation, and the tries that prove the rest. ROLE_ADMIN comes from
 * `access_control`, fresh credentials for a try from AdminFreshAuthenticationListener. A provider is
 * tried from the configuration's own route.
 */
#[Route('/api/web/admin/diagnostics', name: 'api_web_admin_diagnostics_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator; `reauth_required` on a try', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
#[OA\Response(response: 429, description: 'Too many tries', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
final class DiagnosticsController extends AbstractController
{
    public function __construct(
        private readonly DiagnosticProbe $probe,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.admin_diagnostics')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'What can be told without calling anyone', content: new OA\JsonContent(ref: new Model(type: AdminDiagnosticsResource::class)))]
    public function show(Diagnostics $diagnostics, UserPushSubscriptionRepository $subscriptions, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new AdminDiagnosticsResource(
            array_map(static fn (array $f): AdminDiagnosticFindingResource => new AdminDiagnosticFindingResource($f['id'], $f['level'], $f['label']), $diagnostics->findings()),
            array_map(strval(...), array_keys($this->probe->textModels())),
            \count($subscriptions->findByUser($user)),
        ));
    }

    #[Route('/mail', name: 'mail', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'An e-mail to the administrator\'s own address, sent at once', content: new OA\JsonContent(ref: new Model(type: AdminDiagnosticResultResource::class)))]
    public function mail(#[CurrentUser] User $user): JsonResponse
    {
        $this->limit($user);

        return $this->result($this->probe->mail($user));
    }

    #[Route('/push', name: 'push', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'A push notification to the administrator\'s own browsers', content: new OA\JsonContent(ref: new Model(type: AdminDiagnosticResultResource::class)))]
    public function push(#[CurrentUser] User $user): JsonResponse
    {
        $this->limit($user);

        return $this->result($this->probe->push($user)); // @igor-ignore sends a notification, the service keeps nothing
    }

    #[Route('/models/{name}', name: 'model', requirements: ['name' => '[^/]+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'One short completion from that model, not metered', content: new OA\JsonContent(ref: new Model(type: AdminDiagnosticResultResource::class)))]
    #[OA\Response(response: 404, description: 'No text model of that name is saved', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function model(string $name, #[CurrentUser] User $user): JsonResponse
    {
        $this->limit($user);

        return $this->result($this->probe->model($name) ?? throw $this->createNotFoundException());
    }

    private function limit(User $user): void
    {
        $this->rateLimit->consume($this->limiter, (string) $user->getId());
    }

    /** @param array{ok: bool, error_class: string|null, duration_ms: int} $outcome */
    private function result(array $outcome): JsonResponse
    {
        return $this->json(new AdminDiagnosticResultResource($outcome['ok'], $outcome['error_class'], $outcome['duration_ms']));
    }
}
