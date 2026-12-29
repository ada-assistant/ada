<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tests\Session\FakeChatSession;
use Ada\Cli\Tui\ContextGauge;
use PHPUnit\Framework\TestCase;

final class ContextGaugeTest extends TestCase
{
    public function testTheCeilingIsTheOneOfTheConversationsTier(): void
    {
        $session = new FakeChatSession();
        $session->me = new MeInfo('Ada User', 'ada@example.test', 'test-device', 'darwin-arm64', null, 60_000);
        $session->tiers = [
            Tier::fromArray(['name' => 'fast', 'label' => 'Fast', 'description' => '', 'is_default' => true, 'context_budget' => 20_000]),
            Tier::fromArray(['name' => 'expert', 'label' => 'Expert', 'description' => '', 'is_default' => false, 'context_budget' => 150_000]),
            Tier::fromArray(['name' => 'plain', 'label' => 'Plain', 'description' => '', 'is_default' => false]),
        ];
        $tier = null;
        $gauge = new ContextGauge(static fn (): FakeChatSession => $session, static function () use (&$tier): ?string {
            return $tier;
        });

        $ceilingOn = static function (?string $name) use ($gauge, &$tier): ?int {
            $tier = $name;

            return $gauge->ceiling();
        };

        self::assertNull($ceilingOn(null));

        $gauge->set(1_000);
        self::assertSame(20_000, $ceilingOn(null));
        self::assertSame(150_000, $ceilingOn('expert'));
        // a tier with no budget of its own, or one the list does not name: the instance's
        self::assertSame(60_000, $ceilingOn('plain'));
        self::assertSame(60_000, $ceilingOn('gone'));
    }
}
