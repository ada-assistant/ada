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

namespace App\Mcp;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Privacy\PrivacyPolicy;
use App\Repository\McpConnectorRepository;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The single runtime entry point onto the remote tool sources the current conversation can use —
 * everything else (App\Ai\Toolbox\McpToolbox, App\Tool\Skill\SkillCatalog,
 * App\Tool\Skill\SkillReadTool, App\Tool\Support\ToolMetadataRegistry) reads through this. The only
 * sources are the App\Entity\UserDevice the current conversation is linked to — gated by
 * deviceSource() below —
 * and the owner's App\Entity\McpConnector rows, gated by connectorSources().
 *
 * Reads the snapshot column of each source (App\Entity\UserDevice::$toolsSnapshot), never the network:
 * discovery is a deliberate step (`POST /api/cli/session`, or a connector's refresh): a per-turn
 * `tools/list` round-trip would move the prompt prefix and cost a network call on every turn.
 *
 * Outside a conversation context (App\Ai\Debug\PromptBudgetReporter builds its own Input with no
 * owner) every method degrades to "no remote sources" rather than throwing.
 *
 * @phpstan-import-type RemoteToolSnapshot from RemoteToolSourceInterface
 * @phpstan-import-type Skill from \App\Tool\Skill\SkillCatalog
 */
class McpCatalog implements ResetInterface
{
    /** @var list<RemoteToolSourceInterface>|null */
    private ?array $sources = null;

    private ?Conversation $sourcesFor = null;

    // a delegated sub-task reads a different tier and never gets the device, so what was built for
    // the parent turn must not be served to it (nor the other way round)
    private ?string $sourcesScope = null;

    public function __construct(
        private readonly ConversationContext $conversationContext,
        private readonly PrivacyPolicy $privacyPolicy,
        private readonly McpConnectorRepository $connectors,
        private readonly SubagentScope $subagentScope,
        private readonly ClockInterface $clock = new NativeClock(),
        #[Autowire('%env(int:ada:ADA_DEVICE_ONLINE_GRACE)%')]
        private readonly int $onlineGrace = 45,
    ) {
    }

    /**
     * @return list<Tool>
     */
    public function tools(): array
    {
        $tools = [];

        foreach ($this->sources() as $source) {
            foreach ($this->entries($source) as $entry) {
                $tools[] = $this->toTool($source, $entry);
            }
        }

        // deterministic: the snapshot is already sorted (McpSnapshotBuilder)
        usort($tools, static fn (Tool $a, Tool $b): int => $a->getName() <=> $b->getName());

        return $tools;
    }

    /**
     * @return ?array{source: RemoteToolSourceInterface, raw: string}
     */
    public function resolve(string $toolName): ?array
    {
        return $this->index()[$toolName] ?? null;
    }

    /**
     * The single tool App\Ai\Toolbox\McpToolbox needs a Symfony\AI\Platform\Tool\Tool for, to
     * dispatch the vendor tool-call events — cheaper than rebuilding the full tools() list per call.
     */
    public function definition(string $toolName): ?Tool
    {
        $resolved = $this->resolve($toolName);
        if (null === $resolved) {
            return null;
        }

        $entry = $this->snapshotEntry($resolved['source'], $resolved['raw']);

        return null !== $entry ? $this->toTool($resolved['source'], $entry) : null;
    }

    public function metadataFor(string $toolName): ?ToolMetadata
    {
        $definition = $this->definition($toolName);

        return null !== $definition ? ToolMetadata::fromTool($definition) : null;
    }

    /**
     * @return array<string, Skill> keyed by skill_id, merged last into App\Tool\Skill\SkillCatalog::all()
     */
    public function skills(): array
    {
        $skills = [];

        foreach ($this->sources() as $source) {
            // nothing to read first: the tools are already there
            if ($source->disclosure()->isAlwaysOn()) {
                continue;
            }

            $toolNames = array_map(
                static fn (array $entry): string => McpToolNaming::toolName($source, $entry['name']),
                $this->entries($source),
            );

            if ([] === $toolNames) {
                continue;
            }

            $skillId = McpToolNaming::skillId($source);
            $skills[$skillId] = [
                'skill_id' => $skillId,
                'name' => $skillId,
                'description' => $source->describe(),
                // the setup gate already happened at the source: only the device the current
                // conversation is linked to ever reaches sources() in the first place
                'requires_setup' => false,
                // discovered at runtime (a device that just came online): SkillCatalogInputProcessor
                // keeps these at the very end of the catalog, so their appearance only ever
                // appends to the prompt prefix
                'runtime' => true,
                'tools' => $toolNames,
            ];
        }

        return $skills;
    }

    public function skillBody(string $skillId): ?string
    {
        foreach ($this->sources() as $source) {
            if (McpToolNaming::skillId($source) === $skillId) {
                return $this->renderSkillBody($source);
            }
        }

        return null;
    }

    public function reset(): void
    {
        $this->sources = null;
        $this->sourcesFor = null;
        $this->sourcesScope = null;
    }

    // the conversation's session, when it belongs to the conversation's own device
    private function boundSession(Conversation $conversation): ?DeviceSession
    {
        $session = $conversation->getDeviceSession();

        return null !== $session && $session->getDevice()->getId() === $conversation->getDevice()?->getId() ? $session : null;
    }

    /**
     * @return list<RemoteToolSnapshot> a bound device's tools are its session's, never the device-wide snapshot
     */
    private function snapshotOf(RemoteToolSourceInterface $source): array
    {
        $conversation = $this->conversationContext->get();
        if ($source instanceof UserDevice && $conversation instanceof Conversation) {
            $session = $this->boundSession($conversation);
            if (null !== $session) {
                return $session->getToolsSnapshot() ?? [];
            }
        }

        return $source->getToolsSnapshot() ?? [];
    }

    /**
     * @return list<RemoteToolSourceInterface> built once per conversation: the model's turn asks for it many times
     */
    private function sources(): array
    {
        $conversation = $this->conversationContext->get();
        // a connector acts with the owner's tokens: the other people of a shared thread must not drive it
        if (!$conversation instanceof Conversation || $conversation->isShared()) {
            return [];
        }

        $scope = ($this->subagentScope->isActive() ? 'sub:' : 'turn:').$this->privacyPolicy->effectiveLevel()->value;
        if (null !== $this->sources && $this->sourcesFor === $conversation && $this->sourcesScope === $scope) {
            return $this->sources;
        }

        $sources = [];
        $device = $this->deviceSource($conversation);
        if (null !== $device) {
            $sources[] = $device;
        }
        foreach ($this->connectorSources($conversation) as $connector) {
            $sources[] = $connector;
        }

        $this->sourcesFor = $conversation;
        $this->sourcesScope = $scope;

        return $this->sources = $sources;
    }

    /**
     * The owner's MCP connectors the model may use in this conversation: confidentiality first (a
     * PRIVATE connector never reaches a PUBLIC tier, the same rule as a fact), a terminal only gets
     * the ones opened to it, and what the owner
     * blocked or left to approve is dealt with per tool by entries().
     *
     * @return list<McpConnector>
     */
    private function connectorSources(Conversation $conversation): array
    {
        $owner = $conversation->getOwner();
        if (!$owner instanceof User) {
            return [];
        }

        $level = $this->privacyPolicy->effectiveLevel();
        $terminal = $conversation->isCli();

        return array_values(array_filter(
            $this->connectors->findUsableByOwner($owner),
            static fn (McpConnector $connector): bool => $level->canRead($connector->getPrivacy())
                && (!$terminal || $connector->isAllowTerminal()),
        ));
    }

    /**
     * The conditions under which the current conversation's linked device lends its tools to this
     * turn:
     * (1) a conversation is in scope and linked to a device at all; (2) never for a scheduled
     * channel, which has nobody to approve a tool call or notice an offline device; (3) the device
     * must actually be online; (4) confidentiality — a device's disk content is PRIVATE by
     * construction (App\Privacy\PrivacyPolicy), so it only reaches a PRIVATE tier unless the device
     * owner explicitly opted in. Inside a delegated sub-task the privacy check runs with the
     * sub-task's own tier, and entries() narrows the device to what UserDevice::allowsInSubtask() lets through.
     */
    private function deviceSource(Conversation $conversation): ?UserDevice
    {
        $device = $conversation->getDevice();
        if (null === $device) {
            return null;
        }

        if ($conversation->isScheduled()) {
            return null;
        }

        // bound to a process: it is that process that must be alive (the device's own heartbeat is kept
        // fresh by every other terminal, even when this one is long dead); unbound, the device answers
        $session = $this->boundSession($conversation);
        if (null !== $session ? !$session->isAlive($this->clock->now(), $this->onlineGrace) : !$device->isAvailable($this->clock->now(), $this->onlineGrace)) {
            return null;
        }

        if (PrivacyLevel::PRIVATE !== $this->privacyPolicy->effectiveLevel() && !$device->isAllowPublicTiers()) {
            return null;
        }

        return $device;
    }

    /**
     * @return array<string, array{source: RemoteToolSourceInterface, raw: string}>
     */
    private function index(): array
    {
        $index = [];
        foreach ($this->sources() as $source) {
            foreach ($this->entries($source) as $entry) {
                $index[McpToolNaming::toolName($source, $entry['name'])] = ['source' => $source, 'raw' => $entry['name']];
            }
        }

        return $index;
    }

    /**
     * What the model may see: a tool the owner blocked does not exist for it, and a scheduled turn
     * only gets what needs no approval — nobody is there to give it, and App\EventListener\ToolCallApprovalListener
     * lets a scheduled conversation through without asking.
     *
     * @return list<RemoteToolSnapshot>
     */
    private function entries(RemoteToolSourceInterface $source): array
    {
        $scheduled = $this->conversationContext->get()?->isScheduled() ?? false;
        $subtaskDevice = $this->subagentScope->isActive() && $source instanceof UserDevice;

        return array_values(array_filter(
            $this->snapshotOf($source),
            static function (array $entry) use ($source, $scheduled, $subtaskDevice): bool {
                if ($subtaskDevice && !$source->allowsInSubtask($entry)) {
                    return false;
                }

                $decision = $source->approvalFor($entry);

                return PolicyDecision::DENY !== $decision && (!$scheduled || PolicyDecision::ALLOW === $decision);
            },
        ));
    }

    /**
     * @param RemoteToolSnapshot $entry
     */
    private function toTool(RemoteToolSourceInterface $source, array $entry): Tool
    {
        $name = McpToolNaming::toolName($source, $entry['name']);
        $description = $entry['description'] ?? $entry['title'] ?? $entry['name'];

        return new Tool(
            new ExecutionReference(McpToolProxy::class, '__invoke'),
            $name,
            $description,
            $entry['input_schema'],
            [ToolMetadata::KEY => $this->metadataFrom($source, $entry)],
        );
    }

    /**
     * @param RemoteToolSnapshot $entry
     */
    private function metadataFrom(RemoteToolSourceInterface $source, array $entry): ToolMetadata
    {
        return new ToolMetadata(
            // a literal display string, not a translation key — the translator returns an
            // unknown key unchanged, so this renders as-is wherever a real key would be trans()'d
            $entry['title'] ?? $entry['name'],
            $source->icon(),
            $source->approvalFor($entry),
            $source->disclosure(),
            ToolMetadata::UNSHARED,
        );
    }

    /**
     * @return RemoteToolSnapshot|null
     */
    private function snapshotEntry(RemoteToolSourceInterface $source, string $rawName): ?array
    {
        foreach ($this->entries($source) as $entry) {
            if ($entry['name'] === $rawName) {
                return $entry;
            }
        }

        return null;
    }

    private function renderSkillBody(RemoteToolSourceInterface $source): string
    {
        $toolLines = array_map(
            static fn (array $entry): string => \sprintf('- `%s` — %s', McpToolNaming::toolName($source, $entry['name']), $entry['description'] ?? $entry['title'] ?? $entry['name']),
            $this->entries($source),
        );

        $intro = trim((string) $source->getInstructions());
        if ('' === $intro) {
            $intro = $source->describe();
        }

        return \sprintf("# %s\n\n%s\n\n## Tools\n\n%s", $source->getLabel(), $intro, implode("\n", $toolLines));
    }
}
