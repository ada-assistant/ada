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

namespace App\Controller\Webhook;

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Channel\ChannelRegistry;
use App\Message\ChannelInbound;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a messaging app calls Ada: its messages when it has no gateway, or only the clicks of its
 * buttons. No session and no user — the platform proves itself (verify()), and a click proves its
 * own value (ApprovalButtonToken). Nothing is decided here: every event goes to the queue.
 */
#[AsController]
final readonly class ChannelWebhookController
{
    public const int MAX_BODY_BYTES = 256 * 1024;

    public function __construct(
        private ChannelRegistry $registry,
        private RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.webhook_channel_ip')]
        private RateLimiterFactory $ipLimiter,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/webhooks/channels/{channel}', name: 'webhook_channel', requirements: ['channel' => '[a-z0-9][a-z0-9-]{0,31}'], defaults: ['_format' => 'json'], methods: ['POST'], stateless: true)]
    public function __invoke(string $channel, Request $request): Response
    {
        $this->rateLimit->consume($this->ipLimiter, $request->getClientIp() ?? 'unknown');

        // a platform that is not set up and one that has no webhook answer alike
        $webhook = $this->registry->webhook($channel);
        if (null === $webhook) {
            throw new ApiProblemException(Response::HTTP_NOT_FOUND, 'not_found');
        }

        if (\strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new ApiProblemException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'payload_too_large', \sprintf('The body is limited to %d bytes.', self::MAX_BODY_BYTES));
        }

        if (!$webhook->verify($request)) {
            $this->logger->warning('A call to a messaging app webhook failed its verification.', ['channel' => $channel]);

            throw new ApiProblemException(Response::HTTP_UNAUTHORIZED, 'invalid_signature');
        }

        // after verify(): a platform signs its handshake too, and an unsigned echo would answer anyone
        if (null !== $handshake = $webhook->handshake($request)) {
            return $handshake;
        }

        try {
            $events = $webhook->parse($request);
        } catch (\Throwable $e) {
            $this->logger->warning('A messaging app webhook sent a body its platform could not read.', ['channel' => $channel, 'exception' => $e]);

            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'invalid_body');
        }

        foreach ($events as $event) {
            $this->messageBus->dispatch(new ChannelInbound($event));
        }

        return $webhook->acknowledge($request);
    }
}
