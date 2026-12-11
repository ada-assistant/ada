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
use App\Ai\InputProcessor\SubagentContextInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class SubagentContextInputProcessorTest extends TestCase
{
    public function testSectionIsAppendedWhileADelegatedSubTaskRuns(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));
        (new SubagentContextInputProcessor($scope, new ConversationContext()))->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString('# Delegated Task Execution', $system);
    }

    public function testACliSubTaskGetsTheRepositoryExplorationBrief(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $context = new ConversationContext();
        $context->set((new Conversation())->setSurface(ConversationSurface::CLI));

        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));
        (new SubagentContextInputProcessor($scope, $context))->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringContainsString('# Delegated Task Execution', $system);
        self::assertStringContainsString('exploring the user\'s project', $system);
        self::assertStringContainsString('`path:line`', $system);
    }

    public function testNoSectionInjectedForARegularTurn(): void
    {
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));
        (new SubagentContextInputProcessor(new SubagentScope(), new ConversationContext()))->processInput($input);

        self::assertSame('Base prompt.', $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testSectionIsNotDuplicatedAcrossToolRoundTrips(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $processor = new SubagentContextInputProcessor($scope, new ConversationContext());
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);
        $processor->processInput($input);
        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, '# Delegated Task Execution'));
    }
}
