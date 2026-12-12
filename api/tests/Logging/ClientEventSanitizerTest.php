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

namespace App\Tests\Logging;

use App\Logging\ClientEventSanitizer;
use PHPUnit\Framework\TestCase;

final class ClientEventSanitizerTest extends TestCase
{
    /**
     * @param list<array{0: array<string, mixed>, 1: string}> $items header and payload of each item
     */
    public static function envelope(array $items): string
    {
        $body = json_encode(['event_id' => str_repeat('a', 32)])."\n";
        foreach ($items as [$header, $payload]) {
            $body .= json_encode($header)."\n".$payload."\n";
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    public static function event(): array
    {
        return [
            'event_id' => str_repeat('b', 32),
            'platform' => 'php',
            'level' => 'error',
            'timestamp' => 1765540000.5,
            'release' => '1.2.3',
            'environment' => 'attacker',
            'user' => ['email' => 'a@b.c', 'ip_address' => '1.2.3.4'],
            'server_name' => 'x',
            'extra' => ['secret' => 'x'],
            'request' => ['url' => 'https://ada.test/chat/abc?token=secret#frag', 'cookies' => 'sid=1', 'headers' => ['Cookie' => 'sid=1'], 'query_string' => 'token=secret'],
            'exception' => ['values' => [[
                'type' => 'TypeError',
                'value' => "x is undefined\nforged line",
                'mechanism' => ['type' => 'auto.browser.global_handlers.onerror', 'handled' => false, 'data' => ['k' => 'v']],
                'stacktrace' => ['frames' => [
                    ['filename' => 'https://ada.test/app/a.js?v=1', 'function' => 'a', 'lineno' => 1, 'colno' => 20, 'in_app' => true, 'vars' => ['x' => 1]],
                    ['filename' => '/app/b.js', 'function' => 'b', 'lineno' => 2, 'colno' => 3],
                ]],
            ]]],
            'tags' => ['route' => 'chat', 'source' => 'vue', 'bad key!' => 'x', 'nested' => ['a']],
            'breadcrumbs' => [['message' => 'route chat', 'timestamp' => 1765539990, 'data' => ['url' => '/x?y=1'], 'level' => 'info']],
            'debug_meta' => ['images' => [
                ['type' => 'sourcemap', 'code_file' => 'https://ada.test/app/a.js?v=1', 'debug_id' => '3b1c5f6e-0f3a-4b9e-9a55-0d3a7c1f2e10'],
                ['type' => 'sourcemap', 'code_file' => 'x.js', 'debug_id' => 'not-a-uuid'],
            ]],
            'contexts' => ['browser' => ['name' => 'Firefox', 'version' => '140'], 'os' => ['name' => 'macOS'], 'device' => ['x' => ['nested']], 'trace' => ['trace_id' => 'x']],
            'sdk' => ['name' => 'sentry.javascript.browser', 'version' => '10.0.0', 'packages' => [['name' => 'x']]],
        ];
    }

    public function testOnlyEventItemsAreKept(): void
    {
        $event = (string) json_encode(['message' => 'hi']);
        $body = self::envelope([
            [['type' => 'session'], '{"sid":"x"}'],
            [['type' => 'client_report'], '{"discarded_events":[]}'],
            [['type' => 'event'], $event],
            [['type' => 'attachment', 'length' => 4], 'data'],
            [['type' => 'event', 'length' => \strlen($event)], $event],
        ]);

        self::assertSame([['message' => 'hi'], ['message' => 'hi']], (new ClientEventSanitizer())->events($body));
    }

    public function testAnUnreadableOrOversizedBodyYieldsNothing(): void
    {
        $sanitizer = new ClientEventSanitizer();

        self::assertSame([], $sanitizer->events(''));
        self::assertSame([], $sanitizer->events("{}\nnot json\n{}\n"));
        self::assertSame([], $sanitizer->events("{}\n{\"type\":\"event\",\"length\":999}\n{}\n"));
        self::assertSame([], $sanitizer->events(str_repeat('a', ClientEventSanitizer::MAX_BODY_BYTES + 1)));
    }

    public function testAnEventIsRebuiltFromAnAllowlist(): void
    {
        $clean = (new ClientEventSanitizer())->clean(self::event(), 'prod', 42, 'Mozilla/5.0');

        self::assertSame('javascript', $clean['platform']);
        self::assertSame('prod', $clean['environment']);
        self::assertSame('1.2.3', $clean['release']);
        self::assertSame(['route' => 'chat', 'source' => 'vue', 'owner_id' => '42'], $clean['tags']);
        self::assertSame(['url' => '/chat/abc', 'headers' => ['User-Agent' => 'Mozilla/5.0']], $clean['request']);
        self::assertSame(['browser' => ['name' => 'Firefox', 'version' => '140'], 'os' => ['name' => 'macOS']], $clean['contexts']);
        self::assertSame([['message' => 'route chat', 'timestamp' => 1765539990, 'level' => 'info']], $clean['breadcrumbs']);
        self::assertSame([['type' => 'sourcemap', 'code_file' => 'https://ada.test/app/a.js', 'debug_id' => '3b1c5f6e-0f3a-4b9e-9a55-0d3a7c1f2e10']], $clean['debug_meta']['images']);
        self::assertSame(['name' => 'sentry.javascript.browser', 'version' => '10.0.0'], $clean['sdk']);
        foreach (['user', 'server_name', 'extra'] as $key) {
            self::assertArrayNotHasKey($key, $clean);
        }

        $exception = $clean['exception']['values'][0];
        self::assertSame('x is undefined forged line', $exception['value']);
        self::assertSame(['type' => 'auto.browser.global_handlers.onerror', 'handled' => false], $exception['mechanism']);
        self::assertSame(['filename' => 'https://ada.test/app/a.js', 'function' => 'a', 'lineno' => 1, 'colno' => 20, 'in_app' => true], $exception['stacktrace']['frames'][0]);
    }

    public function testBadValuesFallBackAndAnAnonymousEventHasNoOwner(): void
    {
        $event = self::event();
        $event['event_id'] = 'nope';
        $event['level'] = 'catastrophe';
        $event['release'] = 'bad release!';
        $clean = (new ClientEventSanitizer())->clean($event, 'prod', null, null);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $clean['event_id']);
        self::assertSame('error', $clean['level']);
        self::assertArrayNotHasKey('release', $clean);
        self::assertArrayNotHasKey('owner_id', $clean['tags']);
        self::assertSame(['url' => '/chat/abc'], $clean['request']);
    }

    public function testSizesAreBounded(): void
    {
        $frames = array_map(static fn (int $i): array => ['filename' => "/app/$i.js", 'lineno' => $i], range(1, 80));
        $event = [
            'message' => ['formatted' => str_repeat('é', 1000)],
            'exception' => ['values' => array_fill(0, 9, ['type' => 'Error', 'stacktrace' => ['frames' => $frames]])],
            'breadcrumbs' => ['values' => array_map(static fn (int $i): array => ['message' => "c$i"], range(1, 50))],
            'tags' => array_combine(array_map(static fn (int $i): string => "k$i", range(1, 40)), array_fill(0, 40, 'v')),
        ];
        $clean = (new ClientEventSanitizer())->clean($event, 'prod', null, null);

        self::assertSame(300, mb_strlen($clean['message']));
        self::assertCount(5, $clean['exception']['values']);
        $kept = $clean['exception']['values'][0]['stacktrace']['frames'];
        self::assertCount(50, $kept);
        self::assertSame(80, $kept[49]['lineno']);
        self::assertCount(20, $clean['breadcrumbs']);
        self::assertSame('c50', $clean['breadcrumbs'][19]['message']);
        self::assertCount(20, $clean['tags']);
    }
}
