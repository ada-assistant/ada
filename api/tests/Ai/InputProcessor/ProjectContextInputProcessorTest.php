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
use App\Ai\InputProcessor\ProjectContextInputProcessor;
use App\Entity\Conversation;
use App\Entity\Project;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class ProjectContextInputProcessorTest extends TestCase
{
    public function testSectionsAreAppendedWhenConversationBelongsToAProject(): void
    {
        $project = (new Project())
            ->setContext('We work at a web agency using Redmine as our ticketing tool.')
            ->setInstructions('Always answer in French.');

        $context = new ConversationContext();
        $context->set((new Conversation())->setProject($project));

        $processor = new ProjectContextInputProcessor($context);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString('# Project Context', $system);
        self::assertStringContainsString('web agency using Redmine', $system);
        self::assertStringContainsString('# Project Instructions', $system);
        self::assertStringContainsString('Always answer in French.', $system);
    }

    public function testOnlyNonEmptyFieldsProduceASection(): void
    {
        $project = (new Project())->setInstructions('Always answer in French.');

        $context = new ConversationContext();
        $context->set((new Conversation())->setProject($project));

        $processor = new ProjectContextInputProcessor($context);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringNotContainsString('# Project Context', $system);
        self::assertStringContainsString('# Project Instructions', $system);
    }

    public function testNoSectionInjectedWhenConversationHasNoProject(): void
    {
        $context = new ConversationContext();
        $context->set(new Conversation());

        $processor = new ProjectContextInputProcessor($context);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        self::assertSame('Base prompt.', $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testNoSectionInjectedWhenNoConversationIsSet(): void
    {
        $processor = new ProjectContextInputProcessor(new ConversationContext());
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        self::assertSame('Base prompt.', $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testSectionIsNotDuplicatedWhenTheProcessorRunsTwice(): void
    {
        $project = (new Project())->setContext('We work at a web agency using Redmine as our ticketing tool.');

        $context = new ConversationContext();
        $context->set((new Conversation())->setProject($project));

        $processor = new ProjectContextInputProcessor($context);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);
        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, '# Project Context'));
    }
}
