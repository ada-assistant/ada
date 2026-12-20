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

namespace App\Tests\Ai\Round;

use App\Ai\ConversationContext;
use App\Ai\Round\Round;
use App\Ai\Round\SurfaceToolRoundProcessor;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class SurfaceToolRoundProcessorTest extends TestCase
{
    public function testATerminalConversationLosesThePersonalAssistantTools(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setSurface(ConversationSurface::CLI));

        self::assertSame(['device_mac_fs_read', 'web_fetch'], $this->toolNames($round));
    }

    public function testAWebConversationKeepsEveryTool(): void
    {
        $round = $this->round();

        $this->process($round, new Conversation());

        self::assertSame(['calendar_list_events', 'device_mac_fs_read', 'memory_save', 'web_fetch'], $this->toolNames($round));
    }

    public function testADirectMessageKeepsThePersonalAssistantTools(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setSurface(ConversationSurface::DIRECT));

        self::assertSame(['calendar_list_events', 'device_mac_fs_read', 'memory_save', 'web_fetch'], $this->toolNames($round));
    }

    public function testASharedThreadKeepsOnlyWhatReadsNothingOfTheOwner(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setSurface(ConversationSurface::SHARED));

        self::assertSame(['web_fetch'], $this->toolNames($round));
    }

    public function testATemporaryConversationLosesWhatWouldOutliveIt(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setTemporary(true));

        self::assertSame(['calendar_list_events', 'device_mac_fs_read', 'web_fetch'], $this->toolNames($round));
    }

    public function testWithoutAConversationTheWebToolboxApplies(): void
    {
        $round = $this->round();

        (new SurfaceToolRoundProcessor(new ConversationContext()))->process($round);

        self::assertSame(['calendar_list_events', 'device_mac_fs_read', 'memory_save', 'web_fetch'], $this->toolNames($round));
    }

    public function testWhatTheOwnerSwitchedOffIsWithheld(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setOwner((new User())->setWebAccess(false)->setMemoryGeneration(false)));

        self::assertSame(['calendar_list_events', 'device_mac_fs_read'], $this->toolNames($round));
    }

    public function testWhatTheOwnerLeftOnIsKept(): void
    {
        $round = $this->round();

        $this->process($round, (new Conversation())->setOwner((new User())->setConversationSearch(false)));

        self::assertSame(['calendar_list_events', 'device_mac_fs_read', 'memory_save', 'web_fetch'], $this->toolNames($round));
    }

    private function process(Round $round, Conversation $conversation): void
    {
        $context = new ConversationContext();
        $context->set($conversation);

        (new SurfaceToolRoundProcessor($context))->process($round);
    }

    private function round(): Round
    {
        $tool = static fn (string $name, array $surfaces, bool $temporary = true, ?UserCapability $capability = null): Tool => new Tool(
            new ExecutionReference('Acme\\Tool'),
            $name,
            'Does '.$name,
            null,
            [ToolMetadata::KEY => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, $surfaces, temporary: $temporary, capability: $capability)],
        );

        return new Round('gpt', new MessageBag(Message::forSystem('Base prompt.')), [
            'tools' => [
                $tool('calendar_list_events', ToolMetadata::PERSONAL),
                $tool('device_mac_fs_read', ToolMetadata::UNSHARED),
                $tool('memory_save', ToolMetadata::PERSONAL, false, UserCapability::MEMORY_GENERATION),
                $tool('web_fetch', ToolMetadata::EVERYWHERE, capability: UserCapability::WEB_ACCESS),
            ],
        ]);
    }

    /**
     * @return list<string>
     */
    private function toolNames(Round $round): array
    {
        /** @var list<Tool> $tools */
        $tools = $round->getOptions()['tools'];

        return array_map(static fn (Tool $tool): string => $tool->getName(), $tools);
    }
}
