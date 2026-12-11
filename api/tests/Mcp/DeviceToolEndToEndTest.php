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

namespace App\Tests\Mcp;

use App\Ai\ConversationContext;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Toolbox\McpToolbox;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Mcp\ConnectorAuthNotifier;
use App\Mcp\McpCatalog;
use App\Mcp\McpConnectionFactory;
use App\Mcp\McpConnectionPool;
use App\Mcp\McpTokenProvider;
use App\Mcp\OAuth\OAuthTokenClient;
use App\Mcp\Transport\DeviceRpcPublisher;
use App\Privacy\PrivacyPolicy;
use App\Repository\DeviceRpcCallRepository;
use App\Repository\McpConnectorRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * The go/no-go checkpoint for the whole device bridge, end to end: a real McpCatalog (gated on a
 * real Conversation→UserDevice link), a real McpConnectionFactory building a real
 * App\Mcp\Transport\ReverseTransport, and a real McpToolbox — the same object graph a live turn
 * assembles — calling a device tool that never answers. It must fail *cleanly*: a
 * ToolExecutionException the outer App\Ai\Toolbox\ExplainingToolbox already knows how to turn into
 * an explanatory message for the model (see ExplainingToolboxTest for that half — this test stops
 * at the boundary it owns), never an uncaught error that would abort the whole turn.
 */
final class DeviceToolEndToEndTest extends TestCase
{
    public function testADeviceThatNeverAnswersFailsTheToolCallExplainably(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);

        $device = (new UserDevice())
            ->setUser($owner)
            ->setName('MacBook Pro')
            ->setSlug('macbook')
            ->setPlatform('darwin')
            ->setTokenHash('h')
            ->setToolsSnapshot([
                ['name' => 'read', 'title' => null, 'description' => 'Reads a file.', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ])
        ;
        (new \ReflectionProperty(UserDevice::class, 'id'))->setValue($device, 7);
        $device->setLastSeenAt(new \DateTimeImmutable());

        $conversation = (new Conversation())->setOwner($device->getUser())->setDevice($device);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 42);

        $context = new ConversationContext();
        $context->set($conversation);

        $subagentScope = new SubagentScope();
        $privacyPolicy = new PrivacyPolicy($context, $subagentScope, $this->tiers());
        $catalog = new McpCatalog($context, $privacyPolicy, $this->createStub(McpConnectorRepository::class), $subagentScope);

        // sanity check: the gated device tool is actually in the catalog before exercising the
        // failure path — a gating regression must not be mistaken for the timeout being tested
        self::assertSame(['device_macbook_read'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));

        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('pollResponse')->willReturn(null); // the device never answers

        $publisher = new DeviceRpcPublisher($this->createStub(HubInterface::class));
        $cancellation = new ChatCancellation(new ArrayAdapter());

        $connectionFactory = new McpConnectionFactory(
            new NullLogger(),
            $context,
            $rpcCalls,
            $publisher,
            $cancellation,
            new MockHttpClient(),
            new McpTokenProvider($this->createStub(OAuthTokenClient::class), $this->createStub(McpConnectorRepository::class), $this->createStub(EntityManagerInterface::class), new MockClock()),
            callTimeout: 1,
            turnBudget: 60.0,
        );
        $pool = new McpConnectionPool($connectionFactory);

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('getTools')->willReturn([]);

        $toolbox = new McpToolbox($inner, $catalog, $pool, new EventDispatcher(), $this->createStub(ConnectorAuthNotifier::class));

        $this->expectException(ToolExecutionException::class);

        try {
            $toolbox->execute(new ToolCall('call-1', 'device_macbook_read', []));
        } finally {
            $pool->reset();
        }
    }

    public function testTwoSessionsOfOneDeviceEachHearTheirOwnConversationsCalls(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $device = (new UserDevice())->setUser($owner)->setName('MacBook Pro')->setSlug('macbook')->setPlatform('darwin')->setTokenHash('h');
        (new \ReflectionProperty(UserDevice::class, 'id'))->setValue($device, 7);

        $topics = [];
        foreach (['fs_list', 'fs_read'] as $i => $tool) {
            $session = new DeviceSession($device, Uuid::v7());
            $session->setToolsSnapshot([['name' => $tool, 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true]]);
            $conversation = (new Conversation())->setOwner($owner)->setDevice($device)->setDeviceSession($session);
            (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 40 + $i);
            $published = [];

            $context = new ConversationContext();
            $context->set($conversation);
            $subagentScope = new SubagentScope();
            $catalog = new McpCatalog($context, new PrivacyPolicy($context, $subagentScope, $this->tiers()), $this->createStub(McpConnectorRepository::class), $subagentScope);
            $hub = $this->createStub(HubInterface::class);
            $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$published): string {
                $published[] = $update->getTopics()[0];

                return 'id';
            });
            $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
            $rpcCalls->method('pollResponse')->willReturn(null);
            $pool = new McpConnectionPool(new McpConnectionFactory(
                new NullLogger(),
                $context,
                $rpcCalls,
                new DeviceRpcPublisher($hub),
                new ChatCancellation(new ArrayAdapter()),
                new MockHttpClient(),
                new McpTokenProvider($this->createStub(OAuthTokenClient::class), $this->createStub(McpConnectorRepository::class), $this->createStub(EntityManagerInterface::class), new MockClock()),
                callTimeout: 1,
                turnBudget: 60.0,
            ));
            $inner = $this->createStub(ToolboxInterface::class);
            $inner->method('getTools')->willReturn([]);
            $toolbox = new McpToolbox($inner, $catalog, $pool, new EventDispatcher(), $this->createStub(ConnectorAuthNotifier::class));

            self::assertSame(['device_macbook_'.$tool], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
            try {
                $toolbox->execute(new ToolCall('call-'.$i, 'device_macbook_'.$tool, []));
                self::fail('The silent device must fail the call.');
            } catch (ToolExecutionException) {
            } finally {
                $pool->reset();
            }

            self::assertNotSame([], $published);
            $topics[$i] = array_unique($published);
            self::assertSame([\sprintf('user/1/device/%s/session/%s', $device->getPublicId(), $session->getPublicId())], $topics[$i]);
        }

        self::assertNotSame($topics[0], $topics[1]);
    }

    private function tiers(): ConfiguredTiers
    {
        return new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => 'private', 'inline_memory' => true, 'vision' => false,
        ]]);
    }
}
