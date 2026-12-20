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
use App\Ai\InputProcessor\CliSystemPromptInputProcessor;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class CliSystemPromptInputProcessorTest extends TestCase
{
    public function testACliConversationGetsThePromptItsClientSent(): void
    {
        $input = new Input('gpt', new MessageBag(Message::ofUser('hi')));

        $this->processor($this->cli('You are a terminal agent.'))->processInput($input);

        self::assertSame('You are a terminal agent.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testTheBagItReceivedIsTheOneItFills(): void
    {
        $bag = new MessageBag(Message::ofUser('hi'));
        $input = new Input('gpt', $bag);

        $this->processor($this->cli('You are a terminal agent.'))->processInput($input);

        self::assertSame($bag, $input->getMessageBag());
        self::assertSame('You are a terminal agent.', (string) $bag->getSystemMessage()?->getContent());
    }

    public function testTheVendorPromptLeavesItInPlace(): void
    {
        $input = new Input('gpt', new MessageBag(Message::ofUser('hi')));

        $this->processor($this->cli('You are a terminal agent.'))->processInput($input);
        (new SystemPromptInputProcessor('The personal assistant prompt.'))->processInput($input);

        self::assertSame('You are a terminal agent.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testAWebConversationIsLeftToTheVendorPrompt(): void
    {
        $input = new Input('gpt', new MessageBag(Message::ofUser('hi')));

        $this->processor(new Conversation())->processInput($input);
        (new SystemPromptInputProcessor('The personal assistant prompt.'))->processInput($input);

        self::assertSame('The personal assistant prompt.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testACliConversationWithoutAPromptFallsBackToTheVendorPrompt(): void
    {
        $input = new Input('gpt', new MessageBag(Message::ofUser('hi')));

        $this->processor((new Conversation())->setSurface(ConversationSurface::CLI))->processInput($input);

        self::assertNull($input->getMessageBag()->getSystemMessage());
    }

    private function cli(string $prompt): Conversation
    {
        return (new Conversation())->setSurface(ConversationSurface::CLI)->setAgentDefinition($prompt, null);
    }

    private function processor(Conversation $conversation): CliSystemPromptInputProcessor
    {
        $context = new ConversationContext();
        $context->set($conversation);

        return new CliSystemPromptInputProcessor($context);
    }
}
