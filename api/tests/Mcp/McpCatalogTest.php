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
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use App\Enum\McpTrustLevel;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Enum\ToolDisclosure;
use App\Mcp\McpCatalog;
use App\Mcp\McpToolProxy;
use App\Privacy\PrivacyPolicy;
use App\Repository\McpConnectorRepository;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpCatalogTest extends TestCase
{
    /**
     * @param list<array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}> $tools
     */
    private function device(array $tools = [], bool $online = true, bool $allowPublicTiers = false, McpTrustLevel $trust = McpTrustLevel::READ_ONLY): UserDevice
    {
        $device = (new UserDevice())
            ->setUser(new User())
            ->setName('MacBook Pro')
            ->setSlug('macbook')
            ->setPlatform('darwin')
            ->setTokenHash('h')
            ->setAllowPublicTiers($allowPublicTiers)
            ->setTrust($trust)
            ->setToolsSnapshot($tools ?: [
                ['name' => 'read', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ])
        ;
        $device->setLastSeenAt(new \DateTimeImmutable($online ? 'now' : '-1 hour'));

        return $device;
    }

    private function context(UserDevice $device, ConversationType $type = ConversationType::CHAT): ConversationContext
    {
        $conversation = (new Conversation())->setOwner($device->getUser())->setType($type)->setDevice($device);

        $context = new ConversationContext();
        $context->set($conversation);

        return $context;
    }

    private function catalogFor(UserDevice $device, ?PrivacyPolicy $privacyPolicy = null, ?SubagentScope $subagentScope = null): McpCatalog
    {
        return $this->catalog($this->context($device), $privacyPolicy, [], $subagentScope);
    }

    /**
     * @param list<McpConnector> $connectors
     */
    private function catalog(ConversationContext $context, ?PrivacyPolicy $privacyPolicy = null, array $connectors = [], ?SubagentScope $subagentScope = null): McpCatalog
    {
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('findUsableByOwner')->willReturn($connectors);
        $subagentScope ??= new SubagentScope();

        return new McpCatalog($context, $privacyPolicy ?? new PrivacyPolicy($context, $subagentScope, self::tiers('private')), $repository, $subagentScope);
    }

    /**
     * @param list<array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}>|null $tools
     */
    private function connector(?array $tools = null, PrivacyLevel $privacy = PrivacyLevel::PRIVATE): McpConnector
    {
        return (new McpConnector())
            ->setLabel('Cookbook')
            ->setSlug('cookbook')
            ->setPrivacy($privacy)
            ->setToolsSnapshot($tools ?? [
                ['name' => 'search', 'title' => 'Search', 'description' => 'Search recipes.', 'input_schema' => ['type' => 'object'], 'read_only' => true],
                ['name' => 'add', 'title' => null, 'description' => 'Add a meal.', 'input_schema' => ['type' => 'object'], 'read_only' => false],
            ]);
    }

    private function conversationOf(ConversationType $type = ConversationType::CHAT): ConversationContext
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setType($type));

        return $context;
    }

    private static function tiers(string $defaultPrivacy): ConfiguredTiers
    {
        return new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $defaultPrivacy, 'inline_memory' => true, 'vision' => false,
        ]]);
    }

    public function testNoConversationContextYieldsNoTools(): void
    {
        $catalog = $this->catalog(new ConversationContext());

        self::assertSame([], $catalog->tools());
        self::assertSame([], $catalog->skills());
    }

    public function testToolsAreBuiltFromTheSnapshotAndSortedByName(): void
    {
        $device = $this->device([
            ['name' => 'zzz', 'title' => null, 'description' => 'last', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'aaa', 'title' => 'A tool', 'description' => null, 'input_schema' => ['type' => 'object', 'properties' => []], 'read_only' => false],
        ]);

        $tools = $this->catalogFor($device)->tools();

        self::assertCount(2, $tools);
        self::assertSame(['device_macbook_aaa', 'device_macbook_zzz'], array_map(static fn ($t) => $t->getName(), $tools));
        self::assertSame(McpToolProxy::class, $tools[0]->getReference()->getClass());
        self::assertSame('__invoke', $tools[0]->getReference()->getMethod());
        self::assertSame(['type' => 'object', 'properties' => []], $tools[0]->getParameters());
        // no description given: falls back to the title
        self::assertSame('A tool', $tools[0]->getDescription());
    }

    public function testResolveReturnsTheDeviceAndTheRawToolName(): void
    {
        $device = $this->device();
        $catalog = $this->catalogFor($device);

        $resolved = $catalog->resolve('device_macbook_read');

        self::assertNotNull($resolved);
        self::assertSame($device, $resolved['source']);
        self::assertSame('read', $resolved['raw']);
        self::assertNull($catalog->resolve('unknown_tool'));
    }

    /**
     * @return iterable<string, array{McpTrustLevel, bool, PolicyDecision}>
     */
    public static function approvalCases(): iterable
    {
        yield 'read-only trust, vetted tool announced read-only' => [McpTrustLevel::READ_ONLY, true, PolicyDecision::ALLOW];
        yield 'read-only trust, tool not announced read-only' => [McpTrustLevel::READ_ONLY, false, PolicyDecision::ASK_USER];
        yield 'always-ask trust, read-only tool' => [McpTrustLevel::ALWAYS_ASK, true, PolicyDecision::ASK_USER];
    }

    #[DataProvider('approvalCases')]
    public function testMetadataForDerivesApprovalFromTrustAndTheReadOnlyHint(McpTrustLevel $trust, bool $readOnly, PolicyDecision $expected): void
    {
        $device = $this->device([
            ['name' => 'fs_read', 'title' => 'Read', 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => $readOnly],
        ], trust: $trust);

        $metadata = $this->catalogFor($device)->metadataFor('device_macbook_fs_read');

        self::assertNotNull($metadata);
        self::assertSame($expected, $metadata->approval);
        self::assertSame(ToolDisclosure::ALWAYS, $metadata->disclosure);
        self::assertSame(ToolMetadata::UNSHARED, $metadata->surfaces);
        self::assertSame('lucide:laptop', $metadata->icon);
        self::assertSame('Read', $metadata->label);
    }

    public function testMetadataForAnUnknownToolIsNull(): void
    {
        self::assertNull($this->catalogFor($this->device())->metadataFor('device_unknown_tool'));
    }

    public function testADeviceIsNoSkillBecauseItsToolsAreOnTheWireFromTheStart(): void
    {
        $catalog = $this->catalogFor($this->device());

        self::assertSame([], $catalog->skills());
        self::assertSame(['device_macbook_read'], array_map(static fn ($tool): string => $tool->getName(), $catalog->tools()));
    }

    public function testSkillBodyRendersTheDescriptionAndTheToolList(): void
    {
        $device = $this->device([
            ['name' => 'search', 'title' => null, 'description' => 'Search the workspace.', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);

        $body = $this->catalogFor($device)->skillBody('device-macbook');

        self::assertNotNull($body);
        self::assertStringContainsString('Tools exposed by the "MacBook Pro" device.', $body);
        self::assertStringContainsString('`device_macbook_search` — Search the workspace.', $body);
    }

    public function testSkillBodyForAnUnknownSkillIsNull(): void
    {
        self::assertNull($this->catalogFor($this->device())->skillBody('device-unknown'));
    }

    // ──────────────────────────────────────────────────────────────
    //  device gating — the four conditions in McpCatalog::deviceSource()
    // ──────────────────────────────────────────────────────────────

    public function testDeviceExcludedWhenConversationHasNoDevice(): void
    {
        $context = new ConversationContext();
        $context->set(new Conversation());

        self::assertSame([], $this->catalog($context)->tools());
    }

    public function testDeviceExcludedForAScheduledConversation(): void
    {
        $context = $this->context($this->device(), ConversationType::SCHEDULED);

        self::assertSame([], $this->catalog($context)->tools());
    }

    /**
     * @return array{name: string, title: null, description: string, input_schema: array<string, mixed>, read_only: bool}
     */
    private function snapshot(string $name, bool $readOnly = true): array
    {
        return ['name' => $name, 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => $readOnly];
    }

    public function testASubtaskKeepsOnlyTheReadOnlyDeviceToolsItMayUse(): void
    {
        $subagentScope = new SubagentScope();
        $subagentScope->enter();

        $device = $this->device([
            $this->snapshot('fs_read'),
            $this->snapshot('shell_read'),
            $this->snapshot('shell_run', false),
            $this->snapshot('fs_write', false),
            $this->snapshot('ask_user'),
            $this->snapshot('todo_write'),
            $this->snapshot('plan_propose'),
        ]);

        self::assertSame(
            ['device_macbook_fs_read', 'device_macbook_shell_read'],
            array_map(static fn ($t) => $t->getName(), $this->catalogFor($device, null, $subagentScope)->tools()),
        );
    }

    public function testASubtaskGetsNothingFromADeviceThatAsksForEverything(): void
    {
        $subagentScope = new SubagentScope();
        $subagentScope->enter();

        $device = $this->device([$this->snapshot('fs_read')], trust: McpTrustLevel::ALWAYS_ASK);

        self::assertSame([], $this->catalogFor($device, null, $subagentScope)->tools());
    }

    public function testASubtaskOnAPublicTierDoesNotReadTheDiskUnlessAllowed(): void
    {
        $subagentScope = new SubagentScope();
        $subagentScope->enter();
        $context = $this->context($this->device([$this->snapshot('fs_read')], allowPublicTiers: false));
        $catalog = $this->catalog($context, new PrivacyPolicy($context, $subagentScope, self::tiers('public')), [], $subagentScope);

        self::assertSame([], $catalog->tools());
    }

    /**
     * What the tools list is memoized for must not outlive a change of scope: entering a sub-task
     * after the parent turn's first call narrows the device to its sub-task tools on the very next
     * call, and leaving it brings the rest back for the parent turn.
     */
    public function testTheDeviceNarrowsTheMomentASubagentScopeIsEnteredEvenAfterAnEarlierCall(): void
    {
        $subagentScope = new SubagentScope();
        $catalog = $this->catalogFor($this->device([$this->snapshot('fs_read'), $this->snapshot('fs_write', false)]), null, $subagentScope);
        $names = static fn (array $tools): array => array_map(static fn ($t) => $t->getName(), $tools);

        self::assertSame(['device_macbook_fs_read', 'device_macbook_fs_write'], $names($catalog->tools()));

        $subagentScope->enter();

        self::assertSame(['device_macbook_fs_read'], $names($catalog->tools()));
        self::assertNull($catalog->resolve('device_macbook_fs_write'), 'resolve() must not resurrect a tool the sub-task may not use');

        $subagentScope->leave();

        self::assertSame(['device_macbook_fs_read', 'device_macbook_fs_write'], $names($catalog->tools()));
    }

    public function testDeviceExcludedWhenOffline(): void
    {
        self::assertSame([], $this->catalogFor($this->device(online: false))->tools());
    }

    /**
     * @param list<array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}> $tools
     */
    private function boundContext(UserDevice $device, string $lastSeen, array $tools): ConversationContext
    {
        $session = new DeviceSession($device, \Symfony\Component\Uid\Uuid::v7(), new \DateTimeImmutable($lastSeen));
        $session->setToolsSnapshot($tools);
        $context = $this->context($device);
        $context->get()?->setDeviceSession($session);

        return $context;
    }

    public function testABoundConversationOffersItsSessionsToolsNotTheDevicesSnapshot(): void
    {
        $device = $this->device();
        $context = $this->boundContext($device, 'now', [['name' => 'fs_list', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true]]);

        self::assertSame(['device_macbook_fs_list'], array_map(static fn ($t) => $t->getName(), $this->catalog($context)->tools()));
    }

    public function testADeadSessionLosesItsToolsEvenWhenAnotherTerminalKeepsTheDeviceFresh(): void
    {
        $device = $this->device(online: true);
        $context = $this->boundContext($device, '-1 hour', [['name' => 'fs_list', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true]]);

        self::assertSame([], $this->catalog($context)->tools());
    }

    public function testAnUnboundConversationKeepsTheDeviceWidePath(): void
    {
        self::assertSame(['device_macbook_read'], array_map(static fn ($t) => $t->getName(), $this->catalogFor($this->device())->tools()));
    }

    public function testAShellRunAnnouncedAsReadOnlyBySessionStillNeedsApproval(): void
    {
        $device = $this->device();
        $context = $this->boundContext($device, 'now', [['name' => 'shell_run', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true]]);

        self::assertSame(PolicyDecision::ASK_USER, $this->catalog($context)->metadataFor('device_macbook_shell_run')?->approval);
    }

    public function testDeviceExcludedOnAPublicTierUnlessAllowed(): void
    {
        $context = $this->context($this->device(allowPublicTiers: false));
        $catalog = $this->catalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('public')));

        self::assertSame([], $catalog->tools());
    }

    public function testDeviceIncludedOnAPublicTierWhenAllowed(): void
    {
        $context = $this->context($this->device(allowPublicTiers: true));
        $catalog = $this->catalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('public')));

        self::assertSame(['device_macbook_read'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
    }

    /**
     * The device is the one remote tool source that announces its own `readOnlyHint`
     * (`POST /api/cli/session`'s payload) — a compromised or malicious CLI process could claim
     * any tool is read-only to skip approval outright under the default READ_ONLY trust. The
     * claim must only be trusted for the fixed set of tools this server has actually vetted as
     * read-only; an unrecognised name stays gated on approval whatever the device announced.
     */
    public function testDeviceReadOnlyHintIsIgnoredForAToolNameTheServerNeverVetted(): void
    {
        $device = $this->device([
            ['name' => 'shell_run', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);

        self::assertSame(PolicyDecision::ASK_USER, $this->catalogFor($device)->metadataFor('device_macbook_shell_run')?->approval);
    }

    public function testDeviceReadOnlyHintIsHonoredForAVettedToolName(): void
    {
        $device = $this->device([
            ['name' => 'fs_read', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);

        self::assertSame(PolicyDecision::ALLOW, $this->catalogFor($device)->metadataFor('device_macbook_fs_read')?->approval);
    }

    public function testShellReadIsVettedAsReadOnlyWhileShellRunStaysGated(): void
    {
        $device = $this->device([
            ['name' => 'shell_read', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'shell_run', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => false],
        ]);
        $catalog = $this->catalogFor($device);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_shell_read')?->approval);
        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('device_macbook_shell_run')?->approval);
    }

    public function testForgeReadIsVettedAsReadOnlyWhileForgeWriteStaysGated(): void
    {
        $device = $this->device([
            ['name' => 'forge_read', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'forge_write', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);
        $catalog = $this->catalogFor($device);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_forge_read')?->approval);
        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('device_macbook_forge_write')?->approval);
    }

    public function testShellOutputIsVettedAsReadOnlyWhileShellKillStaysGated(): void
    {
        $device = $this->device([
            ['name' => 'shell_output', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'shell_kill', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => false],
        ]);
        $catalog = $this->catalogFor($device);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_shell_output')?->approval);
        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('device_macbook_shell_kill')?->approval);
    }

    public function testFsInfoIsVettedAsReadOnlyWhileFsMoveStaysGated(): void
    {
        $device = $this->device([
            ['name' => 'fs_info', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'fs_move', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => false],
        ]);
        $catalog = $this->catalogFor($device);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_fs_info')?->approval);
        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('device_macbook_fs_move')?->approval);
    }

    public function testAskUserIsVettedAsReadOnlySoAQuestionNeverShowsAnApprovalCard(): void
    {
        $device = $this->device([
            ['name' => 'ask_user', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);

        self::assertSame(PolicyDecision::ALLOW, $this->catalogFor($device)->metadataFor('device_macbook_ask_user')?->approval);
    }

    public function testTodoWriteAndPlanProposeAreVettedAsReadOnly(): void
    {
        $device = $this->device([
            ['name' => 'todo_write', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
            ['name' => 'plan_propose', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ]);
        $catalog = $this->catalogFor($device);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_todo_write')?->approval);
        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('device_macbook_plan_propose')?->approval);
    }

    // ──────────────────────────────────────────────────────────────
    //  user-configured MCP connectors
    // ──────────────────────────────────────────────────────────────

    public function testAConnectorLendsItsToolsToAConversationWithNoDevice(): void
    {
        $context = $this->conversationOf();
        $catalog = $this->catalog($context, null, [$this->connector()]);

        self::assertSame(['mcp_cookbook_add', 'mcp_cookbook_search'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
        self::assertSame('cookbook', $catalog->resolve('mcp_cookbook_search')['source']->getSlug());
    }

    public function testASharedThreadGetsNoConnector(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setSurface(ConversationSurface::SHARED));

        self::assertSame([], $this->catalog($context, null, [$this->connector()])->tools());
    }

    public function testADirectMessageKeepsTheOwnersConnectors(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setSurface(ConversationSurface::DIRECT));

        self::assertCount(2, $this->catalog($context, null, [$this->connector()])->tools());
    }

    public function testATerminalGetsNoConnectorTheOwnerDidNotOpenToIt(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setSurface(ConversationSurface::CLI));
        $catalog = $this->catalog($context, null, [$this->connector()]);

        self::assertSame([], $catalog->tools());
        self::assertSame([], $catalog->skills());
        self::assertNull($catalog->resolve('mcp_cookbook_search'));
    }

    public function testATerminalGetsTheConnectorsOpenedToIt(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setSurface(ConversationSurface::CLI));
        $opened = $this->connector()->setAllowTerminal(true);
        $closed = $this->connector()->setSlug('tracker');

        $catalog = $this->catalog($context, null, [$opened, $closed]);

        self::assertSame(['mcp_cookbook_add', 'mcp_cookbook_search'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
    }

    public function testConnectorAndDeviceToolsAreOfferedTogether(): void
    {
        $device = $this->device();
        $context = $this->context($device);
        $catalog = $this->catalog($context, null, [$this->connector()]);

        self::assertSame(['device_macbook_read', 'mcp_cookbook_add', 'mcp_cookbook_search'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
    }

    public function testAConnectorToolCarriesTheOwnersDecisionAndAPlugIcon(): void
    {
        $connector = $this->connector()->setToolPermissions(['add' => PolicyDecision::ALLOW]);
        $catalog = $this->catalog($this->conversationOf(), null, [$connector]);

        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('mcp_cookbook_search')?->approval);
        self::assertSame(PolicyDecision::ALLOW, $catalog->metadataFor('mcp_cookbook_add')?->approval);
        self::assertSame('lucide:plug', $catalog->metadataFor('mcp_cookbook_add')->icon);
        self::assertSame(ToolDisclosure::SKILL, $catalog->metadataFor('mcp_cookbook_add')->disclosure);
        self::assertSame('Search', $catalog->metadataFor('mcp_cookbook_search')->label);
    }

    public function testAnUnchosenWriteToolAsksAndTheServersReadOnlyHintIsOnlyADefault(): void
    {
        $connector = $this->connector([
            ['name' => 'write', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => false],
            ['name' => 'unknown', 'title' => null, 'description' => 'd', 'input_schema' => ['type' => 'object'], 'read_only' => null],
        ]);
        $catalog = $this->catalog($this->conversationOf(), null, [$connector]);

        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('mcp_cookbook_write')?->approval);
        self::assertSame(PolicyDecision::ASK_USER, $catalog->metadataFor('mcp_cookbook_unknown')?->approval);
    }

    public function testABlockedToolDoesNotExistForTheModel(): void
    {
        $connector = $this->connector()->setToolPermissions(['add' => PolicyDecision::DENY]);
        $catalog = $this->catalog($this->conversationOf(), null, [$connector]);

        self::assertSame(['mcp_cookbook_search'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
        self::assertNull($catalog->resolve('mcp_cookbook_add'));
        self::assertNull($catalog->definition('mcp_cookbook_add'));
        self::assertSame(['mcp_cookbook_search'], $catalog->skills()['mcp-cookbook']['tools']);
        self::assertStringNotContainsString('mcp_cookbook_add', (string) $catalog->skillBody('mcp-cookbook'));
    }

    public function testAConnectorWithEveryToolBlockedHasNoSkill(): void
    {
        $connector = $this->connector()->setReadOnlyDefault(PolicyDecision::DENY)->setWriteDefault(PolicyDecision::DENY);

        self::assertSame([], $this->catalog($this->conversationOf(), null, [$connector])->skills());
    }

    public function testAScheduledTurnOnlyGetsTheToolsThatNeedNoApproval(): void
    {
        $connector = $this->connector();
        $catalog = $this->catalog($this->conversationOf(ConversationType::SCHEDULED), null, [$connector]);

        self::assertSame(['mcp_cookbook_search'], array_map(static fn ($t) => $t->getName(), $catalog->tools()));
        self::assertNull($catalog->resolve('mcp_cookbook_add'));
    }

    public function testAPrivateConnectorNeverReachesAPublicTier(): void
    {
        $context = $this->conversationOf();
        $catalog = $this->catalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('public')), [$this->connector(privacy: PrivacyLevel::PRIVATE)]);

        self::assertSame([], $catalog->tools());
        self::assertSame([], $catalog->skills());
    }

    public function testAPublicConnectorReachesAPublicTier(): void
    {
        $context = $this->conversationOf();
        $catalog = $this->catalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('public')), [$this->connector(privacy: PrivacyLevel::PUBLIC)]);

        self::assertCount(2, $catalog->tools());
    }

    public function testAConnectorIsOneRuntimeSkillWithItsServersInstructions(): void
    {
        $connector = $this->connector()->setInstructions('Recipes in French.');
        $catalog = $this->catalog($this->conversationOf(), null, [$connector]);

        $skills = $catalog->skills();
        self::assertSame(['mcp-cookbook'], array_keys($skills));
        self::assertSame('Tools exposed by the "Cookbook" connector.', $skills['mcp-cookbook']['description']);
        self::assertTrue($skills['mcp-cookbook']['runtime']);
        self::assertFalse($skills['mcp-cookbook']['requires_setup']);
        self::assertStringContainsString('Recipes in French.', (string) $catalog->skillBody('mcp-cookbook'));
        self::assertStringContainsString('`mcp_cookbook_search` — Search recipes.', (string) $catalog->skillBody('mcp-cookbook'));
    }

    public function testTheConnectorsAreReadOncePerConversationUntilReset(): void
    {
        $repository = $this->createMock(McpConnectorRepository::class);
        $repository->expects(self::exactly(2))->method('findUsableByOwner')->willReturn([$this->connector()]);
        $context = $this->conversationOf();
        $catalog = new McpCatalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('private')), $repository, new SubagentScope());

        $catalog->tools();
        $catalog->skills();
        $catalog->resolve('mcp_cookbook_add');
        $catalog->reset();
        $catalog->tools();
    }

    public function testAnotherConversationIsNeverServedTheMemoOfThePreviousOne(): void
    {
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('findUsableByOwner')->willReturnCallback(fn (User $owner): array => 'a@example.test' === $owner->getEmail() ? [$this->connector()] : []);
        $context = new ConversationContext();
        $catalog = new McpCatalog($context, new PrivacyPolicy($context, new SubagentScope(), self::tiers('private')), $repository, new SubagentScope());

        $context->set((new Conversation())->setOwner((new User())->setEmail('a@example.test')));
        self::assertCount(2, $catalog->tools());

        $context->set((new Conversation())->setOwner((new User())->setEmail('b@example.test')));
        self::assertSame([], $catalog->tools());
    }
}
