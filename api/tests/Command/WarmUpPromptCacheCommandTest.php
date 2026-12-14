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

namespace App\Tests\Command;

use App\Ai\ConversationContext;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class WarmUpPromptCacheCommandTest extends KernelTestCase
{
    public function testItWarmsTheDefaultTier(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('is warm', $tester->getDisplay());
    }

    public function testItWarmsANamedTier(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--tier' => 'private']));
        self::assertStringContainsString('"private" tier', $tester->getDisplay());
    }

    public function testItLeavesTheConversationContextAsItFoundIt(): void
    {
        $tester = $this->tester();
        $tester->execute([]);

        $context = self::getContainer()->get(ConversationContext::class);
        self::assertInstanceOf(ConversationContext::class, $context);
        self::assertNull($context->get());
    }

    private function tester(): CommandTester
    {
        self::bootKernel();

        return new CommandTester((new Application(self::$kernel))->find('ada:ai:warmup'));
    }
}
