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
use App\Ai\Round\SkillScopedToolRoundProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Filesystem\Filesystem;

final class SkillScopedToolRoundProcessorTest extends TestCase
{
    private Filesystem $filesystem;
    private string $skillsDir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->skillsDir = sys_get_temp_dir().'/ada-skill-scope-test-'.uniqid();

        $this->writeSkill('weather', ['weather_forecast']);
        $this->writeSkill('news', ['news_search', 'news_top_headlines']);
        // composite: claims tools of several areas, one of which does not exist
        $this->writeSkill('briefing', ['weather_forecast', 'news_top_headlines', 'nonexistent_tool']);
        // claims nothing: its tools, if any, are never gated
        $this->writeSkill('web-search', []);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->skillsDir);
    }

    public function testUnclaimedToolsAreAlwaysExposed(): void
    {
        $round = $this->round(['skill_read', 'web_fetch', 'web_search', 'weather_forecast']);

        $this->processor()->process($round);

        self::assertSame(['skill_read', 'web_fetch', 'web_search'], $this->toolNames($round));
    }

    public function testReadingASkillUnlocksItsToolsOnly(): void
    {
        $round = $this->round(
            ['skill_read', 'weather_forecast', 'news_search', 'news_top_headlines'],
            read: ['weather'],
        );

        $this->processor()->process($round);

        self::assertSame(['skill_read', 'weather_forecast'], $this->toolNames($round));
    }

    public function testACompositeSkillUnlocksEveryToolItClaimsThatExists(): void
    {
        // 'nonexistent_tool' is not registered here: it must not
        // disturb the tools the same skill legitimately unlocks
        $round = $this->round(['weather_forecast', 'news_top_headlines', 'news_search'], read: ['briefing']);

        $this->processor()->process($round);

        // one skill, so one rank: within it the order is alphabetical, not the toolbox's
        self::assertSame(['news_top_headlines', 'weather_forecast'], $this->toolNames($round));
    }

    public function testTwoSkillsCanUnlockTheSameTool(): void
    {
        $round = $this->round(['weather_forecast'], read: ['briefing']);
        $this->processor()->process($round);
        self::assertSame(['weather_forecast'], $this->toolNames($round));

        $round = $this->round(['weather_forecast'], read: ['weather']);
        $this->processor()->process($round);
        self::assertSame(['weather_forecast'], $this->toolNames($round));
    }

    public function testTheFilterIsStableAcrossToolRoundTrips(): void
    {
        $processor = $this->processor();
        $round = $this->round(['skill_read', 'weather_forecast', 'news_search'], read: ['weather']);

        // Execution\Runner calls PlatformInterface::invoke() — and so RoundAwarePlatform's chain
        // — once per tool round-trip, with the full toolset each time (see RoundAwarePlatform)
        for ($i = 0; $i < 3; ++$i) {
            $processor->process($round);
        }

        self::assertSame(['skill_read', 'weather_forecast'], $this->toolNames($round));
    }

    /**
     * A skill read on an earlier turn keeps its tools on the wire. Tool-call messages are not
     * replayed by ConversationHistoryBuilder, so without the conversation's own record the toolset
     * would drop back to its always-on core every turn — rewriting the tool block, and with it
     * every token after it in the prompt.
     */
    public function testASkillReadOnAnEarlierTurnStaysUnlocked(): void
    {
        // nothing read in *this* bag: the unlock can only come from the conversation
        $round = $this->round(['weather_forecast', 'news_search']);

        $this->processor(unlockedSkills: ['weather'])->process($round);

        self::assertSame(['weather_forecast'], $this->toolNames($round));
    }

    public function testASkillThatNoLongerExistsUnlocksNothingAndBreaksNothing(): void
    {
        $round = $this->round(['web_fetch', 'weather_forecast', 'news_search']);

        // a conversation started before a skill was removed still names it
        $this->processor(unlockedSkills: ['wikipedia', 'weather'])->process($round);

        self::assertSame(['web_fetch', 'weather_forecast'], $this->toolNames($round));
    }

    /**
     * Each skill's tools land after the previous skill's, so unlocking a second one appends
     * instead of reshuffling — the whole point of tracking the unlock order.
     */
    public function testEachUnlockAppendsAfterThePreviousOne(): void
    {
        $tools = ['skill_read', 'weather_forecast', 'news_search', 'news_top_headlines'];

        $first = $this->round($tools, read: ['news']);
        $this->processor()->process($first);
        self::assertSame(['skill_read', 'news_search', 'news_top_headlines'], $this->toolNames($first));

        $second = $this->round($tools, read: ['news', 'weather']);
        $this->processor()->process($second);
        self::assertSame(['skill_read', 'news_search', 'news_top_headlines', 'weather_forecast'], $this->toolNames($second));
    }

    public function testThisTurnsReadsAndTheConversationsAreUnioned(): void
    {
        $round = $this->round(['weather_forecast', 'news_search', 'news_top_headlines'], read: ['news']);

        $this->processor(unlockedSkills: ['weather'])->process($round);

        self::assertSame(['weather_forecast', 'news_search', 'news_top_headlines'], $this->toolNames($round));
    }

    /**
     * The declaration wins over the catalog, which defuses the trap the old rule left open: a
     * composite skill listing a last-resort tool by mistake used to gate it silently.
     */
    public function testAToolDeclaringAlwaysSurvivesEvenWhenASkillClaimsIt(): void
    {
        $round = $this->round(['weather_forecast', 'news_search'], alwaysOn: ['weather_forecast']);

        $this->processor()->process($round);

        self::assertSame(['weather_forecast'], $this->toolNames($round));
    }

    public function testAnUnreadSkillLeavesTheToolsetUntouchedWhenNothingIsClaimed(): void
    {
        $processor = new SkillScopedToolRoundProcessor(new SkillCatalog($this->skillsDir.'-empty'), new ConversationContext(), new SetupAwareToolRegistry([]));
        $round = $this->round(['weather_forecast']);

        $processor->process($round);

        self::assertSame(['weather_forecast'], $this->toolNames($round));
    }

    /**
     * A static toolset is the same block before and after a skill is read, so a backend that caches
     * on the prefix never sees the `<tools>` block change inside a conversation.
     */
    public function testAStaticToolsetIsIdenticalBeforeAndAfterASkillIsRead(): void
    {
        $tools = ['news_search', 'skill_read', 'weather_forecast', 'news_top_headlines'];

        $before = $this->round($tools, alwaysOn: ['skill_read']);
        $this->staticProcessor()->process($before);

        $after = $this->round($tools, read: ['weather'], alwaysOn: ['skill_read']);
        $this->staticProcessor(unlockedSkills: ['news'])->process($after);

        self::assertSame($this->toolNames($before), $this->toolNames($after));
        self::assertCount(4, $this->toolNames($before));
    }

    public function testAStaticToolsetFollowsTheCatalogOrderNotTheUnlockOrder(): void
    {
        $round = $this->round(['weather_forecast', 'news_search', 'skill_read'], read: ['weather', 'news'], alwaysOn: ['skill_read']);

        $this->staticProcessor()->process($round);

        // always-on first, then the catalog's (alphabetical) order; a tool two skills claim takes the
        // earlier one's rank, and `briefing` claims weather_forecast ahead of `news`
        self::assertSame(['skill_read', 'weather_forecast', 'news_search'], $this->toolNames($round));
    }

    /**
     * A skill that needs a setup sorts alphabetically ahead of others: its tools must still come
     * after theirs, so setting it up appends to the block and two users share all that precedes it.
     */
    public function testAStaticToolsetPutsTheToolsOfASetupGatedSkillLast(): void
    {
        $this->filesystem->dumpFile($this->skillsDir.'/calendar/SKILL.md', "---\nname: calendar\ndescription: \"Does calendar.\"\nrequires-setup: true\ntools:\n  - calendar_list\n---\n\nBody.\n");

        $without = $this->round(['news_search', 'skill_read', 'weather_forecast'], alwaysOn: ['skill_read']);
        $this->staticProcessor()->process($without);

        $with = $this->round(['calendar_list', 'news_search', 'skill_read', 'weather_forecast'], alwaysOn: ['skill_read']);
        $this->staticProcessor()->process($with);

        self::assertSame([...$this->toolNames($without), 'calendar_list'], $this->toolNames($with));
    }

    public function testATierWithoutStaticToolsKeepsTheProgressiveDisclosure(): void
    {
        $round = $this->round(['skill_read', 'weather_forecast', 'news_search'], alwaysOn: ['skill_read']);

        $this->staticProcessor(static: false)->process($round);

        self::assertSame(['skill_read'], $this->toolNames($round));
    }

    /**
     * @param list<string> $unlockedSkills
     */
    private function staticProcessor(array $unlockedSkills = [], bool $static = true): SkillScopedToolRoundProcessor
    {
        $context = new ConversationContext();
        $conversation = (new Conversation())->setModel('t');
        foreach ($unlockedSkills as $skillId) {
            $conversation->unlockSkill($skillId);
        }
        $context->set($conversation);

        $row = [
            'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
            'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
            'inline_memory' => true, 'vision' => false, 'context_budget_tokens' => null, 'static_tools' => $static,
        ];

        return new SkillScopedToolRoundProcessor(
            new SkillCatalog($this->skillsDir),
            $context,
            new SetupAwareToolRegistry([]),
            new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $row])),
        );
    }

    /**
     * @param list<string> $unlockedSkills skills read on an earlier turn of the conversation
     */
    private function processor(array $unlockedSkills = []): SkillScopedToolRoundProcessor
    {
        $context = new ConversationContext();

        if ([] !== $unlockedSkills) {
            $conversation = new Conversation();
            foreach ($unlockedSkills as $skillId) {
                $conversation->unlockSkill($skillId);
            }
            $context->set($conversation);
        }

        return new SkillScopedToolRoundProcessor(new SkillCatalog($this->skillsDir), $context, new SetupAwareToolRegistry([]));
    }

    /**
     * @param list<string> $tools
     * @param list<string> $read     skill ids already read this turn
     * @param list<string> $alwaysOn tools declaring ToolDisclosure::ALWAYS; the rest declare SKILL
     */
    private function round(array $tools, array $read = [], array $alwaysOn = []): Round
    {
        $messages = [Message::forSystem('Base prompt.')];
        foreach ($read as $i => $skillId) {
            $messages[] = Message::ofToolCall(
                new ToolCall('call_'.$i, 'skill_read', ['skill_id' => $skillId]),
                'Skill body.',
            );
        }

        return new Round('gpt', new MessageBag(...$messages), [
            'tools' => array_map(
                static function (string $name) use ($alwaysOn): Tool {
                    $disclosure = \in_array($name, $alwaysOn, true) ? ToolDisclosure::ALWAYS : ToolDisclosure::SKILL;
                    $metadata = new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, $disclosure, ToolMetadata::WEB_ONLY);

                    return new Tool(new ExecutionReference('Acme\\Tool'), $name, 'Does '.$name, null, [ToolMetadata::KEY => $metadata]);
                },
                $tools,
            ),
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

    /**
     * @param list<string> $tools
     */
    private function writeSkill(string $id, array $tools): void
    {
        $front = "---\nname: {$id}\ndescription: \"Does {$id}.\"\n";
        if ([] !== $tools) {
            $front .= "tools:\n".implode('', array_map(static fn (string $t): string => "  - {$t}\n", $tools));
        }

        $this->filesystem->dumpFile($this->skillsDir."/{$id}/SKILL.md", $front."---\n\nBody.\n");
    }
}
