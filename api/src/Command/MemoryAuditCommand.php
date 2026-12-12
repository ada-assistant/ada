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

namespace App\Command;

use App\Entity\MemoryTheme;
use App\Enum\PrivacyLevel;
use App\Memory\FactMatcher;
use App\Memory\FactProfile;
use App\Memory\MatchVerdict;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:memory:audit',
    description: 'Count the duplicates in a user\'s memory, per theme and between themes (read-only, prints no content)',
)]
final readonly class MemoryAuditCommand
{
    // a night's extraction budget is far below this: it only bounds the count of a long backlog
    private const int BACKLOG_PROBE = 1000;

    private const int MIN_NEW_CHARS = 200;

    public function __construct(
        private UserRepository $userRepository,
        private MemoryThemeRepository $themeRepository,
        private MemoryRepository $memoryRepository,
        private ConversationRepository $conversationRepository,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'The owner to audit, by email address')]
        string $owner = '',
    ): int {
        $user = '' !== $owner ? $this->userRepository->findOneByEmail($owner) : null;

        if (null === $user) {
            $io->error('' === $owner ? 'Pass the owner with --owner=<email>.' : \sprintf('No user found with email "%s".', $owner));

            return Command::FAILURE;
        }

        $themes = $this->themeRepository->findByOwner($user);
        /** @var list<array{FactProfile, MemoryTheme, bool}> $facts the profile, its theme and whether it has no subject */
        $facts = [];
        $rows = [];
        $other = 0;

        foreach ($themes as $theme) {
            $profiles = [];

            foreach ($theme->getFacts() as $fact) {
                $profile = FactMatcher::profile((string) $fact->getContent());
                $profiles[] = $profile;
                $facts[] = [$profile, $theme, null === $fact->getAbout()];
            }

            if ($theme->isCatchAll()) {
                $other = \count($profiles);
            }

            $counts = self::pairs($profiles, $profiles, true);
            $rows[] = [(string) $theme->getName(), \count($profiles), $counts['same'], $counts['one_way'], $counts['close']];
        }

        $across = ['same' => 0, 'one_way' => 0, 'close' => 0];

        for ($i = 0, $n = \count($facts); $i < $n; ++$i) {
            for ($j = $i + 1; $j < $n; ++$j) {
                if ($facts[$i][1] === $facts[$j][1]) {
                    continue;
                }

                $key = self::bucket(FactMatcher::compare($facts[$i][0], $facts[$j][0]));

                if (null !== $key) {
                    ++$across[$key];
                }
            }
        }

        $io->section('Within each theme (pairs of facts)');
        $io->table(['Theme', 'Facts', 'Same', 'One covers the other', 'Close'], $rows);

        $io->section('Between two different themes (pairs of facts)');
        $io->definitionList(['Same' => $across['same']], ['One covers the other' => $across['one_way']], ['Close' => $across['close']]);

        $io->section('Elsewhere');
        $io->definitionList(
            ['Facts' => \count($facts)],
            ['Parked in "Other"' => $other],
            ['Without a subject' => \count(array_filter($facts, static fn (array $f): bool => $f[2]))],
            ['In the inbox' => $this->memoryRepository->countByOwner($user, PrivacyLevel::cases())],
            ['Conversations still to read (at most '.self::BACKLOG_PROBE.')' => \count($this->conversationRepository->findConsolidationCandidates($user, self::BACKLOG_PROBE, self::MIN_NEW_CHARS))],
        );

        return Command::SUCCESS;
    }

    /**
     * @param list<FactProfile> $left
     * @param list<FactProfile> $right
     *
     * @return array{same: int, one_way: int, close: int}
     */
    private static function pairs(array $left, array $right, bool $sameList): array
    {
        $counts = ['same' => 0, 'one_way' => 0, 'close' => 0];

        foreach ($left as $i => $a) {
            foreach ($right as $j => $b) {
                if ($sameList && $j <= $i) {
                    continue;
                }

                $key = self::bucket(FactMatcher::compare($a, $b));

                if (null !== $key) {
                    ++$counts[$key];
                }
            }
        }

        return $counts;
    }

    /** @return 'same'|'one_way'|'close'|null */
    private static function bucket(MatchVerdict $verdict): ?string
    {
        return match ($verdict) {
            MatchVerdict::SAME => 'same',
            MatchVerdict::COVERED, MatchVerdict::COVERS => 'one_way',
            MatchVerdict::CLOSE => 'close',
            MatchVerdict::DISTINCT => null,
        };
    }
}
