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
use App\Message\PurgeTerminalConversations;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// what a terminal read and ran is not kept for ever: a conversation nobody went back to is deleted,
// shared with the web app or not, and so is one whose machine was unlinked
#[AsMessageHandler]
final readonly class PurgeTerminalConversationsHandler
{
    private const int MIN_DAYS = 1;
    private const int BATCH_SIZE = 50;
    private const int MAX_BATCHES = 20;

    public function __construct(
        private ConversationRepository $conversations,
        private EntityManagerInterface $entityManager,
        private UserEventPublisher $userEventPublisher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_DEVICE_CONVERSATION_RETENTION_DAYS)%')]
        private int $retentionDays,
    ) {
    }

    public function __invoke(PurgeTerminalConversations $message): void
    {
        // a variable of the environment wins over the configuration and is checked by nobody
        $threshold = $this->clock->now()->modify(\sprintf('-%d days', max(self::MIN_DAYS, $this->retentionDays)));
        $removed = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; ++$batch) {
            $expired = $this->conversations->findExpiredTerminal($threshold, self::BATCH_SIZE);
            if ([] === $expired) {
                break;
            }

            // through the ORM, one entity at a time: a bulk DELETE would leave the attached files on disk
            $listed = [];
            foreach ($expired as $conversation) {
                $owner = $conversation->getOwner();
                if ($owner instanceof User && null !== $conversation->getId() && !$conversation->isHiddenFromWeb()) {
                    $listed[] = [$conversation->getId(), $owner];
                }
                $this->entityManager->remove($conversation);
            }
            $this->entityManager->flush();
            $removed += \count($expired);

            // only a browser that could see one is told it is gone
            foreach ($listed as [$id, $owner]) {
                $this->userEventPublisher->conversationRemoved($id, $owner);
            }
        }

        if ($removed > 0) {
            $this->logger->info('Purged old terminal conversations.', ['count' => $removed]);
        }
    }
}
