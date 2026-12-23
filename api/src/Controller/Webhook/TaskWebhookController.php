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
use App\Enum\TaskTrigger;
use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\Trigger\TriggerGuard;
use App\Schedule\Trigger\TriggerOccurrence;
use App\Schedule\Trigger\WebhookToken;
use App\Security\SecretCipher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Starts a task from another tool: a form, a deployment, an iOS Shortcut. No session and no user —
 * the token in the path is the whole credential, and the body is somebody else's text.
 */
#[AsController]
final readonly class TaskWebhookController
{
    public const int MAX_BODY_BYTES = 16 * 1024;

    public function __construct(
        private ScheduledTaskRepository $tasks,
        private TriggerGuard $guard,
        private RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.webhook_ip')]
        private RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.webhook_task')]
        private RateLimiterFactory $taskLimiter,
        private SecretCipher $cipher,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    #[Route(WebhookToken::PATH.'{token}', name: 'webhook_task', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], defaults: ['_format' => 'json'], methods: ['POST'], stateless: true)]
    public function __invoke(#[\SensitiveParameter] string $token, Request $request): Response
    {
        $this->rateLimit->consume($this->ipLimiter, $request->getClientIp() ?? 'unknown');

        $hash = WebhookToken::hash($token);
        $task = $this->tasks->findOneByWebhookTokenHash($hash);
        // a blocked account's URL answers like one that never existed
        if (null === $task || true === $task->getOwner()?->isBlocked()) {
            throw new ApiProblemException(Response::HTTP_NOT_FOUND, 'not_found');
        }

        if (!$task->isActive()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'task_inactive', 'This task is switched off.');
        }

        // only a token that exists gets a bucket, so a scan cannot mint one per guess
        $this->rateLimit->consume($this->taskLimiter, $hash);

        $body = $request->getContent();
        if (\strlen($body) > self::MAX_BODY_BYTES) {
            throw new ApiProblemException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'payload_too_large', \sprintf('The body is limited to %d bytes.', self::MAX_BODY_BYTES));
        }

        if (!mb_check_encoding($body, 'UTF-8')) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'invalid_body', 'The body must be UTF-8 text or JSON.');
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if (!$this->guard->allow($task, $now)) {
            throw new ApiProblemException(Response::HTTP_TOO_MANY_REQUESTS, 'too_many_requests', 'This task reached its daily limit and was switched off.');
        }

        $this->tasks->persistLastRun($task, $now);

        // two calls in the same second are one run, and a re-delivered job is not a second one
        $this->messageBus->dispatch(new RunScheduledTask(
            $task->getId() ?? throw new \LogicException('A stored task has an id.'),
            TriggerOccurrence::at($now),
            TaskTrigger::WEBHOOK,
            '' === trim($body) ? null : $this->cipher->encrypt($body),
        ));

        $this->logger->info('A webhook started a task.', ['task_id' => $task->getId(), 'bytes' => \strlen($body)]);

        return new Response(status: Response::HTTP_ACCEPTED);
    }
}
