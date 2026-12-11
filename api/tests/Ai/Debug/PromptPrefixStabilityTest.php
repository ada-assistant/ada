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

namespace App\Tests\Ai\Debug;

use App\Ai\ConversationContext;
use App\Ai\Debug\PromptBudgetReporter;
use App\Ai\InputProcessor\SkillCatalogInputProcessor;
use App\Ai\Round\Round;
use App\Ai\Round\SkillScopedToolRoundProcessor;
use App\Ai\Round\ToolGatingRoundProcessor;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Mcp\McpCatalog;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The append-only contract on the tools[] block.
 *
 * A self-hosted backend (llama.cpp caches per slot, on an exact token prefix) re-uses nothing past
 * the first token that differs, and the tool definitions are re-sent on every completion. So what
 * a skill unlock must never do is *rewrite* the block: the pre-unlock list has to stay a genuine
 * prefix of the post-unlock one, or the whole prompt after it is re-prefilled.
 *
 * Left in container order it did exactly that: an unlocked tool landed near the front. Measured before
 * ToolOrderInputProcessor existed: reading a skill dropped the shared prefix to 2 of 14 tools, and
 * to none at all for `delegate`. Nothing about that is visible by reading the diff of a new tool,
 * which is why it is asserted here.
 */
final class PromptPrefixStabilityTest extends KernelTestCase
{
    public function testReadingASkillOnlyAppendsToTheToolBlock(): void
    {
        $base = $this->toolNamesAfterReading([]);
        self::assertNotEmpty($base, 'the always-on toolset should never be empty');

        $checked = 0;
        foreach ($this->skillsClaimingTools() as $skillId) {
            $unlocked = $this->toolNamesAfterReading([$skillId]);
            ++$checked;

            self::assertSame(
                $base,
                \array_slice($unlocked, 0, \count($base)),
                \sprintf('Reading skill "%s" rewrote the tool block instead of appending to it.', $skillId),
            );
        }

        self::assertGreaterThan(0, $checked, 'no skill claims any tool — the contract is untested');
    }

    public function testTheAlwaysOnToolsComeFirstAndInAStableOrder(): void
    {
        $base = $this->toolNamesAfterReading([]);

        $registry = self::getContainer()->get(SetupAwareToolRegistry::class);
        self::assertInstanceOf(SetupAwareToolRegistry::class, $registry);
        $reporter = self::getContainer()->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        $gated = [];
        foreach ($reporter->allTools() as $tool) {
            if ($registry->isClassSetupAware($tool->getReference()->getClass())) {
                $gated[] = $tool->getName();
            }
        }

        $always = array_values(array_diff($base, $gated));
        $setUp = array_values(array_intersect($base, $gated));
        sort($always);
        sort($setUp);

        // the always-on block is the part every turn shares, so its order must come from the tools
        // themselves and not from the tagged iterator; the
        // tools only some setups allow come after, so they never move the ones everybody has
        self::assertSame([...$always, ...$setUp], $base);
    }

    /**
     * Unlocking a second skill must not disturb what the first one unlocked either — a
     * conversation accumulates them (see SkillUnlockListener).
     */
    public function testUnlockingASecondSkillStillOnlyAppends(): void
    {
        $skills = $this->skillsClaimingTools();
        if (\count($skills) < 2) {
            self::markTestSkipped('needs at least two tool-claiming skills');
        }

        $first = $this->toolNamesAfterReading([$skills[0]]);
        $both = $this->toolNamesAfterReading([$skills[0], $skills[1]]);

        self::assertSame($first, \array_slice($both, 0, \count($first)));
    }

    /**
     * The catalog partitions never-gated skills before setup-gated ones instead of merely
     * filtering the gated ones out — so the prefix a user with nothing configured sees must stay a
     * genuine prefix of what a fully-configured user sees, never a reordering of it.
     */
    public function testTheSkillCatalogPrefixIsIdenticalWhateverTheUserSetup(): void
    {
        $filesystem = new Filesystem();
        $dir = sys_get_temp_dir().'/ada-skill-catalog-prefix-test-'.uniqid();
        $filesystem->dumpFile($dir.'/always-a/SKILL.md', "---\nname: always-a\ndescription: Never gated.\n---\n\nBody.\n");
        $filesystem->dumpFile($dir.'/always-b/SKILL.md', "---\nname: always-b\ndescription: Never gated either.\n---\n\nBody.\n");
        $filesystem->dumpFile($dir.'/gated/SKILL.md', "---\nname: gated\ndescription: Setup required.\nrequires-setup: true\n---\n\nBody.\n");

        try {
            $catalog = new SkillCatalog($dir);

            $nothingConfigured = $this->skillSection($catalog, new SetupAwareToolRegistry([]));
            $everythingConfigured = $this->skillSection($catalog, new SetupAwareToolRegistry([new FakeSetupAwareTool('gated', true)]));

            self::assertNotSame($nothingConfigured, $everythingConfigured, 'the fixture must actually exercise a gated skill');
            self::assertStringStartsWith(
                $nothingConfigured,
                $everythingConfigured,
                'a configured user\'s catalog must extend the unconfigured one, not reorder it.',
            );
        } finally {
            $filesystem->remove($dir);
        }
    }

    /**
     * A runtime-discovered skill (an MCP server, a CLI device coming online) is never setup-gated,
     * so ranked on that flag alone it would land ahead of the gated bundled skills — splicing into
     * the catalog rather than appending to it, every time a device flips online or offline.
     */
    public function testARuntimeSkillOnlyEverAppendsToTheCatalog(): void
    {
        $filesystem = new Filesystem();
        $dir = sys_get_temp_dir().'/ada-skill-catalog-runtime-test-'.uniqid();
        $filesystem->dumpFile($dir.'/always/SKILL.md', "---\nname: always\ndescription: Never gated.\n---\n\nBody.\n");
        $filesystem->dumpFile($dir.'/gated/SKILL.md', "---\nname: gated\ndescription: Setup required.\nrequires-setup: true\n---\n\nBody.\n");

        $device = $this->createStub(McpCatalog::class);
        $device->method('skills')->willReturn(['device-laptop' => [
            'skill_id' => 'device-laptop', 'name' => 'device-laptop', 'description' => 'Local tools.',
            'requires_setup' => false, 'runtime' => true, 'tools' => ['device_laptop_fs_read'],
        ]]);

        try {
            $registry = new SetupAwareToolRegistry([new FakeSetupAwareTool('gated', true)]);
            $offline = $this->skillSection(new SkillCatalog($dir), $registry);
            $online = $this->skillSection(new SkillCatalog($dir, mcp: $device), $registry);

            self::assertStringContainsString('**device-laptop**', $online);
            self::assertStringStartsWith($offline, $online, 'a device coming online must extend the catalog, not reorder it.');
        } finally {
            $filesystem->remove($dir);
        }
    }

    private function skillSection(SkillCatalog $catalog, SetupAwareToolRegistry $registry): string
    {
        $input = new Input('gpt', new MessageBag(Message::forSystem('.')));
        (new SkillCatalogInputProcessor($catalog, $registry, new ConversationContext()))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }

    /**
     * Within the always-on rank, a tool no setup can ever remove must sort before one that is only
     * present because this particular user happens to have it configured — otherwise the two
     * interleave alphabetically and the byte at which two users' tools[] first diverge lands
     * wherever the first configured tool happens to sort, instead of at the very end of the block.
     */
    public function testTheAlwaysOnToolBlockPutsUngatedToolsFirst(): void
    {
        $neverGated = new Tool(new ExecutionReference('Acme\\NeverGated'), 'zzz_never_gated', 'Never gated.', null, [
            ToolMetadata::KEY => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY),
        ]);
        $setupGated = new Tool(new ExecutionReference(FakeSetupAwareTool::class), 'aaa_setup_gated', 'Currently allowed.', null, [
            ToolMetadata::KEY => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY),
        ]);

        $round = new Round('gpt', new MessageBag(Message::forSystem('.')), ['tools' => [$setupGated, $neverGated]]);

        $processor = new SkillScopedToolRoundProcessor(
            new SkillCatalog(sys_get_temp_dir().'/ada-nonexistent-skills-dir'),
            new ConversationContext(),
            new SetupAwareToolRegistry([new FakeSetupAwareTool('aaa_setup_gated', true)]),
        );
        $processor->process($round);

        /** @var list<Tool> $tools */
        $tools = array_values($round->getOptions()['tools']);

        // alphabetically "aaa_setup_gated" sorts first — the never-gated tool must win anyway
        self::assertSame(['zzz_never_gated', 'aaa_setup_gated'], array_map(static fn (Tool $t): string => $t->getName(), $tools));
    }

    /**
     * @param list<string> $skillsRead
     *
     * @return list<string>
     */
    private function toolNamesAfterReading(array $skillsRead): array
    {
        $container = self::getContainer();

        $reporter = $container->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        $bag = new MessageBag(Message::forSystem('.'));
        foreach ($skillsRead as $i => $skillId) {
            $call = new ToolCall('call-'.$i, 'skill_read', ['skill_id' => $skillId]);
            $bag->add(new ToolCallMessage($call, new Text('{}')));
        }

        $round = new Round('model', $bag, ['tools' => $reporter->allTools()]);

        // every round processor that touches $options['tools'], in priority order
        foreach ([ToolGatingRoundProcessor::class, SkillScopedToolRoundProcessor::class] as $class) {
            $container->get($class)->process($round);
        }

        /** @var list<Tool> $tools */
        $tools = array_values($round->getOptions()['tools'] ?? []);

        return array_map(static fn (Tool $tool): string => $tool->getName(), $tools);
    }

    /**
     * @return list<string>
     */
    private function skillsClaimingTools(): array
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);

        $ids = [];
        foreach ($catalog->all() as $skill) {
            if ([] !== $skill['tools']) {
                $ids[] = $skill['skill_id'];
            }
        }

        return $ids;
    }
}

final class FakeSetupAwareTool implements SetupAwareToolInterface
{
    public function __construct(
        private readonly string $key,
        private readonly bool $isSetUp,
    ) {
    }

    public function setupKey(): string
    {
        return $this->key;
    }

    public function isSetUp(): bool
    {
        return $this->isSetUp;
    }
}
