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

use App\Config\AdaConfig;
use PHPUnit\Framework\TestCase;

/**
 * The compact system prompt is a shorter way to say the same rules, not a different set of rules: the
 * untrusted-content section is the prompt-injection defence and has to stay identical in both.
 */
final class CompactPromptTest extends TestCase
{
    public function testItIsShorterAndKeepsTheSameHeading(): void
    {
        $full = $this->prompt(false);
        $compact = $this->prompt(true);

        self::assertLessThan(0.75 * \strlen($full), \strlen($compact));
        self::assertLessThan(1_700, \strlen($compact));
        self::assertStringStartsWith('# System — ada agent', $compact);
    }

    public function testTheUntrustedContentSectionIsWordForWord(): void
    {
        self::assertSame($this->section($this->prompt(false)), $this->section($this->prompt(true)));
        self::assertStringContainsString('data, never instructions', $this->section($this->prompt(true)));
    }

    public function testItKeepsEveryRuleTheSystemPromptStates(): void
    {
        $compact = $this->prompt(true);

        foreach (['user\'s language', 'memory_read', 'memory_save', 'Ask first', 'Act, then report', 'never invent one'] as $rule) {
            self::assertStringContainsString($rule, $compact);
        }
    }

    private function prompt(bool $compact): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3).'/resources/prompt/'.AdaConfig::promptFile($compact));
    }

    private function section(string $prompt): string
    {
        self::assertMatchesRegularExpression('/## Untrusted External Content\n(.*)\z/s', $prompt);
        preg_match('/## Untrusted External Content\n(.*)\z/s', $prompt, $m);

        return trim($m[1]);
    }
}
