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

namespace App\Tests\Ai\Debug;

use App\Ai\Debug\PromptFingerprint;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class PromptFingerprintTest extends TestCase
{
    private const string SYSTEM = "# System — ada agent\n\nBe helpful.\n\n# Available Skills\n\n- **weather**: Forecasts.\n\n# Memory\n\nLikes bikes.";

    public function testSectionsAreSplitOnTheirHeadings(): void
    {
        $fingerprint = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), [self::tool('a')]);

        self::assertSame(['System — ada agent', 'Available Skills', 'Memory'], array_keys($fingerprint->sections));
        self::assertSame(['a'], $fingerprint->toolNames);
    }

    public function testAnIdenticalPromptHasNoDiff(): void
    {
        $a = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), [self::tool('a')]);
        // messages carry a fresh time-based id each turn — only their text may count
        $b = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), [self::tool('a')]);

        self::assertSame([], $b->diff($a));
    }

    public function testDiffNamesTheSectionThatMoved(): void
    {
        $before = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), [self::tool('a')]);
        $after = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(str_replace('Likes bikes.', 'Likes trains.', self::SYSTEM)), Message::ofUser('Hi')), [self::tool('a')]);

        self::assertSame(['Memory'], $after->diff($before));
    }

    public function testASectionPresentOnOneSideOnlyCountsAsChanged(): void
    {
        $before = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), []);
        $after = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM."\n\n# Project Context\n\nAcme."), Message::ofUser('Hi')), []);

        self::assertSame(['Project Context'], $after->diff($before));
        self::assertSame(['Project Context'], $before->diff($after));
    }

    public function testToolOrderAndSchemaBothCount(): void
    {
        $bag = static fn (): MessageBag => new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi'));
        $base = PromptFingerprint::fromRound($bag(), [self::tool('a'), self::tool('b')]);

        self::assertSame([PromptFingerprint::TOOLS], PromptFingerprint::fromRound($bag(), [self::tool('b'), self::tool('a')])->diff($base));
        self::assertSame([PromptFingerprint::TOOLS], PromptFingerprint::fromRound($bag(), [self::tool('a'), self::tool('b', ['type' => 'object'])])->diff($base));
        self::assertSame([], PromptFingerprint::fromRound($bag(), [self::tool('a'), self::tool('b')])->diff($base));
    }

    public function testAMovedHistoryHeadIsReportedAsHistory(): void
    {
        $before = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('First'), Message::ofAssistant('Sure'), Message::ofUser('Second')), []);
        // a fold dropped the oldest exchange
        $after = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Second')), []);
        // a new turn appended after the same head is not a prefix change
        $appended = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('First'), Message::ofAssistant('Sure'), Message::ofUser('Second'), Message::ofAssistant('Ok'), Message::ofUser('Third')), []);

        self::assertSame([PromptFingerprint::HISTORY], $after->diff($before));
        self::assertSame([], $appended->diff($before));
    }

    public function testSummaryIsShortAndCoversEveryPart(): void
    {
        $summary = PromptFingerprint::fromRound(new MessageBag(Message::forSystem(self::SYSTEM), Message::ofUser('Hi')), [self::tool('a')])->summary();

        self::assertSame(['System — ada agent', 'Available Skills', 'Memory', 'tools', 'history'], array_keys($summary));
        foreach ($summary as $hash) {
            self::assertSame(12, \strlen($hash));
        }
    }

    /**
     * @param array<string, mixed>|null $parameters
     */
    private static function tool(string $name, ?array $parameters = null): Tool
    {
        return new Tool(new ExecutionReference('Acme\\'.$name), $name, 'Tool '.$name, $parameters);
    }
}
