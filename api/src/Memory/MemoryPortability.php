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
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The memory as a file its owner keeps, and the way back in. An import never writes a theme: every
 * fact enters the inbox as PRIVATE, whatever the file says, and the nightly pass files it like any
 * other souvenir — the deduplication, `max_themes` and the summaries stay in one place. A file of
 * version 2 also carries each theme's written note and the subject of each fact, for whoever reads
 * the file: an import ignores both.
 *
 * @phpstan-type ExportedFact array{content: string, privacy: string, topic: string|null, about: string|null, observed_at: string|null, derived: bool}
 * @phpstan-type ExportedSouvenir array{content: string, privacy: string, topic: string|null, about: string|null, observed_at: string|null, derived: bool, source: string}
 */
final readonly class MemoryPortability
{
    public const int VERSION = 2;
    // a version 1 file is still read: it only lacks what an import ignores
    private const array READABLE_VERSIONS = [1, 2];
    public const int MAX_FACTS = 2000;
    public const int MAX_FACT_LENGTH = 1000;
    private const int MAX_TOPIC_LENGTH = 100;

    public function __construct(
        private MemoryThemeRepository $themes,
        private MemoryRepository $inbox,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{version: int, exported_at: string, themes: list<array{name: string, catch_all: bool, synthesis: string|null, facts: list<ExportedFact>}>, inbox: list<ExportedSouvenir>}
     */
    public function export(User $user, ?\DateTimeImmutable $now = null): array
    {
        $themes = [];
        foreach ($this->themes->findByOwner($user) as $theme) {
            $themes[] = [
                'name' => (string) $theme->getName(),
                'catch_all' => $theme->isCatchAll(),
                // for reading: only an up-to-date note, never one that describes facts since changed
                'synthesis' => $theme->synthesisFor(PrivacyLevel::PRIVATE),
                'facts' => array_values($theme->getFacts()->map(static fn (MemoryFact $fact): array => self::fact((string) $fact->getContent(), $fact->getPrivacy(), $fact->getTopic(), $fact->getAbout(), $fact->getObservedAt(), $fact->isDerived()))->toArray()),
            ];
        }

        return [
            'version' => self::VERSION,
            'exported_at' => ($now ?? new \DateTimeImmutable())->format(\DATE_ATOM),
            'themes' => $themes,
            'inbox' => array_map(
                static fn (Memory $memory): array => self::fact((string) $memory->getContent(), $memory->getPrivacy(), $memory->getTopic(), null, $memory->getObservedAt(), MemorySource::DREAMED === $memory->getSource()) + ['source' => $memory->getSource()->value],
                $this->inbox->findByOwner($user, PrivacyLevel::cases()),
            ),
        ];
    }

    /**
     * @param array<mixed> $file a decoded export; anything in it is untrusted
     *
     * @return array{imported: int, skipped: int}
     *
     * @throws \InvalidArgumentException when the file is not a memory export
     */
    public function import(User $user, array $file): array
    {
        if (!\in_array($file['version'] ?? null, self::READABLE_VERSIONS, true) || !\is_array($file['themes'] ?? null) || !\is_array($file['inbox'] ?? [])) {
            throw new \InvalidArgumentException('Not a memory export.');
        }

        $candidates = [];
        foreach ($file['themes'] as $theme) {
            if (!\is_array($theme) || !\is_array($theme['facts'] ?? null)) {
                throw new \InvalidArgumentException('Not a memory export.');
            }
            // the catch-all gathers strays of every subject: its name is not one
            $themeTopic = true === ($theme['catch_all'] ?? false) ? null : (\is_string($theme['name'] ?? null) ? $theme['name'] : null);
            foreach ($theme['facts'] as $fact) {
                $candidates[] = [$fact, $themeTopic];
            }
        }
        foreach ($file['inbox'] ?? [] as $fact) {
            $candidates[] = [$fact, null];
        }
        if (\count($candidates) > self::MAX_FACTS) {
            throw new \InvalidArgumentException('Too many facts.');
        }

        $known = $this->knownProfiles($user);
        $imported = $skipped = 0;
        foreach ($candidates as [$fact, $themeTopic]) {
            $content = \is_array($fact) && \is_string($fact['content'] ?? null) ? trim($fact['content']) : '';
            if ('' === $content || mb_strlen($content) > self::MAX_FACT_LENGTH) {
                ++$skipped;
                continue;
            }

            // an old export read back after a condensation would bring every reworded fact in again
            $profile = FactMatcher::profile($content);
            $nearest = FactMatcher::nearest($profile, $known);
            if (null !== $nearest && $nearest[1]->isKnown()) {
                ++$skipped;
                continue;
            }
            $known[] = $profile;

            $topic = \is_string($fact['topic'] ?? null) ? $fact['topic'] : $themeTopic;
            $this->entityManager->persist(
                (new Memory())
                    ->setOwner($user)
                    ->setContent($content)
                    // only the user publishes a fact, one at a time, from /memory
                    ->setPrivacy(PrivacyLevel::PRIVATE)
                    ->setSource(MemorySource::IMPORTED)
                    ->setTopic(null === $topic || '' === trim($topic) ? null : mb_substr(trim($topic), 0, self::MAX_TOPIC_LENGTH))
                    ->setObservedAt(self::day($fact['observed_at'] ?? null)),
            );
            ++$imported;
        }
        $this->entityManager->flush();

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * @return list<FactProfile> what the owner's memory already says, whatever the wording
     */
    private function knownProfiles(User $user): array
    {
        $known = [];
        foreach ($this->themes->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $known[] = FactMatcher::profile((string) $fact->getContent());
            }
        }
        foreach ($this->inbox->findByOwner($user, PrivacyLevel::cases()) as $memory) {
            $known[] = FactMatcher::profile((string) $memory->getContent());
        }

        return $known;
    }

    /**
     * @return ExportedFact
     */
    private static function fact(string $content, PrivacyLevel $privacy, ?string $topic, ?string $about, ?\DateTimeImmutable $observedAt, bool $derived): array
    {
        return ['content' => $content, 'privacy' => $privacy->value, 'topic' => $topic, 'about' => $about, 'observed_at' => $observedAt?->format('Y-m-d'), 'derived' => $derived];
    }

    private static function day(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // a day in the future was never observed
        return false === $day || $day > new \DateTimeImmutable() ? null : $day;
    }
}
