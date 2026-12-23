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

use App\Memory\MemoryDreamer;
use App\Memory\MemoryMaintenanceGuard;
use App\Message\RunMemoryDream;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunMemoryDreamHandler
{
    public function __construct(
        private UserRepository $userRepository,
        private MemoryDreamer $dreamer,
        private MemoryMaintenanceGuard $guard,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        #[Autowire('%env(bool:ada:ADA_MEMORY_DREAM_ENABLED)%')]
        private bool $enabled = false,
        #[Autowire('%env(int:ada:ADA_MEMORY_DREAM_EVERY_DAYS)%')]
        private int $everyDays = 7,
    ) {
    }

    public function __invoke(RunMemoryDream $message): void
    {
        // off until the owner has judged a dry run on a real account
        if (!$this->enabled) {
            return;
        }

        $due = new \DateTimeImmutable(\sprintf('-%d days', max(1, $this->everyDays)));

        foreach ($this->userRepository->findAllIds() as $userId) {
            $user = $this->userRepository->find($userId);
            $last = $user?->getLastDreamAt();

            if (null === $user || (null !== $last && $last > $due)) {
                continue;
            }

            if (!$user->isMemoryGenerationEnabled()) {
                // the reflection window moves on, so switching it back on never reads what was said meanwhile
                $this->userRepository->markDreamed($userId, new \DateTimeImmutable());

                continue;
            }

            if (!$this->guard->claim($userId)) {
                continue;
            }

            try {
                $this->dreamer->dream($user);
            } catch (\Throwable $e) {
                // one person's failure must not lose the others' pass
                $this->logger->error('The memory reflection failed for a user; skipping.', ['owner_id' => $userId, 'exception' => $e]);

                if (!$this->entityManager->isOpen()) {
                    return;
                }
            } finally {
                $this->guard->release($userId);
            }

            $this->entityManager->clear();
        }
    }
}
