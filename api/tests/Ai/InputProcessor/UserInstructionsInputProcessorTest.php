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
use App\Ai\InputProcessor\UserInstructionsInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class UserInstructionsInputProcessorTest extends TestCase
{
    public function testAWebConversationReadsTheInstructionsItStartedWith(): void
    {
        $owner = (new User())->setInstructions('Now something else.');
        $conversation = (new Conversation())->setOwner($owner)->setUserInstructions('Answer briefly, no bullet lists.');

        $system = $this->systemFor($conversation);

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString("# User Instructions\n", $system);
        self::assertStringContainsString('Answer briefly, no bullet lists.', $system);
        self::assertStringNotContainsString('Now something else.', $system);
    }

    public function testAScheduledConversationFollowsTheOwnersCurrentInstructions(): void
    {
        $owner = (new User())->setInstructions('Answer in French.');
        $conversation = (new Conversation())->setOwner($owner)->setType(ConversationType::SCHEDULED)->setUserInstructions('Frozen long ago.');

        $system = $this->systemFor($conversation);

        self::assertStringContainsString('Answer in French.', $system);
        self::assertStringNotContainsString('Frozen long ago.', $system);
    }

    public function testNothingIsAddedWithoutInstructions(): void
    {
        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setUserInstructions("  \n")));
        self::assertSame('Base prompt.', $this->systemFor(new Conversation()));
        self::assertSame('Base prompt.', $this->systemFor(null));
    }

    public function testACliConversationOwnsItsPrompt(): void
    {
        $conversation = (new Conversation())->setSurface(ConversationSurface::CLI)->setUserInstructions('Answer briefly.');

        self::assertSame('Base prompt.', $this->systemFor($conversation));
    }

    public function testASharedThreadDoesNotReadThem(): void
    {
        $conversation = (new Conversation())->setSurface(ConversationSurface::SHARED)->setUserInstructions('Answer briefly.');

        self::assertSame('Base prompt.', $this->systemFor($conversation));
    }

    public function testADirectMessageReadsThem(): void
    {
        $conversation = (new Conversation())->setSurface(ConversationSurface::DIRECT)->setUserInstructions('Answer briefly.');

        self::assertStringContainsString('Answer briefly.', $this->systemFor($conversation));
    }

    public function testASubTaskDoesNotReadThem(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        self::assertSame('Base prompt.', $this->systemFor((new Conversation())->setUserInstructions('Answer briefly.'), $scope));
    }

    private function systemFor(?Conversation $conversation, ?SubagentScope $scope = null): string
    {
        $context = new ConversationContext();
        if (null !== $conversation) {
            $context->set($conversation);
        }

        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));
        (new UserInstructionsInputProcessor($context, $scope ?? new SubagentScope()))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }
}
