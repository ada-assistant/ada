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

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The one rule that turns a recurring subject into a theme of its own, kept free of Doctrine so it
 * can be tested on plain arrays: a subject earns a theme once enough facts, said on enough distinct
 * days, are about it. Facts are described as {id, about, observed_at}; the result says which facts
 * move where, and the filer does the moving.
 *
 * Known limit: subjects are grouped by containment, greedily, so a one-word spelling that both
 * "Seat Ateca" and "Seat Ibiza" contain ("Seat") bridges them into one theme. The alternative — a
 * fact joins only when it matches every spelling already there — would keep "Golf", "VW Golf" and
 * "Volkswagen Golf" apart, and a theme too broad is better than three for one car.
 */
final readonly class SubjectSplitter
{
    public function __construct(
        #[Autowire('%env(int:ada:ADA_MEMORY_MIN_FACTS_PER_SUBJECT)%')]
        private int $minFacts = 3,
        #[Autowire('%env(int:ada:ADA_MEMORY_MIN_DAYS_PER_SUBJECT)%')]
        private int $minDays = 2,
    ) {
    }

    /**
     * @param list<array{id: int, about: string|null, observed_at: string|null}> $facts every fact of the owner, observed_at the day (Y-m-d) the user said it, null when unknown
     * @param list<string>                                                       $taken theme names already in use, never reused nor shadowed by a spelling of theirs
     * @param int                                                                $room  how many themes may still be created
     *
     * @return list<array{name: string, facts: list<int>}> one entry per theme to create, with the ids of the facts that move in
     */
    public function split(array $facts, array $taken, int $room): array
    {
        // spellings are kept as a list, never as array keys: PHP turns "911" into an int key
        /** @var list<array{names: list<array{name: string, count: int}>, ids: list<int>, days: array<string, true>}> $groups */
        $groups = [];

        foreach ($facts as $fact) {
            $about = trim((string) $fact['about']);

            if ('' === $about) {
                continue;
            }

            $matched = null;

            foreach ($groups as $i => $group) {
                foreach ($group['names'] as $named) {
                    if (FactSync::sameSubject($about, $named['name'])) {
                        $matched = $i;

                        break 2;
                    }
                }
            }

            if (null === $matched) {
                $groups[] = ['names' => [], 'ids' => [], 'days' => []];
                $matched = \count($groups) - 1;
            }

            $counted = false;

            foreach ($groups[$matched]['names'] as $j => $named) {
                if ($named['name'] === $about) {
                    ++$groups[$matched]['names'][$j]['count'];
                    $counted = true;

                    break;
                }
            }

            if (!$counted) {
                $groups[$matched]['names'][] = ['name' => $about, 'count' => 1];
            }

            $groups[$matched]['ids'][] = $fact['id'];

            if (null !== $fact['observed_at'] && '' !== $fact['observed_at']) {
                $groups[$matched]['days'][$fact['observed_at']] = true;
            }
        }

        $splits = [];

        foreach ($groups as $group) {
            if (\count($splits) >= $room) {
                break;
            }

            if (\count($group['ids']) < $this->minFacts || \count($group['days']) < $this->minDays) {
                continue;
            }

            $name = self::longestName($group['names']);

            // a subject that already names a theme — or is a spelling of one ("Volkswagen Golf"
            // next to "Golf") — is that theme: nothing to create, the filer routes new facts to it
            if (self::isTaken($name, $taken)) {
                continue;
            }

            $taken[] = $name;
            $splits[] = ['name' => $name, 'facts' => $group['ids']];
        }

        return $splits;
    }

    /**
     * @param list<string> $taken
     */
    private static function isTaken(string $name, array $taken): bool
    {
        $key = MemoryFiler::key($name);

        foreach ($taken as $existing) {
            if (MemoryFiler::key($existing) === $key || FactSync::sameSubject($name, $existing)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fullest spelling ("Volkswagen Golf" over "Golf"), the most frequent one on a tie.
     *
     * @param list<array{name: string, count: int}> $names
     */
    private static function longestName(array $names): string
    {
        usort($names, static fn (array $a, array $b): int => [mb_strlen($b['name']), $b['count']] <=> [mb_strlen($a['name']), $a['count']]);

        return $names[0]['name'];
    }
}
