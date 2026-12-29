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

namespace App\Tests\Ai\Http;

use App\Ai\Http\AiHttpRetryStrategy;
use App\Ai\Http\ChunkedContentHttpClient;
use App\Ai\Http\DelegationAwareHttpClient;
use App\Ai\Subagent\DelegationSlot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;

final class DelegationAwareHttpClientTest extends TestCase
{
    public function testTwoSubTasksWaitForTheirCompletionsTogetherAndReadThemWhole(): void
    {
        $slot = new DelegationSlot();
        // each body arrives in three pieces: a look that finds nothing new gives the hand back
        $inner = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse((static function () use ($url): \Generator {
            yield '{"answer":';
            yield '';
            yield '"'.basename($url).'"}';
        })()));
        // the layers the platforms really sit on
        $client = new DelegationAwareHttpClient(new ChunkedContentHttpClient(new RetryableHttpClient($inner, new AiHttpRetryStrategy(), 1)), $slot);

        $answers = [];
        $suspensions = 0;
        $fibers = [];
        foreach (['one', 'two'] as $index => $name) {
            $fibers[$index] = new \Fiber(static function () use ($client, $name, &$answers): void {
                $answers[$name] = $client->request('POST', 'https://model.test/'.$name, ['json' => ['model' => 'm']])->toArray()['answer'];
            });
            $slot->during($index, $fibers[$index]->start(...));
        }
        while ([] !== ($running = array_filter($fibers, static fn (\Fiber $fiber): bool => !$fiber->isTerminated()))) {
            foreach ($running as $index => $fiber) {
                ++$suspensions;
                $slot->during($index, $fiber->resume(...));
            }
        }

        self::assertSame(['one' => 'one', 'two' => 'two'], $answers);
        self::assertGreaterThan(0, $suspensions, 'a wait gave the hand to the other sub-task');
    }

    public function testNothingChangesOutsideOfOverlappingDelegationsNorForAStreamedRequest(): void
    {
        $slot = new DelegationSlot();
        $client = new DelegationAwareHttpClient(new MockHttpClient(static fn (): MockResponse => new MockResponse('{"ok":true}')), $slot);

        // no fiber around: a suspension here would be a fatal error
        self::assertSame(['ok' => true], $client->request('POST', 'https://model.test/a')->toArray());
        self::assertSame(['ok' => true], $slot->during(0, static fn (): array => $client->request('POST', 'https://model.test/a', ['json' => ['stream' => true]])->toArray()));
        self::assertSame(['ok' => true], $slot->during(0, static fn (): array => $client->request('POST', 'https://model.test/a', ['buffer' => false])->toArray()));
    }

    public function testAFailedRequestIsStillToldToWhoeverReadsTheResponse(): void
    {
        $slot = new DelegationSlot();
        $client = new DelegationAwareHttpClient(new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"nope"}', ['http_code' => 400])), $slot);

        $fiber = new \Fiber(static fn (): int => $client->request('POST', 'https://model.test/a')->getStatusCode());
        $slot->during(0, $fiber->start(...));
        while (!$fiber->isTerminated()) {
            $slot->during(0, $fiber->resume(...));
        }

        self::assertSame(400, $fiber->getReturn());
    }
}
