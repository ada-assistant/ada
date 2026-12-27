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
use App\Ai\Debug\PromptBudgetReport;
use App\Ai\Debug\PromptBudgetReporter;
use App\Entity\Conversation;
use App\Tool\Skill\SkillCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A ratchet on the fixed per-turn overhead — everything re-sent on every completion, and re-sent
 * again on every tool round-trip of the same turn.
 *
 * Lowering a ceiling is always welcome. Raising one is a deliberate act that needs a reason in the
 * commit message: a self-hosted model pays this cost as prefill latency before its first token,
 * and the progressive-disclosure rule (a tool description is a trigger hint, the playbook
 * lives in its SKILL.md) is only enforceable if something measures it.
 *
 * The ceilings sit just above what the slimming pass actually achieved (27 434 -> 9 422 -> 8 827
 * chars — the last drop from a leaner assistant.md and skill catalog, offset by adding the
 * memory_read tool and the conversations skill's catalog line), so every gain is locked in rather than left to erode. They are deliberately
 * not as low as they could be: a self-explanatory tool stays ungated so a quick request costs one
 * completion instead of two, and on a self-hosted backend a saved completion beats a few hundred
 * characters.
 *
 * The system prompt has two ceilings. The compact one, read by a model with the "small" profile,
 * keeps the slimmed size (CompactPromptTest). The standard one is read by hosted models, where the same slimness cost
 * answer quality: it spends its room on how to answer, format and search.
 */
final class PromptBudgetTest extends KernelTestCase
{
    // a tool description is a trigger hint; anything longer belongs in the skill
    private const int MAX_TOOL_DESCRIPTION_CHARS = 110;

    // a catalog line is a routing trigger, read before the model has decided to open the skill
    private const int MAX_SKILL_DESCRIPTION_CHARS = 100;

    public function testFixedOverheadStaysWithinBudget(): void
    {
        $report = $this->report();

        // tools[] measures the *first* completion: the ungated tools, plus nothing a skill
        // still withholds. The two news tools are ungated on purpose (about 1 000 chars).
        self::assertLessThan(5_900, $report->toolsChars(), 'tools[] payload');
        self::assertLessThan(2_050, $report->sectionChars('# Available Skills'), 'skill catalog');
        self::assertLessThan(6_000, $report->sectionChars('# System — ada agent'), 'assistant.md');
        self::assertLessThan(12_800, $report->totalChars(), 'fixed per-turn overhead');
    }

    public function testTheReportLeavesTheConversationContextAsItFoundIt(): void
    {
        self::bootKernel();
        $context = self::getContainer()->get(ConversationContext::class);
        self::assertInstanceOf(ConversationContext::class, $context);
        $reporter = self::getContainer()->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        $reporter->report();
        self::assertNull($context->get());

        $mine = new Conversation();
        $context->set($mine);
        $reporter->report();
        self::assertSame($mine, $context->get());
    }

    public function testEveryToolDescriptionIsATriggerHint(): void
    {
        foreach ($this->report()->tools as $tool) {
            self::assertLessThanOrEqual(
                self::MAX_TOOL_DESCRIPTION_CHARS,
                $tool['description'],
                \sprintf('Tool "%s" has a %d-char description; move the playbook to its SKILL.md.', $tool['name'], $tool['description']),
            );
        }
    }

    public function testEverySkillDescriptionIsARoutingTrigger(): void
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);

        foreach ($catalog->all() as $skill) {
            self::assertLessThanOrEqual(
                self::MAX_SKILL_DESCRIPTION_CHARS,
                mb_strlen($skill['description']),
                \sprintf('Skill "%s" has a %d-char description; the detail belongs in the body.', $skill['skill_id'], mb_strlen($skill['description'])),
            );
        }
    }

    /**
     * SkillCatalogInputProcessor prints only the skill_id ("- **weather**: ...") and relies on it
     * doubling as a human-readable name, to avoid spelling the same identifier out twice per line.
     * Nothing else enforces that equality — a skill whose front-matter `name` diverges from its
     * directory would silently lose its readable name from the catalog with no error anywhere.
     */
    public function testEverySkillNameMatchesItsId(): void
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);

        foreach ($catalog->all() as $skill) {
            self::assertSame(
                $skill['skill_id'],
                $skill['name'],
                \sprintf('Skill "%s" declares name "%s" — the catalog only prints the id, so they must match.', $skill['skill_id'], $skill['name']),
            );
        }
    }

    public function testEveryToolClaimedByASkillExists(): void
    {
        // a typo in a `tools:` front-matter entry withholds nothing and unlocks nothing — the
        // tool simply stays invisible forever, with no error anywhere.
        self::bootKernel();
        $container = self::getContainer();

        $catalog = $container->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);
        $reporter = $container->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        $existing = $reporter->allToolNames();

        foreach ($catalog->all() as $skill) {
            foreach ($skill['tools'] as $tool) {
                self::assertContains($tool, $existing, \sprintf('Skill "%s" claims unknown tool "%s".', $skill['skill_id'], $tool));
            }
        }
    }

    /**
     * The metadata is Ada's private channel — label, icon, approval, disclosure. The vendor
     * ToolNormalizer serializes only type/function.{name,description,parameters}, which is what
     * makes declaring all of it free. If an upgrade ever changed that, every tool schema would
     * silently grow and the internal policy would leak to the model; the budget assertions above
     * would drift without saying why.
     */
    public function testToolMetadataNeverReachesTheModel(): void
    {
        $payload = $this->report()->toolsPayload;

        self::assertStringNotContainsString('lucide:', $payload);
        self::assertStringNotContainsString('tool.activity.', $payload);
        self::assertStringNotContainsString('disclosure', $payload);
    }

    private function report(): PromptBudgetReport
    {
        self::bootKernel();
        $reporter = self::getContainer()->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);

        return $reporter->report();
    }
}
