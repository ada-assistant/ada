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

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mines conversations for durable facts about their owner. Reads the raw transcript rather than the
 * working-memory summary: rows are never deleted, so the transcript is always the faithful source,
 * and gating this on the fold meant short conversations — most of them — never contributed anything.
 */
final readonly class MemoryMaintenanceRunner
{
    // one conversation's slice: enough to carry a long exchange, sized for the utility model's window.
    // The per-message caps are asymmetric on purpose — the facts are in what the user writes, and
    // the prompt only reads the assistant's lines to disambiguate. At a shared cap, a chatty
    // assistant ate the whole budget and evicted the very messages this pass exists to mine.
    private const int MAX_MESSAGES_PER_CONVERSATION = 40;
    private const int MAX_CHARS_PER_USER_MESSAGE = 2_000;
    private const int MAX_CHARS_PER_ASSISTANT_MESSAGE = 400;
    private const int MAX_CHARS_PER_CONVERSATION = 12_000;

    // whatever a single user's per-pass budget (advanced.memory.extractions_per_night) does not
    // cover keeps its watermark and is picked up the next night. One conversation per call, so it
    // is also the conversation budget.
    private const int MAX_CONVERSATIONS_PER_USER = 20;

    // below this, the new window is small talk: skipped WITHOUT advancing the watermark, so the
    // content is still there once the conversation grows. The candidate query applies the same
    // threshold, so such a conversation does not hold one of the per-user slots meanwhile.
    private const int MIN_NEW_CHARS = 200;

    public function __construct(
        private UserRepository $userRepository,
        private ConversationRepository $conversationRepository,
        private ChatMessageRepository $chatMessageRepository,
        private MemoryLlm $memoryLlm,
        private TranscriptRenderer $transcriptRenderer,
        private MemoryFiler $filer,
        private EntityManagerInterface $entityManager,
        private ?LoggerInterface $logger = null,
        #[Autowire('%env(int:ADA_MEMORY_EXTRACTIONS_PER_NIGHT)%')]
        private int $extractionsPerNight = 5,
        private ?MemoryMaintenanceGuard $guard = null,
        private ?MemoryThemeRepository $themeRepository = null,
        private ?MemoryRepository $memoryRepository = null,
    ) {
    }

    public function extractionsPerNight(): int
    {
        return $this->extractionsPerNight;
    }

    /**
     * @param (\Closure(Conversation, Extraction|null): void)|null $onExtraction called once per
     *                                                                           conversation actually served to the LLM, with the facts it returned — null on a
     *                                                                           breakdown. This is what --dry-run prints: the counters cannot tell a good extraction
     *                                                                           from a factually true but worthless one, which is the only failure mode that matters
     *                                                                           here. It runs inside the per-user try below (so throwing from it reads as that user
     *                                                                           failing) and before clear(), so the Conversation is still managed.
     *
     * $maxCalls lifts the per-user call cap for one manual pass (a backlog to drain). $full forgets
     * what was already mined, so the whole history is read again; in a dry run it only ignores the
     * marks, so the same conversations can be replayed to compare two prompts, and nothing is written. $summarize false leaves the theme summaries for a later pass (a backlog run writes
     * them once, at the end).
     *
     * @return array{users: int, conversations: int, skipped: int, calls: int, memories: int, dropped: int, filed: int, themes: int, filing_calls: int, summaries: int}
     */
    public function run(
        ?User $only = null,
        bool $dryRun = false,
        ?\Closure $onExtraction = null,
        ?int $maxCalls = null,
        bool $full = false,
        bool $summarize = true,
    ): array {
        $report = ['users' => 0, 'conversations' => 0, 'skipped' => 0, 'calls' => 0, 'memories' => 0, 'dropped' => 0, 'filed' => 0, 'themes' => 0, 'filing_calls' => 0, 'summaries' => 0];

        $userIds = null !== $only
            ? [(int) $only->getId()]
            : $this->userRepository->findAllIds();

        // find-per-id then clear(): toIterable()+clear() mid-iteration corrupts the doctrine cursor; re-find() after clear() is safe
        foreach ($userIds as $userId) {
            $user = $this->userRepository->find($userId);

            if (null === $user) {
                // deleted between the id scan and now
                continue;
            }

            // another process (the cron, a manual backlog run) already works on this user
            if (false === ($this->guard?->claim($userId) ?? true)) {
                $this->logger?->info('Memory maintenance skipped a user: already being processed.', ['owner_id' => $userId]);

                continue;
            }

            ++$report['users'];

            try {
                if ($full && !$dryRun) {
                    $this->conversationRepository->resetConsolidationMarks($user);
                }

                foreach ($this->consolidate($user, $dryRun, $onExtraction, max(1, $maxCalls ?? $this->extractionsPerNight), $summarize, $full && $dryRun) as $key => $value) {
                    $report[$key] += $value;
                }
            } catch (\Throwable $e) {
                // one user's failure must not lose the whole pass — Messenger would replay it from scratch
                $this->logger?->error('Memory maintenance failed for a user; skipping.', [
                    'owner_id' => $userId,
                    'exception' => $e,
                ]);

                if (!$this->entityManager->isOpen()) {
                    // every subsequent flush() would throw; stop rather than fake a completed pass
                    break;
                }
            } finally {
                $this->guard?->release($userId);
            }

            // clear() detaches this user's graph so the identity map stays flat across users
            $this->entityManager->clear();
        }

        $this->logger?->info('Memory maintenance complete.', $report);

        return $report;
    }

    /**
     * Writes every pending theme summary, for the end of a backlog run that skipped them — or, with
     * $all, every summary whether pending or not.
     *
     * @return int summaries written
     */
    public function summarize(?User $only = null, bool $all = false): int
    {
        $userIds = null !== $only ? [(int) $only->getId()] : $this->userRepository->findAllIds();
        $written = 0;

        foreach ($userIds as $userId) {
            $user = $this->userRepository->find($userId);

            if (null === $user) {
                continue;
            }

            try {
                $written += $all ? $this->filer->resummarize($user) : $this->filer->summarize($user, null);
            } catch (\Throwable $e) {
                $this->logger?->error('Theme summaries failed for a user; skipping.', ['owner_id' => $userId, 'exception' => $e]);

                if (!$this->entityManager->isOpen()) {
                    break;
                }
            }

            $this->entityManager->clear();
        }

        return $written;
    }

    /**
     * Repairs what the nightly pass left scattered: facts filed under another subject, subjects
     * spelled two ways, facts that repeat each other. Nothing is extracted; the summaries of what
     * changed are written at the end. A dry run only deduplicates and writes nothing: its plan lists
     * what would go to the archive.
     *
     * @return array{themes: int, calls: int, summaries: int, archived: int, moved: int, plan: list<array{theme: string, reason: string, content: string, replaced_by: string|null}>}
     */
    public function regroup(?User $only = null, bool $relabel = false, bool $dedupe = false, bool $dryRun = false): array
    {
        $userIds = null !== $only ? [(int) $only->getId()] : $this->userRepository->findAllIds();
        $report = ['themes' => 0, 'calls' => 0, 'summaries' => 0, 'archived' => 0, 'moved' => 0, 'plan' => []];

        foreach ($userIds as $userId) {
            $user = $this->userRepository->find($userId);

            if (null === $user) {
                continue;
            }

            if (false === ($this->guard?->claim($userId) ?? true)) {
                $this->logger?->info('Memory regrouping skipped a user: already being processed.', ['owner_id' => $userId]);

                continue;
            }

            try {
                $done = $this->filer->regroup($user, $relabel, $dedupe, $dryRun);
                $report['themes'] += $done['themes'];
                $report['calls'] += $done['calls'];
                $report['archived'] += $done['archived'];
                $report['moved'] += $done['moved'];
                $report['plan'] = [...$report['plan'], ...$done['plan']];
                $report['summaries'] += $dryRun ? 0 : $this->filer->summarize($user, null);
            } catch (\Throwable $e) {
                $this->logger?->error('Memory regrouping failed for a user; skipping.', ['owner_id' => $userId, 'exception' => $e]);

                if (!$this->entityManager->isOpen()) {
                    break;
                }
            } finally {
                $this->guard?->release($userId);
            }

            $this->entityManager->clear();
        }

        return $report;
    }

    /**
     * @param (\Closure(Conversation, Extraction|null): void)|null $onExtraction
     *
     * @return array{conversations: int, skipped: int, calls: int, memories: int, dropped: int, filed: int, themes: int, filing_calls: int, summaries: int}
     */
    private function consolidate(User $user, bool $dryRun, ?\Closure $onExtraction, int $maxCalls, bool $summarize, bool $ignoreMarks): array
    {
        $extraction = $this->extract($user, $dryRun, $onExtraction, $maxCalls, $ignoreMarks);

        // filing the inbox runs for everyone, whether or not extraction found anything: a user with
        // no candidate conversation but a full inbox used to be skipped entirely.
        $filing = $this->filer->file($user, $dryRun);
        $summaries = $dryRun || !$summarize ? 0 : $this->filer->summarize($user);

        return [
            'conversations' => $extraction['conversations'],
            'skipped' => $extraction['skipped'],
            'calls' => $extraction['calls'],
            'memories' => $extraction['memories'],
            'dropped' => $extraction['dropped'],
            'filed' => $filing['filed'],
            'themes' => $filing['themes'],
            'filing_calls' => $filing['calls'],
            'summaries' => $summaries,
        ];
    }

    /**
     * @param (\Closure(Conversation, Extraction|null): void)|null $onExtraction
     *
     * @return array{conversations: int, skipped: int, calls: int, memories: int, dropped: int}
     */
    private function extract(User $user, bool $dryRun, ?\Closure $onExtraction, int $maxCalls, bool $ignoreMarks): array
    {
        $candidates = $this->conversationRepository->findConsolidationCandidates($user, max(self::MAX_CONVERSATIONS_PER_USER, $maxCalls), self::MIN_NEW_CHARS, $ignoreMarks);

        if ([] === $candidates) {
            return ['conversations' => 0, 'skipped' => 0, 'calls' => 0, 'memories' => 0, 'dropped' => 0];
        }

        $themes = $this->knownThemes($user);
        $consolidated = 0;
        $skipped = 0;
        $calls = 0;
        $memories = 0;
        $dropped = 0;

        foreach ($candidates as $conversation) {
            if ($calls >= $maxCalls) {
                $this->logger?->debug('Memory extraction stopped at the per-user call cap.', ['owner_id' => $user->getId(), 'cap' => $maxCalls]);

                break;
            }

            $since = $ignoreMarks ? 0 : ($conversation->getConsolidatedUntilId() ?? 0);

            if ($this->chatMessageRepository->sumContentLengthAfterId($conversation, $since) < self::MIN_NEW_CHARS) {
                // no watermark move: the conversation may still grow into something worth reading
                ++$skipped;
                $this->logger?->debug('Memory extraction skipped a conversation: too little new text.', ['owner_id' => $user->getId(), 'conversation_id' => $conversation->getId()]);

                continue;
            }

            [$transcript, $untilId, $observedAt] = $this->window($conversation, $since);

            if ('' === $transcript || null === $untilId) {
                ++$skipped;
                $this->logger?->debug('Memory extraction skipped a conversation: its window is empty.', ['owner_id' => $user->getId(), 'conversation_id' => $conversation->getId()]);

                continue;
            }

            $extraction = $this->mine($user, $conversation, $transcript, $untilId, $observedAt, $dryRun, $themes);
            ++$calls;

            // fired on a breakdown too: "the model never read this one" is exactly what a dry run
            // is there to show
            if (null !== $onExtraction) {
                $onExtraction($conversation, $extraction);
            }

            if (null === $extraction) {
                // a broken-down call consumed nothing, so it is not reported as progress; the next
                // conversation still gets its chance and the per-user budget bounds the damage
                continue;
            }

            $memories += \count($extraction->facts);
            $dropped += \count($extraction->dropped);
            ++$consolidated;
        }

        return [
            'conversations' => $consolidated,
            'skipped' => $skipped,
            'calls' => $calls,
            'memories' => $memories,
            'dropped' => $dropped,
        ];
    }

    /**
     * One conversation, one call. Batching three transcripts behind a "---" separator made the
     * model reason about unrelated exchanges at once — the opposite of the "what does this exchange
     * as a whole show" the prompt now asks for — and attributed a fact to a lot rather than to the
     * conversation it came from.
     *
     * @param list<array{name: string, summary: string}> $themes the owner's themes, for the model to reuse their names
     *
     * @return Extraction|null the extraction (its facts are the ones recorded), or null when the LLM call broke down
     */
    private function mine(
        User $user,
        Conversation $conversation,
        string $transcript,
        int $untilId,
        ?\DateTimeImmutable $observedAt,
        bool $dryRun,
        array $themes,
    ): ?Extraction {
        // what memory_save already put in the inbox from this very conversation: said once, not twice
        $noted = array_map(static fn (Memory $m): string => (string) $m->getContent(), $this->memoryRepository?->findSavedInConversation($conversation) ?? []);
        $extraction = $this->memoryLlm->extractMemories($transcript, $user->getLocale(), $themes, $noted);

        // a breakdown is not "nothing new": stamping the watermark here would mark this
        // conversation as mined while the model never got to read it, and nothing ever looks at it
        // again. It keeps its place and comes back the next night.
        if (null === $extraction || $dryRun) {
            return $extraction;
        }

        foreach ($extraction->facts as $fact) {
            $this->entityManager->persist(
                (new Memory())
                    ->setOwner($user)
                    ->setContent($fact->content)
                    ->setTopic($fact->topic)
                    ->setObservedAt($observedAt)
                    ->setSource(MemorySource::EXTRACTED)
                    ->setConversation($conversation)
                    ->setPrivacy(PrivacyLevel::PRIVATE),
            );
        }

        // flush BEFORE stamping: a failed flush must never mark content as consumed
        $this->entityManager->flush();

        // the entity is deliberately left untouched: setting the mark on it would leave it
        // dirty, and the next flush() of the pass (a following conversation, or the
        // consolidator's) would write it back through the ORM, re-firing PreUpdate and
        // re-stamping updatedAt — the 3am unread badge this out-of-band UPDATE exists to avoid.
        // Detaching it instead is not an option either: the ChatMessage rows just read still
        // point at it, and the next flush then walks the association graph into a detached
        // parent. Nothing reads the conversation again this pass, so the stale in-memory value
        // costs nothing.
        $this->conversationRepository->persistConsolidationMark((int) $conversation->getId(), $untilId);

        return $extraction;
    }

    /**
     * The owner's themes as the extraction prompt lists them, read once per pass: filing happens after
     * every conversation was mined, so the list cannot change under the loop. The catch-all is left
     * out — "Other" is where a fact waits, not a subject to file under.
     *
     * @return list<array{name: string, summary: string}>
     */
    private function knownThemes(User $user): array
    {
        $themes = [];

        foreach ($this->themeRepository?->findByOwner($user) ?? [] as $theme) {
            if (!$theme->isCatchAll()) {
                $themes[] = ['name' => (string) $theme->getName(), 'summary' => (string) $theme->getSummary()];
            }
        }

        return $themes;
    }

    /**
     * Greedy selection rather than a substring of the rendered whole: truncating the final string
     * would drop the tail while still marking its ids consolidated — silent data loss. What does not
     * fit keeps its place and comes back the next night.
     *
     * @return array{string, int|null, \DateTimeImmutable|null} rendered transcript, the id of the last message it covers and that message's date
     */
    private function window(Conversation $conversation, int $since): array
    {
        $messages = $this->chatMessageRepository->findNonErrorAfterId($conversation, $since);

        /** @var list<ChatMessage> $selected */
        $selected = [];
        $chars = 0;
        $untilId = null;
        $observedAt = null;

        foreach ($messages as $message) {
            if (\count($selected) >= self::MAX_MESSAGES_PER_CONVERSATION) {
                break;
            }

            // through the renderer, never re-derived here: see TranscriptRenderer::lengthOf()
            $length = $this->transcriptRenderer->lengthOf(
                $message,
                self::MAX_CHARS_PER_USER_MESSAGE,
                self::MAX_CHARS_PER_ASSISTANT_MESSAGE,
            );

            if ([] !== $selected && $chars + $length > self::MAX_CHARS_PER_CONVERSATION) {
                break;
            }

            $selected[] = $message;
            $chars += $length;
            $untilId = (int) $message->getId();
            $observedAt = $message->getCreatedAt() ?? $observedAt;
        }

        if ([] === $selected) {
            return ['', null, null];
        }

        return [
            $this->transcriptRenderer->render(
                $selected,
                self::MAX_CHARS_PER_USER_MESSAGE,
                self::MAX_CHARS_PER_ASSISTANT_MESSAGE,
            ),
            $untilId,
            $observedAt,
        ];
    }
}
