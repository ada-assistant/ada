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

namespace App\Tests\Tool;

use App\Ai\Debug\PromptBudgetReporter;
use App\Enum\ConversationSurface;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The contract every shipped tool owes, checked against the real toolbox rather than the source.
 *
 * ToolMetadata's constructor already makes it impossible to declare a tool without an approval or
 * a disclosure — what is left to check is that the declaration exists at all, and that the values
 * resolve against the things that consume them (Iconify, the translator, the skill catalog).
 *
 * No device tool ever appears here on purpose: App\Mcp\McpCatalog resolves them through
 * App\Ai\ConversationContext, which this kernel boot never sets.
 */
final class ToolMetadataArchitectureTest extends KernelTestCase
{
    /**
     * @return list<Tool>
     */
    private static function tools(): array
    {
        self::bootKernel();
        $reporter = self::getContainer()->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        $tools = $reporter->allTools();
        self::assertNotEmpty($tools);

        return $tools;
    }

    public function testEveryShippedToolDeclaresItsMetadata(): void
    {
        foreach (self::tools() as $tool) {
            self::assertInstanceOf(
                ToolMetadata::class,
                $tool->getMetadataValue(ToolMetadata::KEY),
                \sprintf('Tool "%s" declares no ToolMetadata, so it silently falls back to asking for approval.', $tool->getName()),
            );
        }
    }

    public function testEveryLabelAndIconIsWellFormed(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        foreach (self::tools() as $tool) {
            $metadata = ToolMetadata::fromTool($tool);

            // the template prints the Iconify name as-is, no "lucide:" prefix is added for it
            self::assertMatchesRegularExpression(
                '#^[a-z0-9-]+:[a-z0-9-]+$#',
                $metadata->icon,
                \sprintf('Tool "%s" has a malformed Iconify name.', $tool->getName()),
            );

            self::assertNotSame(
                $metadata->label,
                $translator->trans($metadata->label, [], null, 'en'),
                \sprintf('Tool "%s" has no English translation for "%s".', $tool->getName(), $metadata->label),
            );
        }
    }

    /**
     * Replaces the hard-coded list of "tools that must stay reachable" PromptBudgetTest used to
     * carry: a tool is either claimed by a skill or declares that it is deliberately never gated,
     * and the two are mutually exclusive. An oversight is now a failure instead of a schema
     * silently riding on every completion forever.
     */
    public function testEveryToolIsEitherClaimedByASkillOrDeliberatelyAlwaysOn(): void
    {
        $tools = self::tools();

        $catalog = self::getContainer()->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);

        $claimed = array_merge(...array_map(static fn (array $s): array => $s['tools'], $catalog->all()));

        foreach ($tools as $tool) {
            $isClaimed = \in_array($tool->getName(), $claimed, true);
            $isAlwaysOn = ToolMetadata::fromTool($tool)->disclosure->isAlwaysOn();

            self::assertNotSame(
                $isClaimed,
                $isAlwaysOn,
                $isClaimed
                    ? \sprintf('Tool "%s" is claimed by a skill, so it must not declare ToolDisclosure::ALWAYS.', $tool->getName())
                    : \sprintf('Tool "%s" is claimed by no skill: declare ToolDisclosure::ALWAYS, or add it to a skill\'s `tools:`.', $tool->getName()),
            );
        }
    }

    /**
     * DelegationRoundProcessor withholds these from a scheduled turn once its direct-read budget is
     * spent: a new tool that reads the web or a feed at length must be added here and flagged.
     */
    public function testTheBulkReadingToolsAreFlagged(): void
    {
        $flagged = array_values(array_map(
            static fn (Tool $tool): string => $tool->getName(),
            array_filter(self::tools(), static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->bulkRead),
        ));

        self::assertEqualsCanonicalizing(
            ['news_headlines', 'news_search', 'rss_list_entries', 'web_fetch', 'web_search'],
            $flagged,
        );
    }

    /**
     * A temporary conversation reads no long-term memory and leaves nothing that outlives it: a new
     * tool that saves, schedules or notifies must be added here and flagged `temporary: false`.
     */
    public function testATemporaryConversationLosesOnlyTheToolsThatOutliveIt(): void
    {
        $withheld = array_values(array_map(
            static fn (Tool $tool): string => $tool->getName(),
            array_filter(self::tools(), static fn (Tool $tool): bool => !ToolMetadata::fromTool($tool)->allowsTemporary()),
        ));

        self::assertEqualsCanonicalizing(
            ['memory_read', 'memory_save', 'notify_user', 'schedule_create', 'schedule_delete', 'schedule_edit', 'schedule_list'],
            $withheld,
        );
    }

    /**
     * What a terminal conversation gets of the personal assistant's toolbox is a product decision —
     * web fetch and search, the clock, the skill reader and the delegation of a read-only exploration — pinned here so widening it is a
     * visible change. A CLI conversation lists no bundled skill, so a tool it sees must not wait
     * for one to be read.
     */
    public function testTheCliSeesOnlyTheToolsMeantForIt(): void
    {
        $cliTools = array_filter(self::tools(), static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->isOn(ConversationSurface::CLI));

        self::assertEqualsCanonicalizing(
            ['delegate_task', 'skill_read', 'system_datetime', 'web_fetch', 'web_search'],
            array_values(array_map(static fn (Tool $tool): string => $tool->getName(), $cliTools)),
        );

        foreach ($cliTools as $tool) {
            self::assertTrue(ToolMetadata::fromTool($tool)->disclosure->isAlwaysOn(), \sprintf('Tool "%s" is on the CLI but withheld until a skill is read.', $tool->getName()));
        }
    }
}
