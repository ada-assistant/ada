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

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes what a theme shows of its facts: the index entry the system prompt carries and the synthesis
 * the owner and the model read first. Both are views of the facts, never the other way round: PHP
 * checks the synthesis against them (no number they do not hold, a bounded length) and writes
 * nothing it cannot vouch for, so a failed or doubtful answer leaves the theme stale and retried.
 * The public pair is written from the public facts alone, and a theme whose public pair fails stays
 * stale whole rather than half-published.
 */
final readonly class ThemeSynthesizer
{
    public function __construct(
        private MemoryThemeRepository $themeRepository,
        private MemoryLlm $memoryLlm,
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ada:ADA_MEMORY_SYNTHESIS_CHARS)%')]
        private int $maxChars = 1500,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int|null $limit themes to write at most (null: all of them)
     *
     * @return int themes written
     */
    public function synthesize(User $user, ?int $limit): int
    {
        $written = 0;

        foreach ($this->themeRepository->findByOwner($user) as $theme) {
            if (null !== $limit && $written >= $limit) {
                break;
            }

            if ($theme->isCatchAll() || !$theme->needsWriting()) {
                continue;
            }

            if ($this->write($theme, $user)) {
                ++$written;
            }
        }

        if ($written > 0) {
            $this->entityManager->flush();
        }

        return $written;
    }

    /** the one theme an edit just made stale, written without waiting for the nightly pass */
    public function synthesizeTheme(MemoryTheme $theme): bool
    {
        $owner = $theme->getOwner();

        if (null === $owner || $theme->isCatchAll() || !$theme->needsWriting() || !$this->write($theme, $owner)) {
            return false;
        }

        $this->entityManager->flush();

        return true;
    }

    private function write(MemoryTheme $theme, User $user): bool
    {
        $facts = $theme->getFacts()->toArray();

        if ([] === $facts) {
            return false;
        }

        // the order the story happened in: the day it was said, else the day it was stored
        usort($facts, static fn (MemoryFact $a, MemoryFact $b): int => [$a->getObservedAt() ?? $a->getCreatedAt(), $a->getId()] <=> [$b->getObservedAt() ?? $b->getCreatedAt(), $b->getId()]);

        $name = (string) $theme->getName();
        $private = $this->compose($name, $facts, $user);

        if (null === $private) {
            return false;
        }

        $public = array_values(array_filter($facts, static fn (MemoryFact $f): bool => PrivacyLevel::PUBLIC === $f->getPrivacy()));
        $publicPair = null;

        if ([] !== $public) {
            $publicPair = \count($public) === \count($facts) ? $private : $this->compose($name, $public, $user);

            // a failed public pair leaves the theme stale: it is retried whole next time rather than
            // published half-written
            if (null === $publicPair) {
                return false;
            }
        }

        $theme->writeSummaries($private['index'], $publicPair['index'] ?? null);

        // a synthesis that did not pass stays stale (and unserved) while the index, which is harmless
        // to serve late, is already up to date
        $synthesised = ($this->isLone($facts) || null !== $private['synthesis'])
            && ([] === $public || $this->isLone($public) || null !== $publicPair['synthesis']);

        if ($synthesised) {
            $theme->writeSynthesis($private['synthesis'], $publicPair['synthesis'] ?? null);
        }

        return true;
    }

    /**
     * @param list<MemoryFact> $facts oldest first
     *
     * @return array{index: string, synthesis: string|null}|null null when the model broke down; a null synthesis is one PHP refused
     */
    private function compose(string $name, array $facts, User $user): ?array
    {
        // a lone fact is its own index entry, and has nothing to synthesise
        if ($this->isLone($facts)) {
            return ['index' => rtrim((string) $facts[0]->getContent(), '.').'.', 'synthesis' => null];
        }

        // an inferred fact is marked so the note hedges it instead of stating it as said
        $lines = array_map(static fn (MemoryFact $f): string => (null === $f->getObservedAt() ? '' : '('.$f->getObservedAt()->format('Y-m').') ').($f->isDerived() ? '(inferred) ' : '').$f->getContent(), $facts);
        $written = $this->memoryLlm->writeTheme($name, $lines, $user->getLocale(), $user->getFirstName(), $this->maxChars);

        if (null === $written) {
            return null;
        }

        $synthesis = $written['synthesis'];

        if ('' === $synthesis || mb_strlen($synthesis) > $this->maxChars || !$this->numbersAreGrounded($synthesis, $facts)) {
            $this->logger?->warning('A theme synthesis was refused; it stays stale.', ['owner_id' => $user->getId(), 'chars' => mb_strlen($synthesis)]);
            $synthesis = null;
        }

        return ['index' => $written['index'], 'synthesis' => $synthesis];
    }

    /**
     * @param list<MemoryFact> $facts
     */
    private function numbersAreGrounded(string $synthesis, array $facts): bool
    {
        $known = [];

        foreach ($facts as $fact) {
            $known = [...$known, ...FactMatcher::profile((string) $fact->getContent())->numbers];
        }

        return [] === array_diff(FactMatcher::profile($synthesis)->numbers, $known);
    }

    /**
     * @param list<MemoryFact> $facts
     */
    private function isLone(array $facts): bool
    {
        return 1 === \count($facts);
    }
}
