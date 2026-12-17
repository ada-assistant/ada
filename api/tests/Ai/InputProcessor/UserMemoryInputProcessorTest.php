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
use App\Ai\InputProcessor\UserMemoryInputProcessor;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\Memory\StaticMemoryProvider;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class UserMemoryInputProcessorTest extends TestCase
{
    private ConversationContext $context;

    protected function setUp(): void
    {
        $this->context = new ConversationContext();
    }

    public function testNothingIsInjectedWhenTheProviderHasNoMemory(): void
    {
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $this->processor()->processInput($input);

        self::assertSame('Base prompt.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testATerminalConversationGetsNoMemory(): void
    {
        $this->context->set((new Conversation())->setSurface(ConversationSurface::CLI));
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $this->processor('The user lives in Nantes.')->processInput($input);

        self::assertSame('Base prompt.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testASharedThreadGetsNoMemory(): void
    {
        $this->context->set((new Conversation())->setSurface(ConversationSurface::SHARED));
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $this->processor('The user lives in Nantes.')->processInput($input);

        self::assertSame('Base prompt.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testADirectMessageReadsTheOwnersMemory(): void
    {
        $this->context->set((new Conversation())->setSurface(ConversationSurface::DIRECT));
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $this->processor('The user lives in Nantes.')->processInput($input);

        self::assertStringContainsString('Nantes', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testATemporaryConversationGetsNoMemory(): void
    {
        $this->context->set((new Conversation())->setTemporary(true));
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $this->processor('The user lives in Nantes.')->processInput($input);

        self::assertSame('Base prompt.', (string) $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testMemoryIsAppendedAfterTheExistingPrompt(): void
    {
        $input = new Input('gpt', new MessageBag(Message::forSystem("Base prompt.\n\n# Available Skills\n\n- weather")));

        $this->processor('The user lives in Nantes.')->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringStartsWith('Base prompt.', $system);
        // the whole point of replacing the vendor processor: the volatile block goes last, so the
        // stable prefix above it survives a backend's KV prefix cache from one turn to the next
        self::assertStringEndsWith('The user lives in Nantes.', trim($system));
        self::assertLessThan(mb_strpos($system, '# Memory') ?: 0, mb_strpos($system, '# Available Skills') ?: 0);
    }

    public function testTheSectionIsInjectedOnceAcrossToolRoundTrips(): void
    {
        $processor = $this->processor('The user lives in Nantes.');
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        // stress test of the idempotency marker (AbstractSystemSectionInputProcessor), not a
        // reproduction of how often the chain actually runs (once per turn, since ai-agent 0.13)
        for ($round = 0; $round < 4; ++$round) {
            $processor->processInput($input);
        }

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, '# Memory'));
        self::assertSame(1, substr_count($system, 'The user lives in Nantes.'));
    }

    private function processor(string ...$memories): UserMemoryInputProcessor
    {
        // StaticMemoryProvider returns no Memory at all for an empty list, which is exactly what
        // UserMemoryProvider does for a user with nothing saved
        return new UserMemoryInputProcessor($this->context, new StaticMemoryProvider($memories));
    }
}
