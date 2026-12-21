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

use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The reflection pass: reads a person's recent conversations together, with what the memory already
 * holds, and notices what the one-conversation extraction cannot — a fact it missed, a fact that has
 * since changed, something that keeps coming back. The model proposes; PHP disposes. A new fact must
 * hold up against the user's own words (numbers) or against the facts it is inferred from, repeats of
 * what is known are dropped, a replaced fact goes to the archive, and everything that enters does so
 * through the inbox as PRIVATE, so filing and integration treat it like any other souvenir. An
 * inferred pattern is the only thing marked as such.
 */
readonly class MemoryDreamer
{
    private const int MAX_CHARS_PER_CONVERSATION = 4_000;
    private const int MAX_CHARS_TOTAL = 40_000;
    private const int MAX_FACTS_SHOWN = 400;
    private const int MAX_FACT_CHARS = 600;
    private const int MIN_PATTERN_FACTS = 3;

    // a reflection that wants to rewrite the memory wholesale is a model that lost the thread
    private const array CAPS = ['add' => 10, 'correct' => 5, 'pattern' => 3];

    public function __construct(
        private MemoryLlm $memoryLlm,
        private ConversationRepository $conversationRepository,
        private ConversationWindow $window,
        private MemoryThemeRepository $themeRepository,
        private MemoryRepository $memoryRepository,
        private UserRepository $userRepository,
        private FactArchiver $archiver,
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ada:ADA_MEMORY_DREAM_CONVERSATIONS)%')]
        private int $maxConversations = 15,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param bool $full read every conversation again, not only the ones since the last pass
     *
     * @return array{conversations: int, calls: int, added: int, corrected: int, patterns: int, refused: int, plan: list<array{op: string, text: string, replaces: string|null, from: string}>}
     */
    public function dream(User $user, bool $dryRun = false, bool $full = false): array
    {
        $report = ['conversations' => 0, 'calls' => 0, 'added' => 0, 'corrected' => 0, 'patterns' => 0, 'refused' => 0, 'plan' => []];

        /** @var array<string, array{Conversation, string, \DateTimeImmutable|null}> $read */
        $read = [];
        $total = 0;

        foreach ($this->conversationRepository->findActiveSince($user, $full ? null : $user->getLastDreamAt(), $this->maxConversations) as $conversation) {
            [$transcript, $date] = $this->window->recent($conversation, self::MAX_CHARS_PER_CONVERSATION);

            if ('' === $transcript || $total + mb_strlen($transcript) > self::MAX_CHARS_TOTAL) {
                continue;
            }

            $total += mb_strlen($transcript);
            $read['c'.(\count($read) + 1)] = [$conversation, $transcript, $date];
        }

        $report['conversations'] = \count($read);

        if ([] === $read) {
            return $report;
        }

        /** @var array<int, MemoryFact> $facts */
        $facts = [];

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                if (null !== $fact->getId()) {
                    $facts[$fact->getId()] = $fact;
                }
            }
        }

        // the most recent facts when there are too many to show
        krsort($facts);
        $facts = \array_slice($facts, 0, self::MAX_FACTS_SHOWN, true);

        $shown = [];
        foreach ($facts as $id => $fact) {
            $shown[$id] = \sprintf('%s — %s%s', $fact->getTheme()?->getName(), null === $fact->getObservedAt() ? '' : '('.$fact->getObservedAt()->format('Y-m').') ', $fact->getContent());
        }

        $plan = $this->memoryLlm->dream(array_map(static fn (array $r): string => $r[1], $read), $shown, $user->getLocale());
        $report['calls'] = 1;

        // a broken answer reads nothing: the conversations stay to be read next time
        if (null === $plan) {
            return $report;
        }

        $pool = array_values(array_map(static fn (MemoryFact $f): FactProfile => FactMatcher::profile((string) $f->getContent()), $facts));

        foreach ($this->memoryRepository->findByOwner($user, PrivacyLevel::cases()) as $memory) {
            $pool[] = FactMatcher::profile((string) $memory->getContent());
        }

        $done = ['add' => 0, 'correct' => 0, 'pattern' => 0];

        foreach ($plan as $op) {
            $kind = $op['op'];

            if ($done[$kind] >= self::CAPS[$kind]) {
                ++$report['refused'];

                continue;
            }

            $entry = match ($kind) {
                'add' => $this->add($user, $op['text'], $op['from'], $read, $pool, $dryRun),
                'correct' => $this->correct($user, $op['id'], $op['text'], $op['from'], $facts, $read, $pool, $dryRun),
                'pattern' => $this->pattern($user, $op['text'], $op['ids'], $facts, $pool, $dryRun),
            };

            if (null === $entry) {
                ++$report['refused'];

                continue;
            }

            ++$done[$kind];
            $report['plan'][] = $entry;
        }

        $report['added'] = $done['add'];
        $report['corrected'] = $done['correct'];
        $report['patterns'] = $done['pattern'];

        if (!$dryRun) {
            $this->entityManager->flush();
            // after the writes, and only for an answer that was read: a failure re-reads the same conversations
            $this->userRepository->markDreamed((int) $user->getId(), new \DateTimeImmutable());
        }

        $this->logger?->info('The memory reflection ran.', ['owner_id' => $user->getId()] + $report + ['plan' => \count($report['plan'])]);

        return $report;
    }

    /**
     * @param array<string, array{Conversation, string, \DateTimeImmutable|null}> $read
     * @param list<FactProfile>                                                   $pool
     *
     * @return array{op: string, text: string, replaces: string|null, from: string}|null
     */
    private function add(User $user, string $text, string $from, array $read, array &$pool, bool $dryRun): ?array
    {
        if (!isset($read[$from]) || !$this->statesAFact($text, $read[$from][1]) || $this->isKnown($text, $pool)) {
            return null;
        }

        $pool[] = FactMatcher::profile($text);

        if (!$dryRun) {
            $this->store($user, $text, null, MemorySource::EXTRACTED, $read[$from][0], $read[$from][2]);
        }

        return ['op' => 'add', 'text' => $text, 'replaces' => null, 'from' => $from];
    }

    /**
     * @param array<int, MemoryFact>                                              $facts
     * @param array<string, array{Conversation, string, \DateTimeImmutable|null}> $read
     * @param list<FactProfile>                                                   $pool
     *
     * @return array{op: string, text: string, replaces: string|null, from: string}|null
     */
    private function correct(User $user, int $id, string $text, string $from, array $facts, array $read, array &$pool, bool $dryRun): ?array
    {
        $old = $facts[$id] ?? null;

        if (null === $old || !isset($read[$from]) || !$this->statesAFact($text, $read[$from][1])) {
            return null;
        }

        $new = FactMatcher::profile($text);
        $before = FactMatcher::profile((string) $old->getContent());

        // a correction that says what the fact already says changes nothing, and one that shares not a
        // single word with it is about something else: that is an addition, not a correction
        if (FactMatcher::compare($new, $before)->isKnown() || [] === array_intersect($new->stems, $before->stems)) {
            return null;
        }

        $pool[] = $new;
        $replaces = (string) $old->getContent();

        if (!$dryRun) {
            $this->store($user, $text, $old->getTopic(), MemorySource::EXTRACTED, $read[$from][0], $read[$from][2]);
            $theme = $old->getTheme();
            $this->archiver->archive($old, ArchiveReason::SUPERSEDED, $text);
            $theme?->factsChanged();
        }

        return ['op' => 'correct', 'text' => $text, 'replaces' => $replaces, 'from' => $from];
    }

    /**
     * @param list<int>              $ids
     * @param array<int, MemoryFact> $facts
     * @param list<FactProfile>      $pool
     *
     * @return array{op: string, text: string, replaces: string|null, from: string}|null
     */
    private function pattern(User $user, string $text, array $ids, array $facts, array &$pool, bool $dryRun): ?array
    {
        $sources = [];

        foreach ($ids as $id) {
            if (!isset($facts[$id])) {
                return null;
            }

            $sources[] = $facts[$id];
        }

        if (\count($sources) < self::MIN_PATTERN_FACTS || '' === $text || mb_strlen($text) > self::MAX_FACT_CHARS) {
            return null;
        }

        $contents = array_map(static fn (MemoryFact $f): string => (string) $f->getContent(), $sources);

        // an observation says less than what it is drawn from, and holds no number they do not hold
        if (mb_strlen($text) >= array_sum(array_map(mb_strlen(...), $contents))
            || 1 === preg_match(Grounding::TRANSIENT_START, $text)
            || !Grounding::numbersAreGrounded($text, mb_strtolower(implode("\n", $contents)))
            || $this->isKnown($text, $pool)) {
            return null;
        }

        $pool[] = FactMatcher::profile($text);

        if (!$dryRun) {
            $topics = array_count_values(array_filter(array_map(static fn (MemoryFact $f): ?string => $f->getTopic(), $sources), static fn (?string $t): bool => null !== $t && '' !== $t));
            arsort($topics);
            $this->store($user, $text, [] === $topics ? null : (string) array_key_first($topics), MemorySource::DREAMED, null, new \DateTimeImmutable());
        }

        return ['op' => 'pattern', 'text' => $text, 'replaces' => null, 'from' => implode(', ', $ids)];
    }

    /** a fact the conversation backs: a usable length, no search or purchase, and numbers the user wrote */
    private function statesAFact(string $text, string $transcript): bool
    {
        return '' !== $text
            && mb_strlen($text) <= self::MAX_FACT_CHARS
            && 1 !== preg_match(Grounding::TRANSIENT_START, $text)
            && Grounding::numbersAreGrounded($text, Grounding::userText($transcript));
    }

    /**
     * @param list<FactProfile> $pool
     */
    private function isKnown(string $text, array $pool): bool
    {
        $nearest = FactMatcher::nearest(FactMatcher::profile($text), $pool);

        return null !== $nearest && $nearest[1]->isKnown();
    }

    private function store(User $user, string $text, ?string $topic, MemorySource $source, ?Conversation $conversation, ?\DateTimeImmutable $day): void
    {
        $this->entityManager->persist(
            (new Memory())
                ->setOwner($user)
                ->setContent($text)
                ->setTopic(null === $topic ? null : mb_substr($topic, 0, 100))
                ->setObservedAt($day)
                ->setSource($source)
                ->setConversation($conversation)
                // only the user publishes a fact
                ->setPrivacy(PrivacyLevel::PRIVATE),
        );
    }
}
