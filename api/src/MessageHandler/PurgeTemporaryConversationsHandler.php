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

use App\Entity\User;
use App\Mercure\UserEventPublisher;
use App\Message\PurgeTemporaryConversations;
use App\Repository\ArtifactRepository;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// a temporary conversation lives a day past its last activity
#[AsMessageHandler]
final readonly class PurgeTemporaryConversationsHandler
{
    private const string LIFETIME = '-24 hours';
    private const int BATCH_SIZE = 50;
    private const int MAX_BATCHES = 20;

    public function __construct(
        private ConversationRepository $conversations,
        private ArtifactRepository $artifacts,
        private EntityManagerInterface $entityManager,
        private UserEventPublisher $userEventPublisher,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeTemporaryConversations $message): void
    {
        $threshold = new \DateTimeImmutable(self::LIFETIME);
        $removed = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; ++$batch) {
            $expired = $this->conversations->findExpiredTemporary($threshold, self::BATCH_SIZE);
            if ([] === $expired) {
                break;
            }

            // through the ORM, one entity at a time: a bulk DELETE would leave the attached and
            // generated files on disk, since only a postRemove reaches their cleaners
            $gone = [];
            foreach ($expired as $conversation) {
                $owner = $conversation->getOwner();
                if ($owner instanceof User && null !== $conversation->getId()) {
                    $gone[] = [$conversation->getId(), $owner];
                }
                // an artifact outlives its conversation, except the ones a temporary conversation made
                $this->artifacts->purgeTemporaryOf($conversation);
                $this->entityManager->remove($conversation);
            }
            $this->entityManager->flush();
            $removed += \count($expired);

            // a tab still showing one learns it is gone
            foreach ($gone as [$id, $owner]) {
                $this->userEventPublisher->conversationRemoved($id, $owner);
            }
        }

        if ($removed > 0) {
            $this->logger->info('Purged expired temporary conversations.', ['count' => $removed]);
        }
    }
}
