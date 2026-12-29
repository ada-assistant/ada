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

namespace App\Tests\Ai\Streaming;

use App\Ai\Streaming\RunningTurnStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RunningTurnStoreTest extends TestCase
{
    private const array STEP = ['tool' => 'web_search', 'detail' => null, 'started_at' => '2026-12-01T10:00:00+00:00', 'ended_at' => null, 'ok' => null];

    public function testNothingIsKnownByDefault(): void
    {
        self::assertNull((new RunningTurnStore(new ArrayAdapter()))->get(42));
    }

    public function testASavedTurnIsReadBack(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(42, '42-3', [self::STEP]);

        self::assertSame(['stream_id' => '42-3', 'steps' => [self::STEP], 'resumes' => null], $store->get(42));
    }

    public function testASaveReplacesThePreviousOne(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(42, '42-3', [self::STEP]);
        $store->save(42, '42-3', []);

        self::assertSame([], $store->get(42)['steps'] ?? null);
    }

    public function testTheAnswerAResumedTurnGoesOnFromIsKeptByItsLaterSaves(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(42, '42-3', [], 17);
        $store->save(42, '42-3', [self::STEP]);

        self::assertSame(17, $store->get(42)['resumes'] ?? null);

        $store->save(42, '42-4', [self::STEP]);

        self::assertNull($store->get(42)['resumes'] ?? null, 'another turn of the conversation resumes nothing');
    }

    public function testATurnIsScopedToItsConversation(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(42, '42-3', [self::STEP]);

        self::assertNull($store->get(43));
    }

    public function testForgetDropsTheTurn(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(42, '42-3', [self::STEP]);
        $store->forget(42);

        self::assertNull($store->get(42));
    }
}
