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

namespace App\Memory;

use App\Ai\ConversationContext;
use App\Ai\Tier\ActiveTierResolver;
use App\Entity\Conversation;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Privacy\PrivacyPolicy;
use App\Repository\ConversationRepository;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\Memory\Memory;
use Symfony\AI\Agent\Memory\MemoryProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class UserMemoryProvider implements MemoryProviderInterface
{
    /**
     * MemoryWriteTool allows 10 KB per souvenir, so a count cap alone bounds nothing: one verbose
     * entry could outweigh forty short ones. Both caps apply, and the char one wins.
     */
    private const int MAX_SUMMARY_CHARS = 2_000;

    /**
     * What a tier with inline_memory: false reads instead of its facts. Deliberately carries no
     * count and no theme name: a count moves with every memory_save, a theme's name is itself
     * data (see themedBlock()), and the whole point is a `# Memory` section that is the same
     * bytes in every conversation, every day — a self-hosted backend's prompt cache depends on it.
     */
    public const string STATIC_BLOCK = "## What Ada knows about the user\nNot inlined for this model. Call `memory_read` — with a theme name, or with nothing for everything — before answering anything about the user, their preferences or their past context.";

    public function __construct(
        private Security $security,
        private ConversationContext $conversationContext,
        private PrivacyPolicy $privacyPolicy,
        private MemoryPin $memoryPin,
        private ActiveTierResolver $activeTier,
        private MemoryRepository $memoryRepository,
        private MemoryThemeRepository $themeRepository,
        private MemoryFactRepository $factRepository,
        #[Autowire('%env(int:ada:ADA_MEMORY_MAX_SOUVENIRS)%')]
        private int $maxSouvenirs = 40,
        // the budget of what stays *inline* in the `# Memory` section — not a ceiling on memory
        // itself. Room for every theme's gist in the common case; everything past it is a name,
        // and the facts behind any theme are reachable through memory_read.
        #[Autowire('%env(int:ada:ADA_MEMORY_MAX_CHARS)%')]
        private int $maxChars = 4_000,
        // what one theme may take of that budget: the block is an index the model scans to decide
        // which theme to memory_read, so a short gist per theme beats one theme in full
        #[Autowire('%env(int:ada:ADA_MEMORY_INLINE_SUMMARY_CHARS)%')]
        private int $inlineSummaryChars = 300,
        private ?LoggerInterface $logger = null,
        private ?ConversationRepository $conversations = null,
    ) {
    }

    /** @return list<Memory> */
    public function load(Input $input): array
    {
        $conversation = $this->conversationContext->get();
        $user = $conversation?->getOwner() ?? $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        // whoever is actually reading this turn — the delegated sub-task's own tier when one is
        // running, else the conversation's. A public tier never sees a private fact, whichever
        // conversation opened it. See App\Privacy\PrivacyPolicy.
        $levels = $this->privacyPolicy->readableLevels();

        // the set a conversation reads is frozen at the moment it was created — see MemoryPin's
        // docblock for the full rationale (prompt-prefix stability) and why scheduled channels are
        // exempt. Applied to themes too, this is also what makes the switch to themed rendering
        // transparent per conversation: one opened before the first consolidation sees no theme at
        // all, takes the flat path, and its block does not move by a single byte.
        $sections = [];
        $knowledge = $this->knowledge($user, $conversation, $levels);

        if (null !== $knowledge) {
            $sections[] = $knowledge;
        }

        $summary = $conversation?->getSummary();
        if (null !== $summary) {
            $sections[] = "## Summary of the current conversation\n".mb_substr($summary, 0, self::MAX_SUMMARY_CHARS);
        }

        if ([] === $sections) {
            return [];
        }

        return [new Memory(implode("\n\n", $sections))];
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     */
    private function knowledge(User $user, ?Conversation $conversation, array $levels): ?string
    {
        // the tier decides, not the channel: a scheduled task on such a tier reads memory through
        // memory_read like any other turn on it
        $tier = $this->activeTier->resolve();
        if (null !== $tier && !$tier->inlineMemory) {
            return self::STATIC_BLOCK;
        }

        // MemoryPin freezes which themes and facts a conversation reads, not what they say: a summary
        // is rewritten overnight, its date moves, a theme is renamed. The block is therefore kept as it
        // was first rendered, for the level it was rendered for. A scheduled channel has no history to
        // protect and follows the memory of the day, like the pin
        $level = $this->privacyPolicy->effectiveLevel();
        $pinned = null !== $conversation?->getId() && !$conversation->isScheduled();
        if ($pinned && $conversation->hasMemorySnapshotFor($level)) {
            return $conversation->getMemorySnapshot();
        }

        $asOf = $this->memoryPin->at($conversation);
        $themes = $this->themeRepository->findByOwner($user, $asOf);

        // no theme yet means the nightly consolidation has not reached this user — or this
        // conversation predates its first run — and the block stays the flat list it has always
        // been, byte for byte
        $block = [] === $themes
            ? $this->flatBlock($user, $levels, $asOf)
            : $this->themedBlock($user, $levels, $asOf);

        if ($pinned) {
            $conversation->pinMemory($block, $level);
            $this->conversations?->persistMemorySnapshot($conversation, $block, $level);
        }

        return $block;
    }

    /**
     * The inbox — everything memory_save has collected and the nightly pass hasn't consolidated
     * yet — no longer appears here at all: it has no structure, it is what changes on every
     * memory_save, and it is fully reachable through memory_read(). Only a budget-fitting prefix
     * of the souvenir list stays inline; the rest is a headcount, not a loss.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     */
    private function flatBlock(User $user, array $levels, ?\DateTimeImmutable $asOf): ?string
    {
        $lines = $this->souvenirLines($user, $levels, $asOf, $this->maxChars);
        $total = $this->memoryRepository->countByOwner($user, $levels, $asOf);
        $header = "## What Ada knows about the user\n";

        if ([] === $lines) {
            return 0 === $total ? null : $header.'Nothing fits inline yet — call `memory_read` to see everything.';
        }

        $body = $header.implode("\n", $lines);

        return \count($lines) < $total
            ? $body."\n\nMore in memory — call `memory_read` to see everything."
            : $body;
    }

    /**
     * Renders each theme as its summary under a header carrying the date of its last change, as
     * many as fit the inline budget, oldest first; the rest — and any theme whose summary for this
     * level is not written yet — is listed by name, never dropped silently. The facts behind a
     * summary, and the raw inbox, stay reachable through memory_read().
     *
     * A theme with no fact readable at the current level does not exist as far as this turn is
     * concerned: not a block, not a name in "Other themes". A theme's name is itself data (e.g.
     * "Therapy follow-up") — leaking only the name of an otherwise-hidden theme would defeat the
     * whole point of classifying its facts. For the same reason a public tier reads the public
     * summary, which is written from public facts only.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     */
    private function themedBlock(User $user, array $levels, ?\DateTimeImmutable $asOf): ?string
    {
        /** @var array<int, MemoryTheme> $readable */
        $readable = [];

        // already ordered oldest-theme-first — the render order
        foreach ($this->factRepository->findByOwner($user, $levels, $asOf) as $fact) {
            $theme = $fact->getTheme();
            if (null !== $theme) {
                $readable[(int) $theme->getId()] ??= $theme;
            }
        }

        $level = $this->privacyPolicy->effectiveLevel();
        $blocks = [];
        $names = [];
        $budget = $this->maxChars;
        // once a summary fails to fit, every later one is only ever named — never re-tested — so
        // what is rendered stays a *prefix* of the readable set (adding a theme at the front must
        // never move the ones already there)
        $fits = true;

        foreach ($readable as $theme) {
            $summary = $theme->isCatchAll() ? null : $theme->summaryFor($level);

            if (null === $summary || '' === trim($summary)) {
                $names[] = (string) $theme->getName();

                continue;
            }

            $date = ($theme->getContentUpdatedAt() ?? $theme->getCreatedAt())?->format('Y-m-d');
            $block = "### {$theme->getName()}".(null !== $date ? " (updated {$date})" : '')."\n".$this->gist($summary);

            if ($fits && mb_strlen($block) <= $budget) {
                $blocks[] = $block;
                $budget -= mb_strlen($block) + 2;

                continue;
            }

            $fits = false;
            $names[] = (string) $theme->getName();
        }

        if ([] === $blocks && [] === $names) {
            // nothing this tier may read at all — not a budget problem, a classification one
            return null;
        }

        if ([] === $blocks) {
            $this->logger?->warning('No memory theme summary fits the inline budget.', [
                'owner_id' => $user->getId(),
                'total' => \count($readable),
                'max_chars' => $this->maxChars,
            ]);
        }

        $body = implode("\n\n", $blocks);

        if ([] !== $names) {
            $notice = 'Other themes: '.implode(', ', $names).'. Call `memory_read` with a name to load one.';
            $body = '' === $body ? $notice : "{$body}\n\n{$notice}";
        }

        return "## What Ada knows about the user\n{$body}";
    }

    /**
     * The head of a summary, cut on a fact boundary ("; " — the filer joins short themes that way)
     * or a sentence end when it is longer than the inline allowance, with an ellipsis so the model
     * knows there is more behind memory_read.
     */
    private function gist(string $summary): string
    {
        $summary = trim($summary);

        if ($this->inlineSummaryChars <= 0 || mb_strlen($summary) <= $this->inlineSummaryChars) {
            return $summary;
        }

        $head = mb_substr($summary, 0, $this->inlineSummaryChars);
        $cut = max((int) mb_strrpos($head, '; '), (int) mb_strrpos($head, '. '));

        // a boundary too close to the start would leave almost nothing: cut mid-way instead
        if ($cut < (int) ($this->inlineSummaryChars / 2)) {
            $cut = (int) mb_strrpos($head, ' ') ?: $this->inlineSummaryChars;
        }

        return rtrim(mb_substr($head, 0, $cut), ' ;.,:-').'…';
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<string> oldest first, capped by whichever limit is reached first
     */
    private function souvenirLines(User $user, array $levels, ?\DateTimeImmutable $asOf, int $budget): array
    {
        $lines = [];

        // read newest first so the caps keep the most recent souvenirs...
        foreach ($this->memoryRepository->findByOwner($user, $levels, $this->maxSouvenirs, $asOf) as $memory) {
            $line = '- '.(string) $memory->getContent();
            if (mb_strlen($line) > $budget) {
                break;
            }

            $lines[] = $line;
            $budget -= mb_strlen($line) + 1;
        }

        // ...but render oldest first, so the day a new one does enter the section it lands at the
        // end instead of shifting every line below it
        return array_reverse($lines);
    }
}
