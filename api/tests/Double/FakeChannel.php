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

namespace App\Tests\Double;

use App\Channel\ApprovalView;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelAttachmentSourceInterface;
use App\Channel\ChannelCapabilities;
use App\Channel\ChannelGatewayInterface;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelWebhookInterface;
use App\Channel\ExternalPost;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\InboundEvent;
use App\Channel\RenderedReply;
use App\Channel\ThreadRef;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A messaging app a test drives by hand, set up as "channels.fake" in config.test.json. It is the
 * three contracts at once so each can be pinned without a real platform. Its state is static because
 * the kernel is rebooted between two requests of a client.
 */
final class FakeChannel implements ChannelAdapterInterface, ChannelGatewayInterface, ChannelWebhookInterface, ChannelAttachmentSourceInterface
{
    public const string NAME = 'fake';
    public const string SECRET_HEADER = 'X-Fake-Secret';
    public const string SECRET = 'fake-secret';

    /** @var list<array{0: string, 1: mixed, 2?: mixed, 3?: mixed}> what was asked of the adapter, in order */
    public static array $calls = [];
    /** @var list<InboundEvent> what the gateway emits the next time it listens */
    public static array $pending = [];
    /** @var list<string> the dedupe keys the gateway acknowledged, each only once its event was queued */
    public static array $acknowledged = [];
    /** @var list<ExternalPost> */
    public static array $history = [];
    public static ?ChannelCapabilities $capabilities = null;
    public static ?int $rateLimitedFor = null;
    public static bool $failContext = false;
    /** @var array<string, string> the bytes of the files the platform holds, by ref */
    public static array $files = [];
    private static int $sequence = 0;

    public static function reset(): void
    {
        self::$calls = [];
        self::$pending = [];
        self::$acknowledged = [];
        self::$history = [];
        self::$capabilities = null;
        self::$rateLimitedFor = null;
        self::$failContext = false;
        self::$files = [];
        self::$sequence = 0;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2?: mixed, 3?: mixed}>
     */
    public static function callsTo(string $method): array
    {
        return array_values(array_filter(self::$calls, static fn (array $call): bool => $call[0] === $method));
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function capabilities(): ChannelCapabilities
    {
        return self::$capabilities ?? new ChannelCapabilities(maxLength: 200, canFetchHistory: true);
    }

    public function startReply(ThreadRef $thread): string
    {
        $this->record(__FUNCTION__, $thread);

        return 'reply-'.++self::$sequence;
    }

    public function updateReply(ThreadRef $thread, string $handle, string $text): void
    {
        $this->record(__FUNCTION__, $thread, $handle, $text);
    }

    public function finishReply(ThreadRef $thread, ?string $handle, RenderedReply $reply): void
    {
        $this->record(__FUNCTION__, $thread, $handle, $reply->chunks);
    }

    public function indicateWorking(ThreadRef $thread): void
    {
        $this->record(__FUNCTION__, $thread);
    }

    public function sendPrivately(ExternalUser $user, string $text): void
    {
        $this->record(__FUNCTION__, $user, $text);
    }

    public function sendInThread(ThreadRef $thread, string $text): void
    {
        $this->record(__FUNCTION__, $thread, $text);
    }

    public function askApproval(ThreadRef $thread, ApprovalView $approval): string
    {
        $this->record(__FUNCTION__, $thread, $approval);

        return 'approval-'.++self::$sequence;
    }

    public function resolveApproval(ThreadRef $thread, string $messageRef, ApprovalView $approval): void
    {
        $this->record(__FUNCTION__, $thread, $messageRef, $approval);
    }

    public function downloadAttachment(InboundAttachment $attachment, int $maxBytes): string
    {
        $this->record(__FUNCTION__, $attachment->ref);
        $bytes = self::$files[$attachment->ref] ?? throw new \RuntimeException('The platform does not hold that file.');
        $path = (string) tempnam(sys_get_temp_dir(), 'fake-channel-');
        file_put_contents($path, $bytes);

        return $path;
    }

    public function fetchContext(ThreadRef $thread, ?string $sinceRef): array
    {
        $this->record(__FUNCTION__, $thread, $sinceRef);
        if (self::$failContext) {
            throw new \RuntimeException('The platform refused to give the thread back.');
        }

        return self::$history;
    }

    public function listen(callable $emit, callable $shouldStop): void
    {
        while ([] !== self::$pending && !$shouldStop()) {
            $event = array_shift(self::$pending);
            $emit($event);
            self::$acknowledged[] = $event->dedupeKey;
        }
    }

    public function handshake(Request $request): ?Response
    {
        return $request->query->has('challenge') ? new Response($request->query->getString('challenge')) : null;
    }

    public function verify(Request $request): bool
    {
        return hash_equals(self::SECRET, (string) $request->headers->get(self::SECRET_HEADER));
    }

    public function parse(Request $request): array
    {
        /** @var array{id: string, user: string, name?: string, thread: string, text?: string, action?: string, direct?: bool} $payload */
        $payload = $request->toArray();
        $user = new ExternalUser($payload['user'], $payload['name'] ?? '');

        return [isset($payload['action'])
            ? InboundEvent::action(self::NAME, $payload['id'], $user, $payload['thread'], $payload['direct'] ?? true, $payload['action'])
            : InboundEvent::message(self::NAME, $payload['id'], $user, $payload['thread'], $payload['direct'] ?? true, $payload['text'] ?? '')];
    }

    public function acknowledge(Request $request): Response
    {
        return new Response('ok');
    }

    private function record(string $method, mixed ...$arguments): void
    {
        if (null !== self::$rateLimitedFor) {
            $wait = self::$rateLimitedFor;
            self::$rateLimitedFor = null;

            throw new ChannelRateLimited($wait);
        }

        self::$calls[] = [$method, ...$arguments];
    }
}
