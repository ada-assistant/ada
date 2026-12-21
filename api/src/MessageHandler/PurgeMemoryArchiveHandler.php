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

namespace App\MessageHandler;

use App\Message\PurgeMemoryArchive;
use App\Repository\MemoryFactArchiveRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** removes through the ORM, in chunks, like every purge that must see each row go */
#[AsMessageHandler]
final readonly class PurgeMemoryArchiveHandler
{
    private const int CHUNK = 200;

    public function __construct(
        private MemoryFactArchiveRepository $archive,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_MEMORY_ARCHIVE_DAYS)%')]
        private int $days = 30,
    ) {
    }

    public function __invoke(PurgeMemoryArchive $message): void
    {
        $cutoff = new \DateTimeImmutable(\sprintf('-%d days', max(1, $this->days)));
        $removed = 0;

        while ([] !== $rows = $this->archive->findOlderThan($cutoff, self::CHUNK)) {
            foreach ($rows as $row) {
                $this->entityManager->remove($row);
            }

            $this->entityManager->flush();
            $removed += \count($rows);
        }

        if ($removed > 0) {
            $this->logger->info('Purged the memory archive.', ['count' => $removed]);
        }
    }
}
