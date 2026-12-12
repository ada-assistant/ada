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
use App\Ai\InputProcessor\InterviewInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class InterviewInputProcessorTest extends TestCase
{
    private const string PLAYBOOK = __DIR__.'/../../../resources/prompt/interview.md';

    public function testAnInterviewConversationCarriesThePlaybook(): void
    {
        $system = $this->systemFor((new Conversation())->setInterview(true));

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString("# Interview\n", $system);
        self::assertStringContainsString('ONE short question at a time', $system);
        self::assertStringContainsString('memory_save', $system);
    }

    public function testTheSectionIsTheSameAtEveryTurnSoThePrefixStaysCacheable(): void
    {
        $conversation = (new Conversation())->setInterview(true);

        self::assertSame($this->systemFor($conversation), $this->systemFor($conversation));
    }

    public function testAnyOtherConversationIsLeftAlone(): void
    {
        self::assertSame('Base prompt.', $this->systemFor(new Conversation()));
        self::assertSame('Base prompt.', $this->systemFor(null));
        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setInterview(true)->setSurface(ConversationSurface::CLI)));
    }

    public function testASubTaskNeverInterviews(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setInterview(true), $scope));
    }

    private function systemFor(?Conversation $conversation, ?SubagentScope $scope = null): string
    {
        $context = new ConversationContext();
        if (null !== $conversation) {
            $context->set($conversation);
        }

        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));
        (new InterviewInputProcessor($context, $scope ?? new SubagentScope(), self::PLAYBOOK))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }
}
