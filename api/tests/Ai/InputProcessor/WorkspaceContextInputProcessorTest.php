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
use App\Ai\InputProcessor\WorkspaceContextInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\UserDevice;
use App\Enum\ConversationSurface;
use App\Privacy\PrivacyPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class WorkspaceContextInputProcessorTest extends TestCase
{
    public function testTheWorkspaceContextIsAppendedForACliConversation(): void
    {
        $system = $this->systemFor($this->cli('Run the tests with make test.'), 'private');

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString('# Workspace Context', $system);
        self::assertStringContainsString('Run the tests with make test.', $system);
    }

    public function testAWebConversationGetsNoWorkspaceSection(): void
    {
        $web = (new Conversation())->setAgentDefinition('prompt', 'Run the tests with make test.');

        self::assertSame('Base prompt.', $this->systemFor($web, 'private'));
    }

    public function testAPublicTierNeverReadsTheWorkspace(): void
    {
        self::assertSame('Base prompt.', $this->systemFor($this->cli('secret notes'), 'public'));
    }

    public function testAPublicTierReadsItWhenTheDeviceAllowsIt(): void
    {
        $device = (new UserDevice())->setAllowPublicTiers(true);

        $system = $this->systemFor($this->cli('secret notes')->setDevice($device), 'public');

        self::assertStringContainsString('secret notes', $system);
    }

    public function testABlankContextProducesNoSection(): void
    {
        self::assertSame('Base prompt.', $this->systemFor($this->cli('   '), 'private'));
    }

    private function cli(string $context): Conversation
    {
        return (new Conversation())->setSurface(ConversationSurface::CLI)->setAgentDefinition('prompt', $context);
    }

    private function systemFor(Conversation $conversation, string $privacy): string
    {
        $context = new ConversationContext();
        $context->set($conversation);
        $tiers = new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $privacy, 'inline_memory' => true, 'vision' => false,
        ]]);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        (new WorkspaceContextInputProcessor($context, new PrivacyPolicy($context, new SubagentScope(), $tiers)))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }
}
