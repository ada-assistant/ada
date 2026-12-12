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
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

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

    /** facts of one theme shown to the model when it reconciles new ones with them: the most recent */
    private const int MAX_FACTS_TO_RECONCILE = 80;

    /** facts parked in the catch-all offered to the model per pass: the newest, the oldest strays never leave */
    private const int MAX_TIDY_PER_PASS = 30;

    /** subjects already in use shown to the model when it labels facts, the most frequent first */
    private const int MAX_KNOWN_SUBJECTS = 40;

    /** subject groups rewritten per nightly pass: each is a model call */
    private const int MAX_CONDENSE_PER_PASS = 10;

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
        private TranslatorInterface $translator,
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

        // last: it rewrites the themes this pass just changed, whatever moved into them
        $result['calls'] += $this->rewriteRepeats($user);

        return $result;
    }

    /**
     * The repair pass behind `ada:memory:maintenance --relabel --condense`: strays out of the broad
     * themes, optionally every subject asked again (the spellings of an old pass disagreed), the
     * subjects that now recur given their theme, and optionally every theme rewritten without
     * repetition, stale or not.
     *
     * @return array{themes: int, calls: int}
     */
    public function regroup(User $user, bool $relabel, bool $condense): array
    {
        if ($this->maxThemes <= 0) {
            return ['themes' => 0, 'calls' => 0];
        }

        $themes = $this->rerouteStrays($user);

        if ($relabel) {
            foreach ($this->factRepository->findByOwner($user, PrivacyLevel::cases()) as $fact) {
                $fact->setAbout(null, false);
            }

            $this->entityManager->flush();
        }

        $calls = $this->labelSubjects($user, $relabel ? self::RELABEL_LIMIT : null);
        $themes += $this->splitSubjects($user);

        if ($condense) {
            $calls += $this->rewriteRepeats($user, true);
        }

        return ['themes' => $themes, 'calls' => $calls];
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
                if (self::absorbs($born, $factById[$id])) {
                    $this->entityManager->remove($factById[$id]);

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
            $calls += $this->merge($group['theme'], $group['items']);
        }

        if ([] !== $parked) {
            $catchAll ??= $this->createCatchAll($user);
            $this->park($catchAll, $parked);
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
     * Adds facts to a theme, dropping what it already says and replacing what the new one makes
     * more precise. Words settle the obvious cases without a model: a new fact whose words are all
     * in an existing one adds nothing, and one that contains every word of an existing fact is that
     * fact with more detail. What words cannot settle is put to the model in one call per theme,
     * and its answer is validated here — a replacement is honoured only for a fact this theme holds
     * at the same privacy level, and an unreadable answer or a failed call adds. A duplicate is
     * harmless, a lost fact is not.
     *
     * @param list<array{Memory, string, bool, string|null}> $items
     *
     * @return int LLM calls made
     */
    private function merge(MemoryTheme $theme, array $items): int
    {
        $calls = 0;
        $decisions = $this->reconcile($theme, $items, $calls);
        $changed = false;

        foreach ($items as $i => [$memory, $topic, $aboutKnown, $about]) {
            if ('skip' === ($decisions[$i]['action'] ?? null)) {
                continue;
            }

            [$known, $replaced] = self::wordVerdict($theme, $memory);

            if ($known) {
                continue;
            }

            if ('replace' === ($decisions[$i]['action'] ?? null)) {
                foreach ($theme->getFacts() as $existing) {
                    if (null !== $existing->getId()
                        && \in_array($existing->getId(), $decisions[$i]['ids'], true)
                        && $existing->getPrivacy() === $memory->getPrivacy()
                        && !\in_array($existing, $replaced, true)) {
                        $replaced[] = $existing;
                    }
                }
            }

            foreach ($replaced as $old) {
                $theme->removeFact($old);
                $this->entityManager->remove($old);
            }

            $theme->addFact(self::factFrom($memory, $topic, $aboutKnown, $about));
            $changed = true;
        }

        if ($changed) {
            $theme->factsChanged();
        }

        return $calls;
    }

    /**
     * @return array{bool, list<MemoryFact>} whether the theme already says this fact, and the facts it
     *                                       makes more precise (same privacy level only)
     */
    private static function wordVerdict(MemoryTheme $theme, Memory $memory): array
    {
        $new = FactMatcher::profile((string) $memory->getContent());
        $replaced = [];

        foreach ($theme->getFacts() as $existing) {
            $verdict = FactMatcher::compare($new, FactMatcher::profile((string) $existing->getContent()));

            if ($verdict->isKnown()) {
                return [true, []];
            }

            if ($existing->getPrivacy() === $memory->getPrivacy() && MatchVerdict::COVERS === $verdict) {
                $replaced[] = $existing;
            }
        }

        return [false, $replaced];
    }

    /**
     * Whether the theme already says this fact at the same privacy level: a public fact is never
     * absorbed by a private one, which would lose the publication its owner chose.
     */
    private static function absorbs(MemoryTheme $theme, MemoryFact $fact): bool
    {
        $new = FactMatcher::profile((string) $fact->getContent());

        foreach ($theme->getFacts() as $existing) {
            if ($existing !== $fact
                && $existing->getPrivacy() === $fact->getPrivacy()
                && FactMatcher::compare($new, FactMatcher::profile((string) $existing->getContent()))->isKnown()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<FactProfile> $pool
     */
    private static function saysAlready(FactProfile $new, array $pool): bool
    {
        $nearest = FactMatcher::nearest($new, $pool);

        return null !== $nearest && $nearest[1]->isKnown();
    }

    /**
     * Asks the model about the new facts words could not settle, all in one call. Nothing to ask for
     * a theme with no stored fact yet (a brand-new one has nothing to be reconciled with).
     *
     * @param list<array{Memory, string, bool, string|null}> $items
     *
     * @return array<int, array{action: string, ids: list<int>}> by index in $items
     */
    private function reconcile(MemoryTheme $theme, array $items, int &$calls): array
    {
        $undecided = [];

        foreach ($items as $i => [$memory]) {
            [$known, $replaced] = self::wordVerdict($theme, $memory);

            if (!$known && [] === $replaced) {
                $undecided[$i] = (string) $memory->getContent();
            }
        }

        $existing = [];

        foreach ($theme->getFacts() as $fact) {
            if (null !== $fact->getId()) {
                $existing[$fact->getId()] = (string) $fact->getContent();
            }
        }

        if ([] === $undecided || [] === $existing) {
            return [];
        }

        $answers = $this->memoryLlm->reconcileFacts((string) $theme->getName(), \array_slice($existing, -self::MAX_FACTS_TO_RECONCILE, null, true), array_values($undecided));
        ++$calls;

        if (null === $answers) {
            return [];
        }

        $positions = array_keys($undecided);
        $decisions = [];

        foreach ($answers as $position => $decision) {
            $decisions[$positions[$position]] = $decision;
        }

        return $decisions;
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

                if (self::absorbs($theme, $fact)) {
                    $this->entityManager->remove($fact);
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

                    if (self::absorbs($target, $fact)) {
                        $this->entityManager->remove($fact);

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
     * Rewrites the facts about one subject that repeat each other into fewer: six conversations about
     * a car each restated its model and year. Only themes whose facts changed in this pass (all of
     * them with $all), a bounded number of groups a night. The model proposes, PHP disposes
     * (applyCondensed): a fact is replaced only by one that carries its every number, adds none and is
     * shorter than what it replaces; whatever is not covered stays.
     *
     * @return int LLM calls made
     */
    private function rewriteRepeats(User $user, bool $all = false): int
    {
        $calls = 0;
        $changed = false;

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if ($theme->isCatchAll() || (!$all && !$theme->isSummaryStale())) {
                continue;
            }

            foreach ($this->condensable($theme) as [$subject, $facts]) {
                if (!$all && $calls >= self::MAX_CONDENSE_PER_PASS) {
                    break 2;
                }

                $answers = $this->memoryLlm->condenseFacts($subject, self::contents($facts), $user->getLocale());
                ++$calls;

                if (null !== $answers && $this->applyCondensed($theme, $facts, $answers)) {
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $this->entityManager->flush();
        }

        return $calls;
    }

    /**
     * The groups of a theme worth rewriting: facts about one subject at one privacy level, two at
     * least. A subject theme is one group per level; a broad one is grouped by what its facts are about.
     *
     * @return list<array{string, list<MemoryFact>}> the subject and the facts
     */
    private function condensable(MemoryTheme $theme): array
    {
        /** @var array<string, list<MemoryFact>> $byLevel */
        $byLevel = [];

        foreach ($theme->getFacts() as $fact) {
            $byLevel[$fact->getPrivacy()->value][] = $fact;
        }

        $isSubjectTheme = null !== self::subjectOf($theme);
        $groups = [];

        foreach ($byLevel as $facts) {
            if ($isSubjectTheme) {
                $groups[] = [(string) $theme->getName(), $facts];

                continue;
            }

            /** @var list<array{names: list<string>, facts: list<MemoryFact>}> $bySubject */
            $bySubject = [];

            foreach ($facts as $fact) {
                $about = trim((string) $fact->getAbout());

                if ('' === $about) {
                    continue;
                }

                $matched = null;

                foreach ($bySubject as $i => $group) {
                    foreach ($group['names'] as $name) {
                        if (FactSync::sameSubject($about, $name)) {
                            $matched = $i;

                            break 2;
                        }
                    }
                }

                if (null === $matched) {
                    $bySubject[] = ['names' => [], 'facts' => []];
                    $matched = \count($bySubject) - 1;
                }

                $bySubject[$matched]['names'][] = $about;
                $bySubject[$matched]['facts'][] = $fact;
            }

            foreach ($bySubject as $group) {
                $names = $group['names'];
                usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
                $groups[] = [$names[0], $group['facts']];
            }
        }

        return array_values(array_filter($groups, static fn (array $group): bool => \count($group[1]) >= 2));
    }

    /**
     * @param list<MemoryFact>                           $facts   the group the model was shown, in the order it numbered them
     * @param list<array{text: string, from: list<int>}> $answers
     */
    private function applyCondensed(MemoryTheme $theme, array $facts, array $answers): bool
    {
        /** @var array<int, MemoryFact> $replaced */
        $replaced = [];
        $written = 0;

        foreach ($answers as $answer) {
            $sources = [];

            foreach ($answer['from'] as $i) {
                if (isset($facts[$i])) {
                    $sources[$i] = $facts[$i];
                }
            }

            $sources = array_values($sources);

            if (\count($sources) < 2 || \count(array_unique(array_map(static fn (MemoryFact $f): string => $f->getPrivacy()->value, $sources))) > 1) {
                continue;
            }

            $contents = self::contents($sources);

            // shorter than what it replaces, and the very numbers of what it replaces: neither an
            // invented figure nor a lost one (a model read "90x190" as an age)
            if (mb_strlen($answer['text']) >= array_sum(array_map(mb_strlen(...), $contents))
                || self::numbersOf([$answer['text']]) !== self::numbersOf($contents)) {
                continue;
            }

            $observed = array_filter(array_map(static fn (MemoryFact $f): ?\DateTimeImmutable => $f->getObservedAt(), $sources));
            $about = self::mostCommon(array_map(static fn (MemoryFact $f): ?string => $f->getAbout(), $sources));

            $theme->addFact(
                (new MemoryFact())
                    ->setContent($answer['text'])
                    ->setPrivacy($sources[0]->getPrivacy())
                    ->setTopic(self::mostCommon(array_map(static fn (MemoryFact $f): ?string => $f->getTopic(), $sources)))
                    ->setAbout($about, true)
                    ->setObservedAt([] === $observed ? null : max($observed)),
            );
            ++$written;

            foreach ($sources as $source) {
                $replaced[spl_object_id($source)] = $source;
            }
        }

        foreach ($replaced as $old) {
            $theme->removeFact($old);
            $this->entityManager->remove($old);
        }

        if ($written > 0) {
            $theme->factsChanged();
            $this->logger?->info('Overlapping facts of a theme were rewritten.', ['owner_id' => $theme->getOwner()?->getId(), 'facts_before' => \count($replaced), 'facts_after' => $written]);
        }

        return $written > 0;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string> the distinct numbers written in these texts, sorted
     */
    private static function numbersOf(array $texts): array
    {
        preg_match_all('/\d+/', implode(' ', $texts), $m);
        $numbers = array_values(array_unique($m[0]));
        sort($numbers);

        return $numbers;
    }

    /**
     * @param list<string|null> $values
     */
    private static function mostCommon(array $values): ?string
    {
        $counts = [];

        foreach ($values as $value) {
            if (null !== $value && '' !== trim($value)) {
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
        }

        if ([] === $counts) {
            return null;
        }

        arsort($counts);

        return (string) array_key_first($counts);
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

    /** the stored fact an inbox row becomes, its subject set only when the model was asked */
    private static function factFrom(Memory $memory, string $topic, bool $aboutKnown, ?string $about): MemoryFact
    {
        return (new MemoryFact())
            ->setContent((string) $memory->getContent())
            ->setPrivacy($memory->getPrivacy())
            ->setTopic(mb_substr($topic, 0, self::TOPIC_MAX_CHARS))
            ->setObservedAt($memory->getObservedAt())
            ->setAbout($about, $aboutKnown);
    }

    /**
     * @param list<array{Memory, string|null}> $parked
     */
    private function park(MemoryTheme $catchAll, array $parked): void
    {
        $pool = array_values(array_map(static fn (MemoryFact $f): FactProfile => FactMatcher::profile((string) $f->getContent()), $catchAll->getFacts()->toArray()));

        foreach ($parked as [$memory, $topic]) {
            $profile = FactMatcher::profile((string) $memory->getContent());

            if (self::saysAlready($profile, $pool)) {
                continue;
            }

            $pool[] = $profile;
            $catchAll->addFact(
                (new MemoryFact())
                    ->setContent((string) $memory->getContent())
                    ->setPrivacy($memory->getPrivacy())
                    ->setTopic(null === $topic ? null : mb_substr($topic, 0, self::TOPIC_MAX_CHARS))
                    ->setObservedAt($memory->getObservedAt()),
            );
        }

        $catchAll->factsChanged();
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

    private function createCatchAll(User $user): MemoryTheme
    {
        $name = $this->translator->trans('memory.catch_all_name', [], null, $user->getLocale());

        // a theme the user typed by that name must not make the unique constraint fail the night
        if (null !== $this->themeRepository->findOneByOwnerAndName($user, $name)) {
            $name .= ' (auto)';
        }

        $theme = (new MemoryTheme())->setOwner($user)->setName($name)->setCatchAll(true);
        $this->entityManager->persist($theme);

        return $theme;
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
