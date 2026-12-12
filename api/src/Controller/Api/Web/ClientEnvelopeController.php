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

use App\Entity\User;
use App\Logging\ClientEventRelay;
use App\Logging\ClientEventSanitizer;
use Monolog\Attribute\WithMonologChannel;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The tunnel of the browser's Sentry SDK: it posts its envelope here, same origin, and the API
 * forwards the sanitized event to the tracker. Open to an anonymous visitor (an error on the login
 * page is worth knowing), so the limiter is tighter for one and everything the page says is
 * rebuilt from an allowlist. Without a DSN nothing leaves: the error stays in the `client` log.
 */
#[WithMonologChannel('client')]
#[Route('/api/web/client-envelope', name: 'api_web_client_envelope', defaults: ['_format' => 'json'])]
final class ClientEnvelopeController extends AbstractController
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ClientEventSanitizer $sanitizer,
        private readonly ClientEventRelay $relay,
        #[Autowire(service: 'limiter.web_client_log')]
        private readonly RateLimiterFactory $userLimiter,
        #[Autowire(service: 'limiter.web_client_envelope_anonymous')]
        private readonly RateLimiterFactory $anonymousLimiter,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    #[Route('', name: '', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The envelope is accepted, or silently dropped when it is unreadable or the sender reports too often')]
    public function report(Request $request, #[CurrentUser] ?User $user = null): void
    {
        // dropped, not refused: the reporter must never react to its own report
        $limiter = null === $user
            ? $this->anonymousLimiter->create($request->getClientIp() ?? 'unknown')
            : $this->userLimiter->create((string) $user->getId());
        if (!$limiter->consume()->isAccepted()) {
            return;
        }

        $userAgent = $request->headers->get('User-Agent');
        foreach ($this->sanitizer->events($request->getContent()) as $raw) {
            $event = $this->sanitizer->clean($raw, $this->environment, $user?->getId(), $userAgent);
            $this->log($event, $user);
            $this->relay->send($event);
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function log(array $event, ?User $user): void
    {
        $exception = $event['exception']['values'][0] ?? null;
        $message = \is_array($exception) ? ($exception['type'] ?? '').': '.($exception['value'] ?? '') : (string) ($event['message'] ?? 'event');
        $frames = \is_array($exception) ? ($exception['stacktrace']['frames'] ?? []) : [];
        $top = [] === $frames ? null : $frames[array_key_last($frames)];

        $context = [
            'owner_id' => $user?->getId(),
            'route' => $event['tags']['route'] ?? null,
            'path' => $event['request']['url'] ?? null,
            'release' => $event['release'] ?? null,
            'top_frame' => \is_array($top) ? ($top['filename'] ?? '?').':'.($top['lineno'] ?? '?') : null,
        ];
        $line = 'Frontend: '.$message;

        // with a tracker the event travels on its own; below the Sentry handler's threshold it is not reported twice
        $this->relay->isEnabled() ? $this->logger->warning($line, $context) : $this->logger->error($line, $context);
    }
}
