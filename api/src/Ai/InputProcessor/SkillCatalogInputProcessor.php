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

namespace App\Ai\InputProcessor;

use App\Ai\ConversationContext;
use App\Ai\Tier\ActiveTierResolver;
use App\Enum\ConversationSurface;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;

// priority -50: runs after the system-prompt (-30) and memory (-40) processors, appending to the assembled system message
#[AsInputProcessor(priority: -50)]
final readonly class SkillCatalogInputProcessor extends AbstractSystemSectionInputProcessor
{
    public function __construct(
        private SkillCatalog $catalog,
        private SetupAwareToolRegistry $registry,
        private ConversationContext $conversationContext,
        private ?ToolMetadataRegistry $tools = null,
        private ?ActiveTierResolver $activeTier = null,
    ) {
    }

    protected function sectionId(): string
    {
        return 'skills';
    }

    protected function section(Input $input): ?string
    {
        // a terminal conversation has no personal-assistant skills, only what a connector brings
        $cli = $this->conversationContext->get()?->isCli() ?? false;
        $surface = $this->conversationContext->get()?->getSurface() ?? ConversationSurface::WEB;
        $temporary = $this->conversationContext->get()?->isTemporary() ?? false;

        $skills = array_values(array_filter(
            $this->catalog->all(),
            fn (array $s): bool => (!$cli || $s['runtime'])
                && !$this->isOffSurface($s['tools'], $surface)
                && (!$temporary || !$this->isWithheldFromTemporary($s['tools']))
                && !$this->isExcluded($s['tools'])
                && (!$s['requires_setup'] || $this->registry->isSkillSetUp($s['skill_id'])),
        ));

        if ([] === $skills) {
            return null;
        }

        // never-gated skills first, in catalog order; setup-gated ones after, also in catalog
        // order; runtime-discovered ones (an MCP server, a CLI device that just came online —
        // McpCatalog::skills()) last of all — never interleaved. A runtime skill is never gated
        // by setup, so without its own rank it would land *before* the gated bundled skills and
        // splice into the prefix instead of appending to it. usort is not stable on equal keys,
        // so the original index breaks the tie: without it, a user's setup would reorder the
        // never-gated skills among themselves too, and everything past the first gated line
        // would diverge from every other user's cached prompt prefix for no reason
        $index = array_flip(array_column($skills, 'skill_id'));
        $ranked = $skills;
        usort($ranked, static fn (array $a, array $b): int => [$a['runtime'], $a['requires_setup'], $index[$a['skill_id']]]
            <=> [$b['runtime'], $b['requires_setup'], $index[$b['skill_id']]]);

        // the skill_id doubles as its own name for every shipped skill (see the "adding a new
        // skill" recipe) — spelling it out twice per line would be pure repetition
        $lines = array_map(
            static fn (array $s): string => \sprintf('- **%s**: %s', $s['skill_id'], $s['description']),
            $ranked,
        );

        $skillList = implode("\n", $lines);

        // a static toolset has nothing to unlock: the same sentence would send the model looking for
        // a tool that is already there
        $toolsNote = true === $this->activeTier?->resolve()?->staticTools
            ? "Every tool is already in your\ntool list: read the skill for how to use its tools well, then call them."
            : "A skill's own\ntools appear in your tool list only once you have read it — so if the tool you need is\nalready there, call it directly.";

        return <<<TXT
            # Available Skills

            When a request matches one of these, call `skill_read` with its **bold** id and follow
            what it returns, rather than falling back to `web_search` or `web_fetch`. {$toolsNote}

            {$skillList}
            TXT;
    }

    /**
     * A skill whose every tool the model's configuration excludes would be a playbook with nothing to run.
     *
     * @param list<string> $toolNames
     */
    private function isExcluded(array $toolNames): bool
    {
        $excluded = $this->activeTier?->resolve()->excludedTools ?? [];

        return [] !== $toolNames && [] !== $excluded && [] === array_diff($toolNames, $excluded);
    }

    /**
     * A skill none of whose tools exists on this surface would be a playbook with nothing to run,
     * and in a shared thread the advertisement of something personal.
     *
     * @param list<string> $toolNames
     */
    private function isOffSurface(array $toolNames, ConversationSurface $surface): bool
    {
        if ([] === $toolNames || !$this->tools instanceof ToolMetadataRegistry) {
            return false;
        }

        return array_all($toolNames, fn (string $name): bool => !$this->tools->forTool($name)->isOn($surface));
    }

    /**
     * A skill whose every tool a temporary conversation is denied would be a playbook with nothing to run.
     *
     * @param list<string> $toolNames
     */
    private function isWithheldFromTemporary(array $toolNames): bool
    {
        if ([] === $toolNames || !$this->tools instanceof ToolMetadataRegistry) {
            return false;
        }

        return array_all($toolNames, fn (string $name): bool => !$this->tools->forTool($name)->allowsTemporary());
    }
}
