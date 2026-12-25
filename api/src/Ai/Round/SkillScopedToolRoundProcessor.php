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

namespace App\Ai\Round;

use App\Ai\ConversationContext;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Tier\ActiveTierResolver;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Progressive disclosure applied to the tool schemas, not just to the playbooks: a tool a skill
 * claims is withheld until that skill has been read — this turn, or on an earlier turn of the
 * same conversation (SkillUnlockListener persists it, so the toolset only ever grows).
 *
 * The tool definitions dominate the fixed per-turn cost — bigger than the system prompt and the
 * skill catalog put together — and every one of them is re-sent on every completion, including
 * each tool round-trip. Withholding the domain tools cuts that block by about half.
 *
 * It costs no extra round-trip: the catalog already tells the model it MUST call `skill_read`
 * before falling back to generic tools, so a request a skill covers already spends a completion
 * on reading it. This only changes *when* the schema shows up — at the same moment as the
 * playbook that explains how to call it.
 *
 * A tool declaring ToolDisclosure::ALWAYS is never withheld, whatever any skill says about it.
 * That covers the last-resort tools (skill_read itself, system_datetime, memory_save,
 * notify_user, web_fetch, web_search), which must never be the ones out of reach, and the ones
 * wrapping a single self-explanatory call, where paying a skill_read round-trip to save a few
 * hundred characters is the wrong way round. Declaring it also makes the intent checkable: an
 * architecture test asserts every shipped tool is either claimed by a skill or says ALWAYS, so a
 * tool nobody claims can no longer sit on the wire forever by oversight — and a composite skill
 * claiming one of them by mistake no longer gates it.
 *
 * It also owns the **order** of the block, because withholding a schema and reordering the block
 * are the same decision seen twice. A self-hosted backend re-uses its KV cache on an exact token
 * prefix, so an unlock must only ever *append*: always-on tools first (alphabetically — an order
 * that comes from the tools themselves rather than from the tagged iterator), then each skill's
 * tools in the order the skills were unlocked. Left in container order an unlocked tool landed
 * near the front and rewrote everything after it — measured at 2 shared tools out of 14.
 *
 * The always-on block has a second axis on top of the alphabetical one: a tool no user's setup can
 * ever remove (SetupAwareToolRegistry::isClassSetupAware() false) sorts before one that is
 * currently allowed only because its setup happens to be done (e.g. calendar_list_events once a
 * calendar is added). Without it the two interleave alphabetically, and the byte at which two
 * users' prompts first diverge is wherever the first configured user's tool alphabetically sorts —
 * calendar_list_events lands second in the whole always-on block. With it, the divergence is always
 * pushed to the very end of the always-on block, whatever setup differs.
 *
 * A model declaring `tool_disclosure: static` opts out of the unlocking: every tool is sent from the
 * first round on, ordered by the skill catalog instead of the unlock order. Needed by a backend whose
 * cache cannot resume from a shared prefix once the block changes (a hybrid/recurrent model, where
 * the `<tools>` block sits ahead of the system prompt): one appended schema there re-processes the
 * whole prompt, history included.
 *
 * Priority -62: after ToolGatingRoundProcessor (-60), so a tool already withheld for lack of
 * setup is never re-examined here, and before ContextBudgetRoundProcessor (-70), so the budget
 * sees the toolset actually sent. Re-applied on every round on purpose:
 * RoundAwarePlatform calls PlatformInterface::invoke() once per Execution\Runner round, and
 * $options['tools'] always holds resolved Tool instances there (see RoundAwarePlatform's docblock)
 * — unlike under the input-processor chain, there is no "bare string list" stage left to guard
 * against.
 */
#[AsRoundProcessor(priority: -62)]
final readonly class SkillScopedToolRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private SkillCatalog $catalog,
        private ConversationContext $conversationContext,
        private SetupAwareToolRegistry $registry,
        private ?ActiveTierResolver $activeTier = null,
    ) {
    }

    public function process(Round $round): void
    {
        $options = $round->getOptions();

        if (!isset($options['tools']) || !\is_array($options['tools']) || [] === $options['tools']) {
            return;
        }

        $tools = array_values($options['tools']);

        $claimed = $this->claimedTools();

        if (true === $this->activeTier?->resolve()?->staticTools) {
            $rank = $this->catalogRanks($claimed);
            $kept = $tools;
        } else {
            $rank = $this->unlockRanks($round->getMessageBag(), $claimed);
            $kept = array_values(array_filter(
                $tools,
                static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->disclosure->isAlwaysOn()
                    || !isset($claimed[$tool->getName()])
                    || isset($rank[$tool->getName()]),
            ));
        }

        // rank 0 is the always-on block, shared by every turn of every conversation. Within it,
        // tools no user's setup can ever remove come first, ahead of setup-gated ones that
        // currently pass — so the shared prefix a self-hosted backend caches on doesn't stop at
        // the first tool a particular user happens to have configured
        usort($kept, function (Tool $a, Tool $b) use ($rank): int {
            $rankA = $rank[$a->getName()] ?? 0;
            $rankB = $rank[$b->getName()] ?? 0;

            return [$rankA, $this->registry->isClassSetupAware($a->getReference()->getClass()), $a->getName()]
                <=> [$rankB, $this->registry->isClassSetupAware($b->getReference()->getClass()), $b->getName()];
        });

        $options['tools'] = $kept;

        $round->setOptions($options);
    }

    /**
     * @return array<string, list<string>> tool name => the skill ids that unlock it
     */
    private function claimedTools(): array
    {
        $claimed = [];
        foreach ($this->catalog->all() as $skill) {
            foreach ($skill['tools'] as $tool) {
                $claimed[$tool][] = $skill['skill_id'];
            }
        }

        return $claimed;
    }

    /**
     * The block of a static toolset: each claimed tool takes the 1-based position of the first
     * skill claiming it in SkillCatalog::ordered(), so the order never depends on what was read, and
     * a skill somebody set up, or a connector, adds its tools at the end instead of in the middle.
     *
     * @param array<string, list<string>> $claimed
     *
     * @return array<string, int>
     */
    private function catalogRanks(array $claimed): array
    {
        $position = [];
        foreach ($this->catalog->ordered() as $i => $skill) {
            $position[$skill['skill_id']] ??= $i + 1;
        }

        $ranks = [];
        foreach ($claimed as $tool => $skillIds) {
            $ranks[$tool] = min(array_map(static fn (string $id): int => $position[$id], $skillIds));
        }

        return $ranks;
    }

    /**
     * Tools an unlocked skill makes available, keyed by name, each carrying the 1-based position of
     * the skill that first unlocked it. A tool two skills claim takes the earlier rank, so its
     * place in the block is decided once and never moves.
     *
     * @param array<string, list<string>> $claimed
     *
     * @return array<string, int>
     */
    private function unlockRanks(MessageBag $bag, array $claimed): array
    {
        $read = $this->unlockSequence($bag);
        if ([] === $read) {
            return [];
        }

        $position = array_flip($read);

        $ranks = [];
        foreach ($claimed as $tool => $skillIds) {
            foreach ($skillIds as $skillId) {
                if (!isset($position[$skillId])) {
                    continue;
                }

                $rank = $position[$skillId] + 1;
                $ranks[$tool] = min($ranks[$tool] ?? $rank, $rank);
            }
        }

        return $ranks;
    }

    /**
     * Skill ids in the order they were first read, which is the order their tools appear in.
     *
     * @return list<string>
     */
    private function unlockSequence(MessageBag $bag): array
    {
        // what the conversation already unlocked on an earlier turn (SkillUnlockListener), in
        // insertion order. Kept so the toolset only ever grows: dropping back to the always-on core
        // between turns rewrites the tool block, and with it every token after it in the prompt.
        $read = $this->conversationContext->get()?->getUnlockedSkills() ?? [];

        // this round's own reads, derived from the bag rather than stored: idempotent across
        // rounds, and available before the end-of-turn flush
        foreach ($bag->getMessages() as $message) {
            if (!$message instanceof ToolCallMessage) {
                continue;
            }

            $call = $message->getToolCall();
            if ('skill_read' !== $call->getName()) {
                continue;
            }

            $skillId = $call->getArguments()['skill_id'] ?? null;
            if (\is_string($skillId)) {
                $read[] = $skillId;
            }
        }

        return array_values(array_unique($read));
    }
}
