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

namespace App\Conversation;

use App\Api\Resource\BulkConversationResultResource;
use App\Entity\Conversation;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ConversationBulkAction;
use App\Mercure\UserEventPublisher;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One action over the conversations a user ticked in the listing.
 */
final readonly class ConversationBulkProcessor
{
    private const int DELETE_BATCH = 20;

    public function __construct(
        private ConversationRepository $conversations,
        private EntityManagerInterface $entityManager,
        private UserEventPublisher $userEvents,
    ) {
    }

    /**
     * @param list<string> $uuids
     */
    public function apply(User $user, ConversationBulkAction $action, array $uuids, ?Project $project = null): BulkConversationResultResource
    {
        $uuids = array_values(array_unique(array_map(strtolower(...), $uuids)));
        $targets = array_values(array_filter(
            $this->conversations->findByOwnerAndUuids($user, $uuids),
            // a scheduled channel belongs to its task, never to a project
            static fn (Conversation $c): bool => ConversationBulkAction::MOVE !== $action || !$c->isScheduled(),
        ));
        $done = array_map(static fn (Conversation $c): string => (string) $c->getUuid(), $targets);

        if ([] !== $targets) {
            match ($action) {
                ConversationBulkAction::ARCHIVE => $this->archive($user, $targets, new \DateTimeImmutable()),
                ConversationBulkAction::UNARCHIVE => $this->archive($user, $targets, null),
                ConversationBulkAction::MOVE => $this->move($user, $targets, $project),
                ConversationBulkAction::DELETE => $this->delete($user, $targets),
            };
        }

        return new BulkConversationResultResource($done, array_values(array_diff($uuids, $done)));
    }

    /**
     * @param list<Conversation> $targets
     */
    private function archive(User $user, array $targets, ?\DateTimeImmutable $at): void
    {
        $this->conversations->archiveMany($user, $this->ids($targets), $at);

        foreach ($targets as $conversation) {
            // mirrors the UPDATE for the event; nothing flushes these entities afterwards
            $conversation->setArchivedAt($at);
            $this->userEvents->conversationUpdated($conversation);
        }
    }

    /**
     * @param list<Conversation> $targets
     */
    private function move(User $user, array $targets, ?Project $project): void
    {
        $this->conversations->moveMany($user, $this->ids($targets), $project);

        foreach ($targets as $conversation) {
            $conversation->setProject($project);
            $this->userEvents->conversationUpdated($conversation);
        }
    }

    /**
     * Through the ORM, never a DELETE query: the listeners that remove attachments and generated
     * media from the disk only see an entity removal. In small batches, since each conversation
     * loads its whole message tree.
     *
     * @param list<Conversation> $targets
     */
    private function delete(User $user, array $targets): void
    {
        foreach (array_chunk($this->ids($targets), self::DELETE_BATCH) as $batch) {
            $this->entityManager->clear();

            foreach ($this->conversations->findBy(['id' => $batch, 'owner' => $user->getId()]) as $conversation) {
                $this->entityManager->remove($conversation);
            }
            $this->entityManager->flush();

            foreach ($batch as $id) {
                $this->userEvents->conversationRemoved($id, $user);
            }
        }

        $this->entityManager->clear();
    }

    /**
     * @param list<Conversation> $conversations
     *
     * @return list<int>
     */
    private function ids(array $conversations): array
    {
        return array_values(array_filter(array_map(static fn (Conversation $c): ?int => $c->getId(), $conversations)));
    }
}
