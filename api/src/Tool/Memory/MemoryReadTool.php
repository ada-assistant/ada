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

namespace App\Tool\Memory;

use App\Ai\ConversationContext;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Enum\ToolDisclosure;
use App\Privacy\PrivacyPolicy;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * The read half of memory_save. The `# Memory` system section only inlines theme summaries (as many
 * as fit its budget) plus the names of the rest; this is how the model reaches the facts behind a
 * summary, and anything past that. Unlike the inline section, which UserMemoryProvider freezes at the
 * conversation's creation for prompt-prefix stability, this reads the *live* store — a memory_save
 * made earlier this turn is visible to a memory_read later in the same turn.
 *
 * Every read here is filtered to what the current tier may access (App\Privacy\PrivacyPolicy):
 * a named theme this tier cannot see reports "found: false" exactly as if it did not exist, and
 * "known_themes" — in both the named-lookup miss and the whole-store degradation path — never
 * names a theme none of whose facts this tier may read. Naming it would leak the one thing
 * classifying its facts was meant to hide.
 */
#[AsTool('memory_read', description: 'Read memory themes (comma-separated) as notes, or everything. facts=true adds the detail.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.memory_read', 'lucide:brain', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, temporary: false)])]
final readonly class MemoryReadTool
{
    // a global net, like ExplainingToolbox's success-path cap — nothing here should approach it,
    // since the nightly consolidation keeps a single theme well under this
    private const int MAX_RESULT_CHARS = 8_000;

    // themes read in one call: past this a list is a way to dump the whole store one query at a time
    private const int MAX_NAMES = 10;

    public function __construct(
        private ConversationContext $conversationContext,
        private PrivacyPolicy $privacyPolicy,
        private MemoryThemeRepository $themeRepository,
        private MemoryFactRepository $factRepository,
        private MemoryRepository $memoryRepository,
    ) {
    }

    /**
     * @param ?string $theme one theme name from the `# Memory` section, or several separated by
     *                       commas; omit to load everything (all themes plus the raw,
     *                       not-yet-consolidated inbox)
     * @param bool    $facts also list the facts, by month
     */
    public function __invoke(?string $theme = null, bool $facts = false): string
    {
        $owner = $this->conversationContext->requireOwner();
        $level = $this->privacyPolicy->effectiveLevel();
        $levels = $level->readable();

        $names = null === $theme ? [] : array_values(array_unique(array_filter(array_map(trim(...), explode(',', $theme)), static fn (string $n): bool => '' !== $n)));

        if (1 === \count($names)) {
            return $this->one($owner, $names[0], $level, $levels, $facts);
        }

        if ([] !== $names) {
            $several = $this->several($owner, \array_slice($names, 0, self::MAX_NAMES), $level, $levels, $facts);

            // a theme whose own name carries a comma ("Famille, amis") was split apart: try it whole
            if ([] === $several['themes'] && null !== $this->themeRepository->findOneByOwnerAndName($owner, trim($theme))) {
                return $this->one($owner, trim($theme), $level, $levels, $facts);
            }

            $payload = ['themes' => $several['themes'], 'not_found' => $several['not_found']];

            if (\count($names) > self::MAX_NAMES) {
                $payload['truncated'] = true;
                $payload['note'] = \sprintf('At most %d themes per call; the rest were not read.', self::MAX_NAMES);
            }

            return [] === $several['themes']
                ? ToolOutput::encode($payload + ['known_themes' => $this->readableThemeNames($owner, $levels)])
                : ToolOutput::encode($payload);
        }

        $themes = [];
        foreach ($this->themeRepository->findByOwner($owner) as $t) {
            $stored = $this->factRepository->findByTheme($t, $levels);
            if ([] === $stored) {
                continue;
            }

            $themes[] = $this->present($t, $stored, $level, null, $facts);
        }

        $inbox = array_map(
            static fn (Memory $m): string => (string) $m->getContent(),
            $this->memoryRepository->findByOwner($owner, $levels),
        );

        return $this->truncateWhole(['themes' => $themes, 'recently_noted' => $inbox]);
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     */
    private function one(User $owner, string $name, PrivacyLevel $level, array $levels, bool $withFacts): string
    {
        $found = $this->themeRepository->findOneByOwnerAndName($owner, $name);
        $stored = null !== $found ? $this->factRepository->findByTheme($found, $levels) : [];

        // a theme this tier cannot read reports "found: false" exactly as if it did not
        // exist — same treatment whether the name is unknown or every fact in it is hidden
        if (null === $found || [] === $stored) {
            return ToolOutput::encode([
                'found' => false,
                'known_themes' => $this->readableThemeNames($owner, $levels),
            ]);
        }

        return ToolOutput::encode(['found' => true] + $this->present($found, $stored, $level, self::MAX_RESULT_CHARS, $withFacts));
    }

    /**
     * Several themes share one result budget: the facts of a later theme are cut first, and a
     * theme that no longer fits at all is reported in not_found rather than silently dropped.
     *
     * @param list<string>                 $names
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return array{themes: list<array<string, mixed>>, not_found: list<string>}
     */
    private function several(User $owner, array $names, PrivacyLevel $level, array $levels, bool $withFacts): array
    {
        $themes = [];
        $notFound = [];
        $budget = self::MAX_RESULT_CHARS;

        foreach ($names as $name) {
            $found = $this->themeRepository->findOneByOwnerAndName($owner, $name);
            $stored = null !== $found ? $this->factRepository->findByTheme($found, $levels) : [];

            if (null === $found || [] === $stored || $budget <= 0) {
                $notFound[] = $name;

                continue;
            }

            $presented = $this->present($found, $stored, $level, $budget, $withFacts);
            $budget -= mb_strlen(ToolOutput::encode($presented));
            $themes[] = $presented;
        }

        return ['themes' => $themes, 'not_found' => $notFound];
    }

    /**
     * One query, not one per theme: the facts this tier may read, grouped back by theme in render order.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<string>
     */
    private function readableThemeNames(User $owner, array $levels): array
    {
        $names = [];
        foreach ($this->factRepository->findByOwner($owner, $levels) as $fact) {
            $names[(int) $fact->getTheme()?->getId()] ??= (string) $fact->getTheme()?->getName();
        }

        return array_values($names);
    }

    /**
     * The summary and the note are the ones written for this level — a public tier never reads the one
     * that covers private facts — and a note that is out of date is not served. The facts are listed
     * when asked for, and always when there is no note to read instead.
     *
     * @param list<MemoryFact> $facts
     * @param int|null         $budget characters the facts may take, null for no cap
     *
     * @return array{theme: ?string, updated_at: ?string, summary: ?string, synthesis?: string, facts?: list<string>, truncated?: true}
     */
    private function present(MemoryTheme $theme, array $facts, PrivacyLevel $level, ?int $budget, bool $withFacts): array
    {
        $synthesis = $theme->synthesisFor($level);
        $presented = [
            'theme' => $theme->getName(),
            'updated_at' => ($theme->getContentUpdatedAt() ?? $theme->getCreatedAt())?->format('Y-m-d'),
            'summary' => $theme->summaryFor($level),
        ];

        if (null !== $synthesis) {
            $presented['synthesis'] = $synthesis;
        }

        if (null !== $synthesis && !$withFacts) {
            return $presented;
        }

        // dated by month, so an old fact can be told from a recent one
        $lines = array_map(static fn (MemoryFact $f): string => (null === $f->getObservedAt() ? '' : '('.$f->getObservedAt()->format('Y-m').') ').($f->isDerived() ? '(inferred) ' : '').$f->getContent(), $facts);
        $presented['facts'] = $lines;

        if (null === $budget) {
            return $presented;
        }

        $kept = [];
        $chars = 0;

        foreach ($lines as $line) {
            $chars += mb_strlen($line) + 4;

            if ($chars > $budget) {
                return ['facts' => $kept, 'truncated' => true] + $presented;
            }

            $kept[] = $line;
        }

        return $presented;
    }

    /**
     * @param array{themes: list<array{theme: ?string, updated_at: ?string, summary: ?string, synthesis?: string, facts?: list<string>}>, recently_noted: list<string>} $payload
     */
    private function truncateWhole(array $payload): string
    {
        $encoded = ToolOutput::encode($payload + ['truncated' => false]);
        if (mb_strlen($encoded) <= self::MAX_RESULT_CHARS) {
            return $encoded;
        }

        // drop the inbox first — it is the volatile, unstructured half — before touching themes
        $payload['recently_noted'] = [];
        $encoded = ToolOutput::encode($payload + ['truncated' => true]);
        if (mb_strlen($encoded) <= self::MAX_RESULT_CHARS) {
            return $encoded;
        }

        return ToolOutput::encode([
            'themes' => [],
            'recently_noted' => [],
            'truncated' => true,
            'note' => 'Too much to return at once. Call memory_read with a specific theme name instead.',
            'known_themes' => array_column($payload['themes'], 'theme'),
        ]);
    }
}
