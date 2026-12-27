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

namespace App\Tests\Ai\Citation;

use App\Ai\Citation\CitationRegistry;
use App\Ai\Streaming\TurnStepCollector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CitationRegistryTest extends TestCase
{
    public function testNumbersFollowTheOrderOfFirstSight(): void
    {
        $registry = new CitationRegistry();

        self::assertSame(1, $registry->register('https://a.test'));
        self::assertSame(2, $registry->register('https://b.test'));
        self::assertSame(1, $registry->register('https://a.test'));
    }

    public function testACitedLinkIsNotedOnTheStepOfTheRunningCall(): void
    {
        $steps = new TurnStepCollector(new MockClock());
        $steps->begin(1, 2, '2-0');
        $steps->open('web_search', null);
        $registry = new CitationRegistry($steps);

        $registry->ref('https://www.a.test/page');
        $registry->ref('https://b.test/');
        $registry->ref('https://a.test/other');

        self::assertSame(['a.test', 'b.test'], $steps->steps()[0]['hosts'] ?? null);
    }

    public function testRefIsTheBracketedNumber(): void
    {
        $registry = new CitationRegistry();
        $registry->register('https://a.test');

        self::assertSame('[2]', $registry->ref('https://b.test'));
        self::assertSame('[1]', $registry->ref('https://a.test'));
    }

    public function testIndexOfDoesNotRegister(): void
    {
        $registry = new CitationRegistry();

        self::assertNull($registry->indexOf('https://a.test'));
        $registry->register('https://a.test');
        self::assertSame(1, $registry->indexOf('https://a.test'));
    }

    public function testANewSourceIsNumberedAfterTheOnesOfTheReplayedRounds(): void
    {
        $registry = new CitationRegistry();
        $registry->carry([
            ['index' => 1, 'reference' => 'https://a.test', 'name' => 'A', 'host' => 'a.test'],
            ['index' => 4, 'reference' => 'https://d.test', 'name' => 'D', 'host' => 'd.test'],
            ['index' => 4, 'reference' => 'https://other.test', 'name' => 'Clash', 'host' => 'other.test'],
        ]);

        self::assertSame(5, $registry->register('https://new.test'));
        self::assertSame(1, $registry->register('https://a.test'));
        self::assertSame([1, 4], array_keys($registry->carried()));
        self::assertSame('https://d.test', $registry->carried()[4]['reference']);
        self::assertTrue($registry->isFresh('https://new.test'));
        self::assertTrue($registry->isFresh('https://a.test'));
        self::assertFalse($registry->isFresh('https://d.test'));

        $registry->reset();

        self::assertSame([], $registry->carried());
        self::assertSame(1, $registry->register('https://b.test'));
    }

    public function testResetStartsOver(): void
    {
        $registry = new CitationRegistry();
        $registry->register('https://a.test');

        $registry->reset();

        self::assertNull($registry->indexOf('https://a.test'));
        self::assertSame(1, $registry->register('https://b.test'));
    }
}
