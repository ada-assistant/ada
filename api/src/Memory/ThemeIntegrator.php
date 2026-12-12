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
use App\Enum\ArchiveReason;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use Psr\Log\LoggerInterface;

/**
 * Brings new facts into a theme, or tidies a theme that already holds some, one model call per
 * privacy level (the two never share a call). Words settle the obvious cases first; the model is
 * asked for a plan about the rest, and PHP disposes: an operation is carried out only when the facts
 * it names are the theme's own at that level and their words say what the model claims. Whatever is
 * refused stays, a plan nobody can read adds everything, and everything that leaves goes to the
 * archive — a duplicate is harmless, a lost fact is not.
 *
 * Does not flush: the caller controls the transaction.
 */
final readonly class ThemeIntegrator
{
    /** facts of a theme shown to the model in one call; the ones related to the new facts come first */
    private const int MAX_FACTS_SHOWN = 80;

    private const int MAX_FACT_CHARS = 600;

    private const int TOPIC_MAX_CHARS = 100;

    public function __construct(
        private MemoryLlm $memoryLlm,
        private FactArchiver $archiver,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param list<array{Memory, string|null, bool, string|null}> $items inbox rows entering the theme: the row, its topic, whether its subject was asked, the subject; none to tidy what the theme holds
     *
     * @return int model calls made
     */
    public function integrate(MemoryTheme $theme, array $items): int
    {
        $calls = 0;
        $changed = false;

        /** @var array<string, list<array{Memory, string|null, bool, string|null}>> $byLevel */
        $byLevel = [];

        foreach ($items as $item) {
            $byLevel[$item[0]->getPrivacy()->value][] = $item;
        }

        if ([] === $items) {
            foreach (PrivacyLevel::cases() as $level) {
                $byLevel[$level->value] = [];
            }
        }

        foreach ($byLevel as $level => $levelItems) {
            $done = $this->integrateLevel($theme, PrivacyLevel::from((string) $level), $levelItems);
            $calls += $done['calls'];
            $changed = $changed || $done['changed'];
        }

        if ($changed) {
            $theme->factsChanged();
        }

        return $calls;
    }

    /**
     * @param list<array{Memory, string|null, bool, string|null}> $items
     *
     * @return array{calls: int, changed: bool}
     */
    private function integrateLevel(MemoryTheme $theme, PrivacyLevel $level, array $items): array
    {
        /** @var list<MemoryFact> $existing */
        $existing = array_values(array_filter($theme->getFacts()->toArray(), static fn (MemoryFact $f): bool => $f->getPrivacy() === $level));
        $changed = false;
        /** @var list<array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $pending */
        $pending = [];

        foreach ($items as $item) {
            $profile = FactMatcher::profile((string) $item[0]->getContent());
            $superseded = [];

            // a fact the theme already says is not added, at whatever level it says it: said openly
            // covers said privately, never the other way round
            foreach ($theme->getFacts() as $fact) {
                if ($fact->getPrivacy() !== $level && PrivacyLevel::PUBLIC !== $fact->getPrivacy()) {
                    continue;
                }

                if (FactMatcher::compare($profile, FactMatcher::profile((string) $fact->getContent()))->isKnown()) {
                    continue 2;
                }
            }

            foreach ($existing as $fact) {
                if (MatchVerdict::COVERS === FactMatcher::compare($profile, FactMatcher::profile((string) $fact->getContent()))) {
                    $superseded[] = $fact;
                }
            }

            foreach ($pending as $other) {
                if (FactMatcher::compare($profile, $other['profile'])->isKnown()) {
                    continue 2;
                }
            }

            foreach ($superseded as $old) {
                $this->archiver->archive($old, ArchiveReason::SUPERSEDED, $item[0]->getContent());
                $existing = array_values(array_filter($existing, static fn (MemoryFact $f): bool => $f !== $old));
                $changed = true;
            }

            $pending[] = ['item' => $item, 'profile' => $profile];
        }

        $calls = 0;
        $locale = $theme->getOwner()?->getLocale();
        $name = (string) $theme->getName();

        if ([] === $items) {
            foreach ($this->clusters($existing) as $cluster) {
                $plan = $this->ask($name, $cluster, [], $locale);
                ++$calls;
                $changed = $this->apply($theme, $level, $plan, $cluster, [])['changed'] || $changed;
            }

            return ['calls' => $calls, 'changed' => $changed];
        }

        $keep = $pending;

        if ([] !== $pending && ([] !== $existing || \count($pending) >= 2)) {
            $shown = $this->shown($existing, $pending);
            $news = [];

            foreach ($pending as $i => $entry) {
                $news['n'.($i + 1)] = $entry;
            }

            $plan = $this->ask($name, $shown, $news, $locale);
            ++$calls;
            $applied = $this->apply($theme, $level, $plan, $shown, $news);
            $changed = $changed || $applied['changed'];
            $keep = $applied['kept'];
        }

        foreach ($keep as $entry) {
            [$memory, $topic, $aboutKnown, $about] = $entry['item'];
            $theme->addFact(
                (new MemoryFact())
                    ->setContent((string) $memory->getContent())
                    ->setPrivacy($memory->getPrivacy())
                    ->setTopic(null === $topic || '' === $topic ? null : mb_substr($topic, 0, self::TOPIC_MAX_CHARS))
                    ->setObservedAt($memory->getObservedAt())
                    ->setDerived(MemorySource::DREAMED === $memory->getSource())
                    ->setAbout($about, $aboutKnown),
            );
            $changed = true;
        }

        return ['calls' => $calls, 'changed' => $changed];
    }

    /**
     * @param list<MemoryFact>                                                                                $facts
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     *
     * @return list<array<string, mixed>>|null
     */
    private function ask(string $theme, array $facts, array $news, ?string $locale): ?array
    {
        $shown = [];

        foreach ($facts as $fact) {
            if (null !== $fact->getId()) {
                $shown[$fact->getId()] = \sprintf('(%s) %s', $fact->getObservedAt()?->format('Y-m') ?? '—', $fact->getContent());
            }
        }

        $waiting = array_map(static fn (array $entry): string => (string) $entry['item'][0]->getContent(), $news);

        /** @var list<array<string, mixed>>|null $plan */
        $plan = $this->memoryLlm->integrateTheme($theme, $shown, $waiting, $locale);

        return $plan;
    }

    /**
     * Carries out what PHP accepts of a plan. A fact the plan does not mention, or whose operation is
     * refused, stays.
     *
     * @param list<MemoryFact>                                                                                $facts
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     * @param list<array<string, mixed>>|null                                                                 $plan
     *
     * @return array{kept: list<array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}>, changed: bool}
     */
    private function apply(MemoryTheme $theme, PrivacyLevel $level, ?array $plan, array $facts, array $news): array
    {
        if (null === $plan) {
            return ['kept' => array_values($news), 'changed' => false];
        }

        /** @var array<string, MemoryFact> $byId */
        $byId = [];

        foreach ($facts as $fact) {
            if (null !== $fact->getId()) {
                $byId[(string) $fact->getId()] = $fact;
            }
        }

        $consumed = [];
        $anchors = [];
        $changed = false;
        $accepted = $refused = 0;

        foreach ($plan as $op) {
            $done = 'drop' === $op['op']
                ? $this->drop($theme, $op, $byId, $news, $consumed, $anchors)
                : $this->merge($theme, $level, $op, $byId, $news, $consumed, $anchors);

            $done ? ++$accepted : ++$refused;
            $changed = $changed || $done;
        }

        $this->logger?->info('A memory theme was integrated.', ['owner_id' => $theme->getOwner()?->getId(), 'accepted' => $accepted, 'refused' => $refused]);

        return ['kept' => array_values(array_diff_key($news, $consumed)), 'changed' => $changed];
    }

    /**
     * @param array<string, mixed>                                                                            $op
     * @param array<string, MemoryFact>                                                                       $byId
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     * @param array<string, true>                                                                             $consumed
     * @param array<string, true>                                                                             $anchors
     */
    private function drop(MemoryTheme $theme, array $op, array $byId, array $news, array &$consumed, array &$anchors): bool
    {
        $target = (string) $op['target'];
        $content = $this->contentOf($target, $byId, $news);

        if (null === $content || isset($consumed[$target]) || isset($anchors[$target])) {
            return false;
        }

        $profile = FactMatcher::profile($content);
        $sources = [];

        foreach ($op['same_as'] as $source) {
            $source = (string) $source;
            $text = $this->contentOf($source, $byId, $news);

            // what is dropped must say nothing the source does not: a paraphrase or less, never more
            if (null === $text || $source === $target || isset($consumed[$source])
                || !\in_array(FactMatcher::compare($profile, FactMatcher::profile($text)), [MatchVerdict::SAME, MatchVerdict::COVERED, MatchVerdict::CLOSE], true)) {
                continue;
            }

            $sources[$source] = $text;
        }

        if ([] === $sources) {
            return false;
        }

        $consumed[$target] = true;
        $anchors += array_fill_keys(array_keys($sources), true);
        $this->archive($theme, $target, $byId, $news, ArchiveReason::DUPLICATE, (string) array_first($sources));

        return true;
    }

    /**
     * @param array<string, mixed>                                                                            $op
     * @param array<string, MemoryFact>                                                                       $byId
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     * @param array<string, true>                                                                             $consumed
     * @param array<string, true>                                                                             $anchors
     */
    private function merge(MemoryTheme $theme, PrivacyLevel $level, array $op, array $byId, array $news, array &$consumed, array &$anchors): bool
    {
        $sources = array_map('strval', $op['from']);
        $texts = [];

        foreach ($sources as $source) {
            $text = $this->contentOf($source, $byId, $news);

            if (null === $text || isset($consumed[$source]) || isset($anchors[$source])) {
                return false;
            }

            $texts[] = $text;
        }

        $merged = (string) $op['text'];

        // shorter than what it replaces and carrying exactly its numbers and names: neither a lost
        // figure nor an invented one (a model read "90x190" as an age)
        if (mb_strlen($merged) > self::MAX_FACT_CHARS
            || mb_strlen($merged) >= array_sum(array_map(mb_strlen(...), $texts))
            || !FactMatcher::preservesDetails($merged, $texts)) {
            return false;
        }

        $facts = array_filter(array_map(static fn (string $s): ?MemoryFact => $byId[$s] ?? null, $sources));
        $inbox = array_filter(array_map(static fn (string $s): ?Memory => isset($news[$s]) ? $news[$s]['item'][0] : null, $sources));
        $dates = array_filter([
            ...array_map(static fn (MemoryFact $f): ?\DateTimeImmutable => $f->getObservedAt(), $facts),
            ...array_map(static fn (Memory $m): ?\DateTimeImmutable => $m->getObservedAt(), $inbox),
        ]);
        $topics = [
            ...array_map(static fn (MemoryFact $f): ?string => $f->getTopic(), $facts),
            ...array_map(static fn (string $s): ?string => isset($news[$s]) ? $news[$s]['item'][1] : null, $sources),
        ];
        $abouts = array_map(static fn (MemoryFact $f): ?string => $f->getAbout(), $facts);

        foreach ($sources as $source) {
            $consumed[$source] = true;
            $this->archive($theme, $source, $byId, $news, ArchiveReason::MERGED, $merged);
        }

        $theme->addFact(
            (new MemoryFact())
                ->setContent($merged)
                ->setPrivacy($level)
                ->setTopic(self::mostCommon($topics))
                ->setAbout(self::mostCommon($abouts), [] !== array_filter($abouts))
                // inferred only if everything it gathers was: a stated fact in the mix makes it stated
                ->setDerived([] === array_filter($facts, static fn (MemoryFact $f): bool => !$f->isDerived()) && [] === array_filter($inbox, static fn (Memory $m): bool => MemorySource::DREAMED !== $m->getSource()))
                ->setObservedAt([] === $dates ? null : max($dates)),
        );

        return true;
    }

    /**
     * @param array<string, MemoryFact>                                                                       $byId
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     */
    private function archive(MemoryTheme $theme, string $token, array $byId, array $news, ArchiveReason $reason, ?string $replacedBy): void
    {
        if (isset($byId[$token])) {
            $this->archiver->archive($byId[$token], $reason, $replacedBy);
        } else {
            $this->archiver->archiveInbox($news[$token]['item'][0], $theme, $reason, $replacedBy);
        }
    }

    /**
     * @param array<string, MemoryFact>                                                                       $byId
     * @param array<string, array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $news
     */
    private function contentOf(string $token, array $byId, array $news): ?string
    {
        if (isset($byId[$token])) {
            return (string) $byId[$token]->getContent();
        }

        return isset($news[$token]) ? (string) $news[$token]['item'][0]->getContent() : null;
    }

    /**
     * What the model is shown of a theme: the facts related to a new one first, the newest after
     * them, at most MAX_FACTS_SHOWN — a long theme is not cut at its tail but at its least related
     * end.
     *
     * @param list<MemoryFact>                                                                       $existing
     * @param list<array{item: array{Memory, string|null, bool, string|null}, profile: FactProfile}> $pending
     *
     * @return list<MemoryFact>
     */
    private function shown(array $existing, array $pending): array
    {
        if (\count($existing) <= self::MAX_FACTS_SHOWN) {
            return $existing;
        }

        $related = [];
        $rest = [];

        foreach ($existing as $fact) {
            $profile = FactMatcher::profile((string) $fact->getContent());
            $near = false;

            foreach ($pending as $entry) {
                if (FactMatcher::compare($entry['profile'], $profile)->isRelated()) {
                    $near = true;

                    break;
                }
            }

            if ($near) {
                $related[] = $fact;
            } else {
                $rest[] = $fact;
            }
        }

        $related = \array_slice($related, -self::MAX_FACTS_SHOWN);
        $room = self::MAX_FACTS_SHOWN - \count($related);

        return [...$related, ...($room > 0 ? \array_slice($rest, -$room) : [])];
    }

    /**
     * Groups of facts that resemble each other or are about the same thing ("Volkswagen Golf"), for a
     * theme with nothing new to compare: one model call per group, however long the theme. Facts with
     * no neighbour are left alone.
     *
     * @param list<MemoryFact> $facts
     *
     * @return list<list<MemoryFact>>
     */
    private function clusters(array $facts): array
    {
        $profiles = array_map(static fn (MemoryFact $f): FactProfile => FactMatcher::profile((string) $f->getContent()), $facts);
        $group = array_keys($facts);

        foreach ($facts as $i => $_) {
            foreach ($facts as $j => $__) {
                if ($j > $i && $group[$j] !== $group[$i] && (FactMatcher::compare($profiles[$i], $profiles[$j])->isRelated() || self::sameSubject($facts[$i], $facts[$j]))) {
                    $from = $group[$j];

                    foreach ($group as $k => $g) {
                        if ($g === $from) {
                            $group[$k] = $group[$i];
                        }
                    }
                }
            }
        }

        $clusters = [];

        foreach ($facts as $i => $fact) {
            $clusters[$group[$i]][] = $fact;
        }

        $result = [];

        foreach ($clusters as $cluster) {
            if (\count($cluster) >= 2) {
                foreach (array_chunk($cluster, self::MAX_FACTS_SHOWN) as $chunk) {
                    if (\count($chunk) >= 2) {
                        $result[] = $chunk;
                    }
                }
            }
        }

        return $result;
    }

    private static function sameSubject(MemoryFact $a, MemoryFact $b): bool
    {
        return null !== $a->getAbout() && null !== $b->getAbout() && FactSync::sameSubject($a->getAbout(), $b->getAbout());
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
}
