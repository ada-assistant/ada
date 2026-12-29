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

namespace App\Tests\EventListener;

use App\Ai\ConversationContext;
use App\Ai\Round\ModelToolFilterRoundProcessor;
use App\Ai\Round\SurfaceToolRoundProcessor;
use App\Ai\Round\ToolGatingRoundProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\EventListener\WithheldToolListener;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class WithheldToolListenerTest extends TestCase
{
    public function testAToolTheConversationWasNotOfferedIsRefusedWhenCalledByName(): void
    {
        $shared = (new Conversation())->setSurface(ConversationSurface::SHARED);
        $temporary = (new Conversation())->setTemporary(true);
        $switchedOff = (new Conversation())->setOwner((new User())->setWebAccess(false));

        self::assertTrue($this->call($shared, 'memory_read', ToolMetadata::PERSONAL)->isDenied());
        self::assertFalse($this->call($shared, 'web_fetch', ToolMetadata::EVERYWHERE)->isDenied());
        self::assertTrue($this->call($temporary, 'memory_save', ToolMetadata::PERSONAL, temporary: false)->isDenied());
        self::assertTrue($this->call($switchedOff, 'web_fetch', ToolMetadata::EVERYWHERE, capability: UserCapability::WEB_ACCESS)->isDenied());
        self::assertTrue($this->call(new Conversation(), 'image_generate', ToolMetadata::EVERYWHERE, excluded: ['image_generate'])->isDenied());
        self::assertFalse($this->call(new Conversation(), 'memory_read', ToolMetadata::PERSONAL)->isDenied());
    }

    public function testARefusalStopsTheListenersThatWouldAskForAnApproval(): void
    {
        $event = $this->call((new Conversation())->setSurface(ConversationSurface::SHARED), 'schedule_create', ToolMetadata::PERSONAL);

        self::assertTrue($event->isPropagationStopped());
        self::assertSame('This tool is not available in this conversation.', $event->getDenialReason());
    }

    /**
     * @param list<ConversationSurface> $surfaces
     * @param list<string>              $excluded
     */
    private function call(Conversation $conversation, string $name, array $surfaces, bool $temporary = true, ?UserCapability $capability = null, array $excluded = []): ToolCallRequested
    {
        $context = new ConversationContext();
        $context->set($conversation->setModel('t'));
        $tier = [
            'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
            'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
            'inline_memory' => true, 'vision' => false, 'exclude_tools' => $excluded,
        ];
        $listener = new WithheldToolListener(
            new SurfaceToolRoundProcessor($context),
            new ToolGatingRoundProcessor(new SetupAwareToolRegistry([])),
            new ModelToolFilterRoundProcessor(new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $tier]))),
            new NullLogger(),
        );

        $metadata = new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, $surfaces, temporary: $temporary, capability: $capability);
        $event = new ToolCallRequested(new ToolCall('id', $name, []), new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, [ToolMetadata::KEY => $metadata]));
        $listener($event);

        return $event;
    }
}
