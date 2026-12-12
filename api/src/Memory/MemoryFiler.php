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

use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactArchiveRepository;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns the raw inbox into themes without asking a small model to decide anything about the
 * structure. Each fact comes with the subject the extraction gave it; a theme is the set of subjects
 * it gathers, so a fact whose subject a theme already knows goes straight in, and a subject earns a
 * theme of its own once enough facts share it. The model is only called to label the few facts that
 * arrive without a subject, and to write summaries. Whatever it gets wrong degrades to something
 * harmless — a fact parked in "Other", a stale summary — and PHP owns every decision that matters:
 * whether a theme exists, what is deleted, which privacy a fact has.
 *
 * Every fact stays at the level its inbox row carried (PRIVATE for everything the app creates):
 * filing, replacing and summarising never publish anything.
 */
readonly class MemoryFiler
{
    private const int LABEL_BATCH_SIZE = 15;

    /** per pass; the rest of the inbox keeps its place and is filed on the next one */
    private const int MAX_INBOX_PER_PASS = 200;

    private const int MAX_SUMMARIES_PER_PASS = 12;

    private const int TOPIC_MAX_CHARS = 100;

    private const int SUBJECT_BATCH_SIZE = 15;

    /** facts parked in the catch-all offered to the model per pass: the newest, the oldest strays never leave */
    private const int MAX_TIDY_PER_PASS = 30;

    /** subjects already in use shown to the model when it labels facts, the most frequent first */
    private const int MAX_KNOWN_SUBJECTS = 40;

    /** facts labelled in one manual relabel: the nightly cap does not apply to a backlog */
    private const int RELABEL_LIMIT = 5000;

    private const array CATCH_ALL_NAMES = ['other', 'autre', 'divers', 'misc', 'miscellaneous'];

    private const array NOTHING = ['filed' => 0, 'themes' => 0, 'calls' => 0, 'summaries' => 0];

    public function __construct(
        private MemoryRepository $memoryRepository,
        private MemoryThemeRepository $themeRepository,
        private MemoryFactRepository $factRepository,
        private MemoryLlm $memoryLlm,
        private EntityManagerInterface $entityManager,
        private FactArchiver $archiver,
        private CatchAllThemeFactory $catchAllFactory,
        private ThemeIntegrator $integrator,
        private MemoryFactArchiveRepository $archive,
        #[Autowire('%env(int:ADA_MEMORY_MAX_THEMES)%')]
        private int $maxThemes = 30,
        #[Autowire('%env(int:ADA_MEMORY_MIN_FACTS_PER_THEME)%')]
        private int $minFactsPerTheme = 2,
        #[Autowire('%env(int:ADA_MEMORY_SUBJECT_LABELS_PER_PASS)%')]
        private int $subjectLabelsPerPass = 60,
        // nullable for the tests that wire the filer by hand; the container always injects it
        private ?SubjectSplitter $splitter = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{filed: int, themes: int, calls: int, summaries: int} summaries is always 0 here:
     *                                                                    see summarize()
     */
    public function file(User $user, bool $dryRun = false): array
    {
        if ($dryRun || $this->maxThemes <= 0) {
            return self::NOTHING;
        }

        $inbox = $this->memoryRepository->findOldestByOwner($user, PrivacyLevel::cases(), self::MAX_INBOX_PER_PASS);
        $result = [] === $inbox ? self::NOTHING : $this->fileInbox($user, $inbox);

        // tidied only when something was just parked: a catch-all the model could not place last
        // night would be asked about again every night for the same answer
        if ($result['filed'] > 0) {
            $tidy = $this->tidyCatchAll($user);
            $result['themes'] += $tidy['themes'];
            $result['calls'] += $tidy['calls'];
        }

        // a fact that kept the topic of the theme it was parked from does not belong there
        $result['themes'] += $this->rerouteStrays($user);

        // subjects are asked after filing so tonight's facts get theirs in the same pass, and the
        // split runs after that so a subject that just reached its threshold is acted on
        $result['calls'] += $this->labelSubjects($user);
        $result['themes'] += $this->splitSubjects($user);

        return $result;
    }

    /**
     * The repair pass behind `ada:memory:maintenance --relabel --dedupe`: strays out of the broad
     * themes, optionally every subject asked again (the spellings of an old pass disagreed), the
     * subjects that now recur given their theme, and optionally the whole account deduplicated. A dry
     * run only deduplicates, and writes nothing.
     *
     * @return array{themes: int, calls: int, archived: int, moved: int, plan: list<array{theme: string, reason: string, content: string, replaced_by: string|null}>}
     */
    public function regroup(User $user, bool $relabel, bool $dedupe, bool $dryRun = false): array
    {
        $report = ['themes' => 0, 'calls' => 0, 'archived' => 0, 'moved' => 0, 'plan' => []];

        if ($this->maxThemes <= 0) {
            return $report;
        }

        if ($dryRun) {
            return ['themes' => 0] + $this->dedupe($user, true);
        }

        $report['themes'] = $this->rerouteStrays($user);

        if ($relabel) {
            foreach ($this->factRepository->findByOwner($user, PrivacyLevel::cases()) as $fact) {
                $fact->setAbout(null, false);
            }

            $this->entityManager->flush();
        }

        $report['calls'] = $this->labelSubjects($user, $relabel ? self::RELABEL_LIMIT : null);
        $report['themes'] += $this->splitSubjects($user);

        if ($dedupe) {
            $done = $this->dedupe($user);
            $report['calls'] += $done['calls'];
            $report['archived'] = $done['archived'];
            $report['moved'] = $done['moved'];
        }

        return $report;
    }

    /**
     * Retroactive deduplication of a whole account, in three steps: the facts a word comparison
     * settles (the same fact twice, anywhere, at one level; the same text published and private keeps
     * the published one), the related facts brought into the theme of the oldest of them, and one
     * model plan per theme and per group of resembling facts. Everything removed goes to the archive.
     * A dry run does all of it inside a transaction it rolls back, and returns what was archived.
     *
     * @return array{calls: int, archived: int, moved: int, plan: list<array{theme: string, reason: string, content: string, replaced_by: string|null}>}
     */
    public function dedupe(User $user, bool $dryRun = false): array
    {
        $connection = $this->entityManager->getConnection();

        if ($dryRun) {
            $connection->beginTransaction();
        }

        try {
            $before = $this->archive->lastId($user);
            $moved = $this->settleAccount($user);
            $this->entityManager->flush();

            $calls = 0;

            foreach ($this->themeRepository->findByOwner($user) as $theme) {
                $calls += $this->integrator->integrate($theme, []);
            }

            foreach ($this->themeRepository->findByOwner($user) as $theme) {
                if (!$theme->isCatchAll() && $theme->getFacts()->isEmpty()) {
                    $this->entityManager->remove($theme);
                }
            }

            $this->entityManager->flush();

            $archived = $this->archive->findAfterId($user, $before);

            return [
                'calls' => $calls,
                'archived' => \count($archived),
                'moved' => $moved,
                'plan' => $dryRun ? array_map(static fn (MemoryFactArchive $a): array => [
                    'theme' => $a->getThemeName(),
                    'reason' => $a->getReason()->value,
                    'content' => $a->getContent(),
                    'replaced_by' => $a->getReplacedBy(),
                ], $archived) : [],
            ];
        } finally {
            if ($dryRun) {
                $connection->rollBack();
                $this->entityManager->clear();
            }
        }
    }

    /**
     * What words alone settle across the whole account, oldest fact first: a later fact that an
     * earlier one already says goes to the archive, one that is only related moves to the earlier
     * one's theme ("Other" never attracts a fact, and gives its own away).
     *
     * @return int facts moved
     */
    private function settleAccount(User $user): int
    {
        /** @var list<MemoryFact> $facts */
        $facts = [];

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[] = $fact;
            }
        }

        usort($facts, static fn (MemoryFact $a, MemoryFact $b): int => [$a->getCreatedAt(), $a->getId()] <=> [$b->getCreatedAt(), $b->getId()]);

        /** @var list<FactProfile> $profiles */
        $profiles = [];
        /** @var list<MemoryFact> $placed */
        $placed = [];
        $moved = 0;

        foreach ($facts as $fact) {
            $profile = FactMatcher::profile((string) $fact->getContent());
            $nearest = FactMatcher::nearest($profile, $profiles);

            if (null === $nearest) {
                $profiles[] = $profile;
                $placed[] = $fact;

                continue;
            }

            [$i, $verdict] = $nearest;
            $older = $placed[$i];

            if ($fact->getPrivacy() !== $older->getPrivacy()) {
                // never merged across levels, except the very same text: the one the user published stays
                if (FactSync::normalize((string) $fact->getContent()) === FactSync::normalize((string) $older->getContent())) {
                    if (PrivacyLevel::PUBLIC === $fact->getPrivacy()) {
                        $this->archiver->archive($older, ArchiveReason::DUPLICATE, $fact->getContent());
                        $profiles[$i] = $profile;
                        $placed[$i] = $fact;
                    } else {
                        $this->archiver->archive($fact, ArchiveReason::DUPLICATE, $older->getContent());
                    }

                    continue;
                }

                $profiles[] = $profile;
                $placed[] = $fact;

                continue;
            }

            if ($verdict->isKnown()) {
                $this->archiver->archive($fact, ArchiveReason::DUPLICATE, $older->getContent());

                continue;
            }

            $from = $fact->getTheme();
            $home = $older->getTheme();

            if (null !== $from && null !== $home && $from !== $home && !$home->isCatchAll()) {
                $from->removeFact($fact);
                $this->entityManager->getUnitOfWork()->cancelOrphanRemoval($fact);
                $home->addFact($fact);
                $fact->setTopic(mb_substr((string) $home->getName(), 0, self::TOPIC_MAX_CHARS));
                $from->factsChanged();
                $home->factsChanged();
                ++$moved;
            }

            $profiles[] = $profile;
            $placed[] = $fact;
        }

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            // a theme that lost a fact to the archive is not what its summary says any more
            $theme->factsChanged(false);
        }

        return $moved;
    }

    /**
     * Asks the model what each not-yet-labelled fact is precisely about, a bounded number per pass
     * so a backlog never turns one night into a hundred calls. When the model cannot answer, the
     * proper nouns of the fact stand in; a fact with neither stays unlabelled and is asked again.
     *
     * @return int LLM calls made
     */
    private function labelSubjects(User $user, ?int $limit = null): int
    {
        $facts = $this->factRepository->findWithoutSubjectByOwner($user, max(0, $limit ?? $this->subjectLabelsPerPass));

        if ([] === $facts) {
            return 0;
        }

        $calls = 0;
        $known = $this->factRepository->findKnownSubjects($user, self::MAX_KNOWN_SUBJECTS);

        foreach (array_chunk($facts, self::SUBJECT_BATCH_SIZE) as $batch) {
            $subjects = $this->memoryLlm->subjectsOf(self::contents($batch), $known);
            ++$calls;

            foreach ($batch as $i => $fact) {
                if (null !== $subjects && \array_key_exists($i, $subjects)) {
                    $fact->setAbout($subjects[$i]);
                    $known = self::remember($known, $subjects[$i]);

                    continue;
                }

                $fallback = FactSync::properNouns((string) $fact->getContent());

                if (null !== $fallback) {
                    $fact->setAbout(mb_substr($fallback, 0, self::TOPIC_MAX_CHARS));
                } elseif (null !== $subjects) {
                    // the model answered but garbled this line: asking again tomorrow would get the
                    // same line garbled again, every night. No subject is a legitimate answer.
                    $fact->setAbout(null);
                }
            }
        }

        $this->entityManager->flush();

        return $calls;
    }

    /**
     * Gives a theme of its own to every subject that kept coming back (SubjectSplitter decides),
     * moving its facts out of the broad themes they sat in. A broad theme left empty disappears,
     * "Other" never does.
     *
     * @return int themes created
     */
    private function splitSubjects(User $user): int
    {
        $themes = $this->themeRepository->findByOwner($user);
        /** @var array<int, MemoryTheme> $byId */
        $byId = [];
        $taken = [];
        $facts = [];
        $count = 0;

        foreach ($themes as $theme) {
            $byId[(int) $theme->getId()] = $theme;
            $taken[] = (string) $theme->getName();

            if (!$theme->isCatchAll()) {
                ++$count;
            }

            foreach ($theme->getFacts() as $fact) {
                $facts[] = [
                    'id' => (int) $fact->getId(),
                    'about' => $fact->getAbout(),
                    'observed_at' => $fact->getObservedAt()?->format('Y-m-d'),
                ];
            }
        }

        $splits = ($this->splitter ?? new SubjectSplitter())->split($facts, $taken, max(0, $this->maxThemes - $count));

        if ([] === $splits) {
            return 0;
        }

        /** @var array<int, MemoryFact> $factById */
        $factById = [];

        foreach ($themes as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $factById[(int) $fact->getId()] = $fact;
            }
        }

        foreach ($splits as $split) {
            $born = (new MemoryTheme())->setOwner($user)->setName($split['name']);
            $this->entityManager->persist($born);
            /** @var array<int, MemoryTheme> $touched */
            $touched = [];

            foreach ($split['facts'] as $id) {
                if (!isset($factById[$id]) || null === $factById[$id]->getTheme()) {
                    continue;
                }

                $from = $factById[$id]->getTheme();
                $touched[spl_object_id($from)] = $from;
                $from->removeFact($factById[$id]);

                // two broad themes may each have kept the same fact about the subject
                $twin = self::absorbedBy($born, $factById[$id]);

                if (null !== $twin) {
                    $this->archiver->archive($factById[$id], ArchiveReason::DUPLICATE, $twin->getContent());

                    continue;
                }

                // $facts carries orphanRemoval, and the new theme's collection is not persistent yet,
                // so its add() cannot cancel the removal the way a managed collection's would
                $this->entityManager->getUnitOfWork()->cancelOrphanRemoval($factById[$id]);
                $born->addFact($factById[$id]);
            }

            $born->factsChanged();

            foreach ($touched as $from) {
                $from->factsChanged();

                if (!$from->isCatchAll() && $from->getFacts()->isEmpty()) {
                    $this->entityManager->remove($from);
                }
            }

            $this->logger?->info('A recurring subject earned its own memory theme.', [
                'owner_id' => $user->getId(),
                'facts' => \count($split['facts']),
            ]);
        }

        $this->entityManager->flush();

        return \count($splits);
    }

    /**
     * Rewrites the summary of every theme whose facts changed since its last one. Separate from
     * file() because a backlog run files many batches into the same themes: summarising once at the
     * end costs a fraction of re-summarising after each one.
     *
     * @param int|null $limit summaries to write at most (null: all of them)
     *
     * @return int summaries written
     */
    public function summarize(User $user, ?int $limit = self::MAX_SUMMARIES_PER_PASS): int
    {
        $written = 0;

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if (null !== $limit && $written >= $limit) {
                break;
            }

            if ($theme->isCatchAll() || !$theme->isSummaryStale()) {
                continue;
            }

            $facts = $theme->getFacts()->toArray();

            if ([] === $facts) {
                continue;
            }

            $name = (string) $theme->getName();
            $summary = $this->condense($user, $name, self::contents($facts));

            if (null === $summary) {
                continue;
            }

            $public = array_values(array_filter($facts, static fn (MemoryFact $f): bool => PrivacyLevel::PUBLIC === $f->getPrivacy()));
            $publicSummary = null;

            if ([] !== $public) {
                $publicSummary = \count($public) === \count($facts) ? $summary : $this->condense($user, $name, self::contents($public));

                // a failed public summary leaves the theme stale: it is retried whole next time
                // rather than published half-written
                if (null === $publicSummary) {
                    continue;
                }
            }

            $theme->writeSummaries($summary, $publicSummary);
            ++$written;
        }

        if ($written > 0) {
            $this->entityManager->flush();
        }

        return $written;
    }

    /**
     * Rewrites every theme summary of a user, whether stale or not: the way to bring summaries
     * written under an earlier wording up to date (the facts and their dates are untouched).
     *
     * @return int summaries written
     */
    public function resummarize(User $user): int
    {
        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if (!$theme->isCatchAll()) {
                $theme->factsChanged(false);
            }
        }

        return $this->summarize($user, null);
    }

    /**
     * A lone fact is its own summary; from two on, the model writes the one-line index entry that
     * says what the theme covers. Joining the facts while they fitted a budget made the summary of a
     * theme of seventeen short facts the seventeen facts themselves.
     *
     * @param list<string> $facts
     */
    private function condense(User $user, string $name, array $facts): ?string
    {
        if (1 === \count($facts)) {
            return rtrim($facts[0], '.').'.';
        }

        return $this->memoryLlm->summarizeTheme($name, $facts, $user->getLocale(), $user->getFirstName());
    }

    /**
     * @param list<Memory> $inbox
     *
     * @return array{filed: int, themes: int, calls: int, summaries: int}
     */
    private function fileInbox(User $user, array $inbox): array
    {
        /** @var array<string, MemoryTheme> $byKey a broad theme, by its own name and by every topic of its facts */
        $byKey = [];
        /** @var list<array{string, MemoryTheme}> $bySubject a theme born from a subject ("Seat Ateca"), by that subject */
        $bySubject = [];
        /** @var MemoryTheme|null $catchAll */
        $catchAll = null;
        $themeCount = 0;
        /** @var list<FactProfile> $twinProfiles every fact the owner already has, so a repeat meets its twin whatever its topic */
        $twinProfiles = [];
        /** @var list<MemoryTheme> $twinThemes the theme of each profile */
        $twinThemes = [];

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if ($theme->isCatchAll()) {
                $catchAll = $theme;

                continue;
            }

            ++$themeCount;
            $byKey[self::key((string) $theme->getName())] ??= $theme;

            foreach ($theme->getFacts() as $fact) {
                $twinProfiles[] = FactMatcher::profile((string) $fact->getContent());
                $twinThemes[] = $theme;
            }

            $subject = self::subjectOf($theme);

            // a subject theme is known by its subject only — never by the topics of its facts, or
            // once "Voiture" is gone every "[Voiture]" fact would land in "Seat Ateca"
            if (null !== $subject) {
                $bySubject[] = [$subject, $theme];

                continue;
            }

            foreach ($theme->getFacts() as $fact) {
                if (null !== $fact->getTopic()) {
                    $byKey[self::key($fact->getTopic())] ??= $theme;
                }
            }
        }

        [$abouts, $subjectCalls] = [] === $bySubject ? [[], 0] : $this->subjectsOfInbox($user, $inbox);

        [$topics, $calls] = $this->topicsOf($user, $inbox);
        $calls += $subjectCalls;

        /** @var array<string, array<int, array{Memory, string}>> $groups by topic key, then inbox index */
        $groups = [];
        /** @var list<array{Memory, string|null}> $parked */
        $parked = [];
        /** @var array<int, array{theme: MemoryTheme, items: list<array{Memory, string, bool, string|null}>}> $assigned the bool says whether the subject was asked */
        $assigned = [];

        foreach ($inbox as $i => $memory) {
            $topic = $topics[$i] ?? '';
            $key = self::key($topic);
            $about = $abouts[$i] ?? null;

            if (null !== $about) {
                foreach ($bySubject as [$subject, $theme]) {
                    if (FactSync::sameSubject($about, $subject)) {
                        $assigned[spl_object_id($theme)]['theme'] = $theme;
                        $assigned[spl_object_id($theme)]['items'][] = [$memory, '' === $topic ? (string) $theme->getName() : $topic, true, $about];

                        continue 2;
                    }
                }
            }

            // a fact that restates one the owner already has joins it, whatever topic the model chose:
            // "Voiture" and "Équipement" are how the same fact came to be stored twice
            $twin = FactMatcher::nearest(FactMatcher::profile((string) $memory->getContent()), $twinProfiles);

            if (null !== $twin) {
                $theme = $twinThemes[$twin[0]];
                $assigned[spl_object_id($theme)]['theme'] = $theme;
                $assigned[spl_object_id($theme)]['items'][] = [$memory, (string) $theme->getName(), \array_key_exists($i, $abouts), $abouts[$i] ?? null];

                continue;
            }

            if ('' === $key || \in_array($key, self::CATCH_ALL_NAMES, true) || (null !== $catchAll && self::key((string) $catchAll->getName()) === $key)) {
                $parked[] = [$memory, null];
            } else {
                // keyed by inbox index so the subject answered above follows the fact
                $groups[$key][$i] = [$memory, $topic];
            }
        }

        $created = 0;

        foreach ($groups as $key => $items) {
            // a numeric topic ("911") came back as an int key
            $key = (string) $key;
            $theme = $byKey[$key] ?? null;

            if (null === $theme) {
                $waiting = null === $catchAll ? [] : array_values(array_filter(
                    $catchAll->getFacts()->toArray(),
                    static fn (MemoryFact $f): bool => null !== $f->getTopic() && self::key($f->getTopic()) === $key,
                ));

                // a theme is born only when enough facts share a subject, counting those already
                // waiting in "Other": one stray fact never earns a theme of its own
                if (\count($items) + \count($waiting) < $this->minFactsPerTheme || $themeCount >= $this->maxThemes) {
                    foreach ($items as [$memory, $topic]) {
                        $parked[] = [$memory, $topic];
                    }

                    continue;
                }

                $theme = $this->createTheme($user, self::commonSpelling($waiting, array_values($items)), $waiting);
                $byKey[$key] = $theme;
                ++$themeCount;
                ++$created;

                if ([] !== $waiting) {
                    $catchAll->factsChanged();
                }
            }

            $assigned[spl_object_id($theme)]['theme'] = $theme;

            foreach ($items as $i => [$memory, $topic]) {
                $assigned[spl_object_id($theme)]['items'][] = [$memory, $topic, \array_key_exists($i, $abouts), $abouts[$i] ?? null];
            }
        }

        foreach ($assigned as $group) {
            $calls += $this->integrator->integrate($group['theme'], $group['items']);
        }

        if ([] !== $parked) {
            $catchAll ??= $this->catchAllFactory->create($user);
            $calls += $this->integrator->integrate($catchAll, array_map(static fn (array $p): array => [$p[0], $p[1], false, null], $parked));
        }

        // flush BEFORE emptying the inbox: a failed flush must never consume content
        $this->entityManager->flush();
        $this->memoryRepository->deleteByIds(array_map(static fn (Memory $m): int => (int) $m->getId(), $inbox));

        $this->logger?->info('Souvenirs filed into themes.', [
            'owner_id' => $user->getId(),
            'filed' => \count($inbox),
            'themes_created' => $created,
            'parked' => \count($parked),
        ]);

        return ['filed' => \count($inbox), 'themes' => $created, 'calls' => $calls, 'summaries' => 0];
    }

    /**
     * The subject of each inbox row: the one the extraction gave, or — for a fact saved without one —
     * a label asked of the model in small batches. A failed call leaves those facts without a
     * subject, which parks them: nothing is lost.
     *
     * @param list<Memory> $inbox
     *
     * @return array{array<int, string|null>, int} subject by inbox index, and the LLM calls made
     */
    private function topicsOf(User $user, array $inbox): array
    {
        $topics = [];
        $unlabelled = [];

        foreach ($inbox as $i => $memory) {
            $topics[$i] = $memory->getTopic();

            if (null === $topics[$i] || '' === trim($topics[$i])) {
                $unlabelled[] = $i;
            }
        }

        $calls = 0;

        foreach (array_chunk($unlabelled, self::LABEL_BATCH_SIZE) as $indexes) {
            $labels = $this->memoryLlm->labelFacts(array_map(static fn (int $i): string => (string) $inbox[$i]->getContent(), $indexes), $user->getLocale());
            ++$calls;

            foreach ($indexes as $position => $i) {
                $topics[$i] = $labels[$position] ?? null;
            }
        }

        return [$topics, $calls];
    }

    /**
     * The subject of each inbox row, asked only when a subject theme exists to route to: the
     * answer is kept on the fact so the nightly labelling does not ask again.
     *
     * @param list<Memory> $inbox
     *
     * @return array{array<int, string|null>, int} subject by inbox index (absent: unknown), and the LLM calls made
     */
    private function subjectsOfInbox(User $user, array $inbox): array
    {
        $abouts = [];
        $calls = 0;
        $known = $this->factRepository->findKnownSubjects($user, self::MAX_KNOWN_SUBJECTS);

        foreach (array_chunk(array_keys($inbox), self::SUBJECT_BATCH_SIZE) as $indexes) {
            $subjects = $this->memoryLlm->subjectsOf(array_map(static fn (int $i): string => (string) $inbox[$i]->getContent(), $indexes), $known);
            ++$calls;

            if (null === $subjects) {
                continue;
            }

            foreach ($indexes as $position => $i) {
                if (\array_key_exists($position, $subjects)) {
                    $abouts[$i] = $subjects[$position];
                    $known = self::remember($known, $subjects[$position]);
                }
            }
        }

        return [$abouts, $calls];
    }

    /**
     * The fact of the theme that already says this one at the same privacy level: a public fact is never
     * absorbed by a private one, which would lose the publication its owner chose.
     */
    private static function absorbedBy(MemoryTheme $theme, MemoryFact $fact): ?MemoryFact
    {
        $new = FactMatcher::profile((string) $fact->getContent());

        foreach ($theme->getFacts() as $existing) {
            if ($existing !== $fact
                && $existing->getPrivacy() === $fact->getPrivacy()
                && FactMatcher::compare($new, FactMatcher::profile((string) $existing->getContent()))->isKnown()) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Moves the facts parked in the catch-all to the theme the model says they belong to: one the user
     * has (the name is matched through key(), never trusted as a theme), or a new one that enough of
     * them share. A moved fact the target already says is dropped as a duplicate, like on filing.
     * Whatever the model leaves out or garbles stays in "Other".
     *
     * @return array{themes: int, calls: int}
     */
    private function tidyCatchAll(User $user): array
    {
        $catchAll = null;
        /** @var array<string, MemoryTheme> $named */
        $named = [];
        $known = [];
        $count = 0;

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if ($theme->isCatchAll()) {
                $catchAll = $theme;

                continue;
            }

            ++$count;
            $named[self::key((string) $theme->getName())] ??= $theme;
            $known[] = ['name' => (string) $theme->getName(), 'summary' => (string) $theme->getSummary()];
        }

        if (null === $catchAll || $catchAll->getFacts()->isEmpty()) {
            return ['themes' => 0, 'calls' => 0];
        }

        $facts = \array_slice($catchAll->getFacts()->toArray(), -self::MAX_TIDY_PER_PASS);
        $assigned = $this->memoryLlm->assignThemes(self::contents($facts), $known, $user->getLocale());

        if (null === $assigned || [] === $assigned) {
            return ['themes' => 0, 'calls' => 1];
        }

        $catchAllKey = self::key((string) $catchAll->getName());
        /** @var array<string, array{name: string, facts: list<MemoryFact>}> $groups */
        $groups = [];

        foreach ($assigned as $i => $name) {
            $key = self::key($name);

            if ('' === $key || $key === $catchAllKey || \in_array($key, self::CATCH_ALL_NAMES, true)) {
                continue;
            }

            $groups[$key]['name'] ??= $name;
            $groups[$key]['facts'][] = $facts[$i];
        }

        $created = 0;
        $moved = false;

        foreach ($groups as $key => $group) {
            $key = (string) $key;
            $theme = $named[$key] ?? null;

            if (null === $theme) {
                // a theme is born from facts that share a subject, like on filing
                if (\count($group['facts']) < $this->minFactsPerTheme || $count >= $this->maxThemes) {
                    continue;
                }

                $theme = (new MemoryTheme())->setOwner($user)->setName(mb_substr($group['name'], 0, self::TOPIC_MAX_CHARS));
                $this->entityManager->persist($theme);
                $named[$key] = $theme;
                ++$count;
                ++$created;
            }

            foreach ($group['facts'] as $fact) {
                $catchAll->removeFact($fact);
                $twin = self::absorbedBy($theme, $fact);

                if (null !== $twin) {
                    $this->archiver->archive($fact, ArchiveReason::DUPLICATE, $twin->getContent());
                } else {
                    // $facts carries orphanRemoval: without this, removing it from the catch-all deletes it
                    $this->entityManager->getUnitOfWork()->cancelOrphanRemoval($fact);
                    // a theme is routed by the topics of its facts: a "Voiture" fact left under "Équipement"
                    // would send every later car fact there too
                    $fact->setTopic(mb_substr((string) $theme->getName(), 0, self::TOPIC_MAX_CHARS));
                    $theme->addFact($fact);
                }

                $moved = true;
            }

            $theme->factsChanged();
        }

        if ($moved) {
            $catchAll->factsChanged();
            $this->logger?->info('Facts parked in the catch-all were filed into themes.', ['owner_id' => $user->getId(), 'themes_created' => $created]);
            $this->entityManager->flush();
        }

        return ['themes' => $created, 'calls' => 1];
    }

    /**
     * Takes out of a broad theme the facts filed under another subject than its own: one a theme
     * already named moves there, and several that no theme names earn one. The theme's own subject is
     * its name and, failing that, its most frequent topic (a theme the model named "Photographie" for
     * facts all topic "Photo" is not scattered). A lone stray stays where it is: it may be the model's
     * judgement, and nothing here asks a model. Idempotent, so it runs every night.
     *
     * @return int themes created
     */
    private function rerouteStrays(User $user): int
    {
        $themes = $this->themeRepository->findByOwner($user);
        /** @var array<string, MemoryTheme> $named */
        $named = [];
        $count = 0;

        foreach ($themes as $theme) {
            if (!$theme->isCatchAll()) {
                ++$count;
                $named[self::key((string) $theme->getName())] ??= $theme;
            }
        }

        $created = 0;
        $moved = false;

        foreach ($themes as $theme) {
            if ($theme->isCatchAll() || null !== self::subjectOf($theme)) {
                continue;
            }

            $own = self::key((string) $theme->getName());
            $tally = [];

            foreach ($theme->getFacts() as $fact) {
                $key = self::key((string) $fact->getTopic());

                if ('' !== $key) {
                    $tally[$key] = ($tally[$key] ?? 0) + 1;
                }
            }

            $dominant = $own;
            $best = $tally[$own] ?? 0;

            foreach ($tally as $key => $n) {
                if ($n > $best) {
                    $dominant = (string) $key;
                    $best = $n;
                }
            }

            /** @var array<string, list<MemoryFact>> $strays */
            $strays = [];

            foreach ($theme->getFacts() as $fact) {
                $key = self::key((string) $fact->getTopic());

                if ('' !== $key && $key !== $own && $key !== $dominant && !\in_array($key, self::CATCH_ALL_NAMES, true)) {
                    $strays[$key][] = $fact;
                }
            }

            foreach ($strays as $key => $facts) {
                $key = (string) $key;
                $target = $named[$key] ?? null;

                if (null === $target) {
                    if (\count($facts) < $this->minFactsPerTheme || $count >= $this->maxThemes) {
                        continue;
                    }

                    $target = (new MemoryTheme())->setOwner($user)->setName(self::commonSpelling($facts, []));
                    $this->entityManager->persist($target);
                    $named[$key] = $target;
                    ++$count;
                    ++$created;
                }

                foreach ($facts as $fact) {
                    $theme->removeFact($fact);

                    $twin = self::absorbedBy($target, $fact);

                    if (null !== $twin) {
                        $this->archiver->archive($fact, ArchiveReason::DUPLICATE, $twin->getContent());

                        continue;
                    }

                    $this->entityManager->getUnitOfWork()->cancelOrphanRemoval($fact);
                    $target->addFact($fact);
                }

                $target->factsChanged();
                $theme->factsChanged();
                $moved = true;

                $this->logger?->info('Facts filed under another subject left their broad theme.', ['owner_id' => $user->getId(), 'facts' => \count($facts)]);
            }
        }

        if ($moved) {
            $this->entityManager->flush();
        }

        return $created;
    }

    /**
     * @param list<string> $known
     *
     * @return list<string> $subject in front, spelled once whatever its case
     */
    private static function remember(array $known, ?string $subject): array
    {
        if (null === $subject || '' === $subject) {
            return $known;
        }

        $kept = array_filter($known, static fn (string $s): bool => 0 !== strcasecmp($s, $subject));

        return \array_slice([$subject, ...array_values($kept)], 0, self::MAX_KNOWN_SUBJECTS);
    }

    /**
     * @param list<MemoryFact> $waiting facts parked in "Other" under this subject: they move in
     */
    private function createTheme(User $user, string $name, array $waiting): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($user)->setName($name);
        $this->entityManager->persist($theme);

        foreach ($waiting as $fact) {
            $theme->addFact($fact);
        }

        if ([] !== $waiting) {
            $theme->factsChanged();
        }

        return $theme;
    }

    /**
     * The spelling most facts used for a subject (first one on a tie), so "Voiture" beats a stray
     * "voitures".
     *
     * @param list<MemoryFact>            $waiting
     * @param list<array{Memory, string}> $items
     */
    private static function commonSpelling(array $waiting, array $items): string
    {
        $counts = [];

        foreach ($waiting as $fact) {
            $counts[(string) $fact->getTopic()] = ($counts[(string) $fact->getTopic()] ?? 0) + 1;
        }

        foreach ($items as [, $topic]) {
            $counts[$topic] = ($counts[$topic] ?? 0) + 1;
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * What decides whether two topic names are the same one: accents, case, punctuation and a
     * plural "s" never make a new theme ("Santé" / "sante" / "Santés").
     */
    public static function key(string $name): string
    {
        $key = mb_strtolower(trim($name));

        // decompose then strip the marks: what a Transliterator would do, without building one on
        // every call (this runs on every topic of every fact)
        $folded = \Normalizer::normalize($key, \Normalizer::NFD);
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', false === $folded ? $key : (string) preg_replace('/\p{Mn}+/u', '', $folded));

        return mb_strlen($key) > 3 && str_ends_with($key, 's') ? mb_substr($key, 0, -1) : $key;
    }

    /**
     * The subject a theme was born from ("Seat Ateca"): the `about` of one of its facts that is its
     * own name. Null for a broad theme and for the catch-all.
     */
    public static function subjectOf(MemoryTheme $theme): ?string
    {
        if ($theme->isCatchAll()) {
            return null;
        }

        $name = self::key((string) $theme->getName());

        foreach ($theme->getFacts() as $fact) {
            if (null !== $fact->getAbout() && self::key($fact->getAbout()) === $name) {
                return $fact->getAbout();
            }
        }

        return null;
    }

    /**
     * @param list<MemoryFact> $facts
     *
     * @return list<string>
     */
    private static function contents(array $facts): array
    {
        return array_map(static fn (MemoryFact $f): string => (string) $f->getContent(), $facts);
    }
}
