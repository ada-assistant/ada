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
use App\Ai\InputProcessor\SkillCatalogInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Mcp\McpCatalog;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolMetadataRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Filesystem\Filesystem;

final class SkillCatalogInputProcessorTest extends TestCase
{
    private string $skillsDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->skillsDir = sys_get_temp_dir().'/ada-skill-catalog-test-'.uniqid();

        $this->writeSkill('always', 'Always available skill.');
        $this->writeSkill('github', 'GitHub-only skill.', requiresSetup: true);
        $this->writeSkill('news', 'News-only skill.', requiresSetup: true);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->skillsDir);
    }

    public function testSkillWithoutRequiresSetupIsAlwaysListedAndGatedOnesAreHidden(): void
    {
        $processor = $this->makeProcessor([]);
        $input = new Input('gpt', new MessageBag(), []);

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringContainsString('always', $system);
        self::assertStringNotContainsString('**github**', $system);
        self::assertStringNotContainsString('**news**', $system);
    }

    public function testATerminalConversationOnlyListsWhatAConnectorBrings(): void
    {
        $this->writeSkill('weather', 'Forecasts');
        $mcp = $this->createStub(McpCatalog::class);
        $mcp->method('skills')->willReturn(['mcp-cookbook' => [
            'skill_id' => 'mcp-cookbook', 'name' => 'mcp-cookbook', 'description' => 'Recipes', 'requires_setup' => false, 'runtime' => true, 'tools' => ['mcp_cookbook_search'],
        ]]);
        $context = new ConversationContext();
        $context->set((new Conversation())->setSurface(ConversationSurface::CLI));
        $processor = new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir, mcp: $mcp), new SetupAwareToolRegistry([]), $context);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();
        self::assertStringContainsString('**mcp-cookbook**', $system);
        self::assertStringNotContainsString('**weather**', $system);
    }

    public function testATemporaryConversationDoesNotListASkillWhoseToolsItIsDenied(): void
    {
        $this->writeSkill('schedule', 'Reminders', tools: ['schedule_list']);
        $this->writeSkill('briefing', 'Briefings', tools: ['schedule_list', 'news_headlines']);
        $metadata = static fn (bool $temporary): array => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, temporary: $temporary)->toArray();
        $registry = new ToolMetadataRegistry(['schedule_list' => $metadata(false), 'news_headlines' => $metadata(true)]);
        $system = function (Conversation $conversation) use ($registry): string {
            $context = new ConversationContext();
            $context->set($conversation);
            $input = new Input('gpt', new MessageBag(), []);
            new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry([]), $context, $registry)->processInput($input);

            return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
        };

        $temporary = $system((new Conversation())->setTemporary(true));
        self::assertStringNotContainsString('**schedule**', $temporary);
        self::assertStringContainsString('**briefing**', $temporary);
        self::assertStringContainsString('**always**', $temporary);
        self::assertStringContainsString('**schedule**', $system(new Conversation()));
    }

    public function testASurfaceDoesNotListASkillNoneOfWhoseToolsItHas(): void
    {
        $this->writeSkill('schedule', 'Reminders', tools: ['schedule_list']);
        $this->writeSkill('files', 'Documents', tools: ['pdf_create']);
        $metadata = static fn (array $surfaces): array => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::SKILL, $surfaces)->toArray();
        $registry = new ToolMetadataRegistry(['schedule_list' => $metadata(ToolMetadata::PERSONAL), 'pdf_create' => $metadata(ToolMetadata::WEB_ONLY)]);
        $system = function (ConversationSurface $surface) use ($registry): string {
            $context = new ConversationContext();
            $context->set((new Conversation())->setSurface($surface));
            $input = new Input('gpt', new MessageBag(), []);
            new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry([]), $context, $registry)->processInput($input);

            return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
        };

        $direct = $system(ConversationSurface::DIRECT);
        self::assertStringContainsString('**schedule**', $direct);
        self::assertStringNotContainsString('**files**', $direct);

        $shared = $system(ConversationSurface::SHARED);
        self::assertStringNotContainsString('**schedule**', $shared);
        self::assertStringNotContainsString('**files**', $shared);
        self::assertStringContainsString('**always**', $shared);
    }

    public function testAStaticToolsetIsNotToldThatToolsAppearOnceASkillIsRead(): void
    {
        $system = function (bool $static): string {
            $context = new ConversationContext();
            $context->set((new Conversation())->setModel('t'));
            $row = [
                'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
                'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
                'inline_memory' => true, 'vision' => false, 'static_tools' => $static,
            ];
            $resolver = new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $row]));
            $input = new Input('gpt', new MessageBag(), []);
            new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry([]), $context, null, $resolver)->processInput($input);

            return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
        };

        self::assertStringContainsString('only once you have read it', $system(false));
        self::assertStringNotContainsString('only once you have read it', $system(true));
        self::assertStringContainsString('Every tool is already in your', $system(true));
    }

    public function testASkillWhoseEveryToolTheModelExcludesIsNotListed(): void
    {
        $this->writeSkill('files', 'Create files', tools: ['csv_create', 'pdf_create']);
        $this->writeSkill('briefing', 'Briefings', tools: ['schedule_list', 'news_headlines']);
        $system = function (array $excluded): string {
            $context = new ConversationContext();
            $context->set((new Conversation())->setModel('t'));
            $row = [
                'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
                'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
                'inline_memory' => true, 'vision' => false, 'exclude_tools' => $excluded,
            ];
            $resolver = new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $row]));
            $input = new Input('gpt', new MessageBag(), []);
            new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry([]), $context, null, $resolver)->processInput($input);

            return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
        };

        $all = $system(['csv_create', 'pdf_create', 'schedule_list']);
        self::assertStringNotContainsString('**files**', $all);
        self::assertStringContainsString('**briefing**', $all, 'one tool left, the playbook still has something to run');
        self::assertStringContainsString('**always**', $all, 'a skill that claims no tool is not concerned');
        self::assertStringContainsString('**files**', $system([]));
    }

    public function testGatedSkillIsListedWhenItsToolIsSetUp(): void
    {
        $processor = $this->makeProcessor([new FakeSkillTool('github', isSetUp: true)]);
        $input = new Input('gpt', new MessageBag(), []);

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringContainsString('always', $system);
        self::assertStringContainsString('**github**', $system);
        self::assertStringNotContainsString('**news**', $system);
    }

    public function testGatedSkillStaysHiddenWhenItsToolExistsButIsNotSetUp(): void
    {
        $processor = $this->makeProcessor([new FakeSkillTool('github', isSetUp: false)]);
        $input = new Input('gpt', new MessageBag(), []);

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringNotContainsString('**github**', $system);
    }

    public function testNoSectionInjectedWhenEverySkillIsFilteredOut(): void
    {
        // A catalog made only of gated skills, none of which have a set-up tool.
        $this->filesystem->remove($this->skillsDir.'/always');

        $processor = $this->makeProcessor([]);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        self::assertSame('Base prompt.', $input->getMessageBag()->getSystemMessage()?->getContent());
    }

    public function testSectionIsAppendedToExistingSystemMessage(): void
    {
        $processor = $this->makeProcessor([]);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertStringStartsWith('Base prompt.', $system);
        self::assertStringContainsString('# Available Skills', $system);
    }

    public function testSectionIsNotDuplicatedWhenTheProcessorRunsTwice(): void
    {
        // a defense-in-depth check on the idempotency marker (AbstractSystemSectionInputProcessor)
        // — ai-agent 0.13's Agent::call() only runs the chain once per turn, but the marker stays
        // load-bearing regardless (it also carries the vendor MemoryInputProcessor's own one)
        $processor = $this->makeProcessor([]);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        $processor->processInput($input);
        $processor->processInput($input);

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, '# Available Skills'));
    }

    /**
     * @param list<string> $tools
     */
    private function writeSkill(string $id, string $description, bool $requiresSetup = false, array $tools = []): void
    {
        $frontMatter = "---\nname: {$id}\ndescription: {$description}\n";
        if ($requiresSetup) {
            $frontMatter .= "requires-setup: true\n";
        }
        if ([] !== $tools) {
            $frontMatter .= "tools:\n".implode('', array_map(static fn (string $tool): string => "  - {$tool}\n", $tools));
        }
        $frontMatter .= "---\n\nBody.\n";

        $this->filesystem->dumpFile($this->skillsDir.'/'.$id.'/SKILL.md', $frontMatter);
    }

    /**
     * @param list<SetupAwareToolInterface> $tools
     */
    private function makeProcessor(array $tools): SkillCatalogInputProcessor
    {
        return new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry($tools), new ConversationContext());
    }
}

final class FakeSkillTool implements SetupAwareToolInterface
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
