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

namespace App\Tests\Ai\InputProcessor;

use App\Ai\ConversationContext;
use App\Ai\InputProcessor\ConversationSummaryInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class ConversationSummaryInputProcessorTest extends TestCase
{
    public function testAConversationThatWasNeverFoldedGetsNoSection(): void
    {
        self::assertSame('Base prompt.', $this->systemFor(new Conversation()));
        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setSummary('  ')));
        self::assertSame('Base prompt.', $this->systemFor(null));
    }

    // a terminal and a temporary conversation have no memory section: the summary must not depend on one
    public function testEverySurfaceReadsWhatWasFolded(): void
    {
        foreach ([ConversationSurface::WEB, ConversationSurface::CLI, ConversationSurface::SHARED] as $surface) {
            $system = $this->systemFor((new Conversation())->setSurface($surface)->setSummary('Goal: migrate the billing module.'));

            self::assertStringContainsString('# Earlier in this conversation', $system);
            self::assertStringContainsString('which you no longer see', $system);
            self::assertStringEndsWith('Goal: migrate the billing module.', $system);
        }

        self::assertStringContainsString('Kept.', $this->systemFor((new Conversation())->setTemporary(true)->setSummary('Kept.')));
    }

    public function testAnOverlongSummaryIsCutAndASubTaskDoesNotReadIt(): void
    {
        self::assertLessThan(6_400, mb_strlen($this->systemFor((new Conversation())->setSummary(str_repeat('y', 9_000)))));

        $scope = new SubagentScope();
        $scope->enter();
        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setSummary('Kept.'), $scope));
    }

    private function systemFor(?Conversation $conversation, ?SubagentScope $scope = null): string
    {
        $context = new ConversationContext();
        if (null !== $conversation) {
            $context->set($conversation);
        }
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        (new ConversationSummaryInputProcessor($context, $scope ?? new SubagentScope()))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }
}
