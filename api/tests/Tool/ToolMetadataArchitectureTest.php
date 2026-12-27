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
use App\Enum\PolicyDecision;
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
            ['conversation_read', 'news_headlines', 'news_search', 'rss_list_entries', 'web_fetch', 'web_search'],
            $flagged,
        );
    }

    /**
     * A temporary conversation reads no long-term memory and leaves nothing that outlives it: a new
     * tool that saves, schedules or notifies must be added here and flagged `temporary: false`. So must one
     * that reads what the owner keeps outside the conversation.
     */
    public function testATemporaryConversationLosesOnlyTheToolsThatOutliveIt(): void
    {
        $withheld = array_values(array_map(
            static fn (Tool $tool): string => $tool->getName(),
            array_filter(self::tools(), static fn (Tool $tool): bool => !ToolMetadata::fromTool($tool)->allowsTemporary()),
        ));

        self::assertEqualsCanonicalizing(
            ['artifact_search', 'conversation_read', 'conversation_search', 'memory_read', 'memory_save', 'notify_user', 'schedule_create', 'schedule_delete', 'schedule_edit', 'schedule_list', 'task_note_save', 'task_stay_silent'],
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

    /**
     * A shared thread is read and written by people who are not the owner: the list is the
     * confidentiality boundary. Needing no approval is not enough to be on it (memory_read,
     * calendar_list_events and delegate_task need none and act with what belongs to the owner),
     * so a new tool joins it by declaration, and here.
     */
    public function testASharedThreadSeesOnlyWhatReadsNothingOfTheOwner(): void
    {
        $shared = array_filter(self::tools(), static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->isOn(ConversationSurface::SHARED));

        self::assertEqualsCanonicalizing(
            ['news_headlines', 'news_search', 'skill_read', 'system_datetime', 'weather_forecast', 'web_fetch', 'web_search'],
            array_values(array_map(static fn (Tool $tool): string => $tool->getName(), $shared)),
        );

        foreach ($shared as $tool) {
            $metadata = ToolMetadata::fromTool($tool);
            // nobody in the thread could be asked: the owner may not even be reading
            self::assertSame(PolicyDecision::ALLOW, $metadata->approval, \sprintf('Tool "%s" is in shared threads but needs an approval.', $tool->getName()));
            self::assertTrue($metadata->disclosure->isAlwaysOn(), \sprintf('Tool "%s" is in shared threads but withheld until a skill is read.', $tool->getName()));
        }
    }

    /**
     * A direct message is the owner's own assistant, minus what only the web app can show (an
     * artifact, a generated file or media has nowhere to go) and minus delegation, which no chat is offered.
     */
    public function testADirectMessageLosesOnlyWhatTheWebAppAloneCanShow(): void
    {
        $names = static fn (ConversationSurface $surface): array => array_values(array_map(
            static fn (Tool $tool): string => $tool->getName(),
            array_filter(self::tools(), static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->isOn($surface)),
        ));

        self::assertEqualsCanonicalizing(
            ['artifact_create', 'artifact_list', 'artifact_read', 'artifact_rewrite', 'artifact_search', 'artifact_update', 'audio_generate', 'csv_create', 'docx_create', 'file_create', 'image_generate', 'pdf_create', 'task_note_save', 'task_stay_silent', 'video_generate', 'xlsx_create'],
            array_values(array_diff($names(ConversationSurface::WEB), $names(ConversationSurface::DIRECT))),
        );
        self::assertSame([], array_values(array_diff($names(ConversationSurface::DIRECT), $names(ConversationSurface::WEB))));
    }

    public function testAnUndeclaredToolStaysOnTheWeb(): void
    {
        self::assertSame([ConversationSurface::WEB], ToolMetadata::fallback()->surfaces);
    }
}
