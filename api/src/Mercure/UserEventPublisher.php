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

namespace App\Mercure;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Repository\NotificationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Events about what no single conversation owns (sidebar, inbox, runs, memory) on the owner's
 * `user/{id}` topic. Runs in the Messenger worker as well, so it only reads primitives and repositories —
 * never a session, a csrf token or a rendered template.
 */
readonly class UserEventPublisher
{
    public function __construct(
        private HubInterface $hub,
        private ConversationRepository $conversationRepository,
        private NotificationRepository $notificationRepository,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function conversationUpdated(Conversation $conversation): void
    {
        $owner = $conversation->getOwner();
        // the sidebar would reload on an id it does not know: a temporary conversation is not in it, nor a
        // terminal's that was not shared, of which the browser hears nothing
        if (!$owner instanceof User || $conversation->isTemporary() || $conversation->isHiddenFromWeb()) {
            return;
        }

        $this->publish($owner, [
            'type' => 'conversation_updated',
            'id' => $conversation->getId(),
            'uuid' => (string) $conversation->getUuid(),
            'title' => $conversation->getTitle(),
            'favorite' => $conversation->isFavorite(),
            'project_id' => $conversation->getProject()?->getId(),
            'archived' => $conversation->isArchived(),
        ]);
    }

    public function conversationActivity(Conversation $conversation, bool $unread): void
    {
        $owner = $conversation->getOwner();
        // the sidebar would reload on an id it does not know: a temporary conversation is not in it, nor a
        // terminal's that was not shared, of which the browser hears nothing
        if (!$owner instanceof User || $conversation->isTemporary() || $conversation->isHiddenFromWeb()) {
            return;
        }

        $this->publish($owner, [
            'type' => 'conversation_activity',
            'id' => $conversation->getId(),
            'unread' => $unread,
            'unread_total' => $this->conversationRepository->countUnreadByOwner($owner),
            'badge' => $this->notificationRepository->countAttentionByOwner($owner),
        ]);
    }

    /**
     * A turn started or ended on this conversation: the sidebar pulses it while `running`.
     */
    public function conversationTurn(Conversation $conversation, bool $running): void
    {
        $owner = $conversation->getOwner();
        if (!$owner instanceof User || $conversation->isHiddenFromWeb()) {
            return;
        }

        $this->publish($owner, [
            'type' => 'conversation_turn',
            'id' => $conversation->getId(),
            'running' => $running,
        ]);
    }

    /**
     * A scheduled run started or ended: ids and a status only, so a page that lists tasks can show it
     * without a reload. Primitives, because the stale-run reaper has no entity to hand over.
     */
    public function taskRun(User $owner, int $taskId, int $runId, string $status, ?int $conversationId): void
    {
        $this->publish($owner, [
            'type' => 'task_run',
            'task_id' => $taskId,
            'run_id' => $runId,
            'status' => $status,
            'conversation_id' => $conversationId,
        ]);
    }

    // takes primitives because the entity is already gone when this is called
    public function conversationRemoved(int $conversationId, User $owner): void
    {
        $this->publish($owner, ['type' => 'conversation_removed', 'id' => $conversationId]);
    }

    // the id only: nothing of a memory goes through the hub, the page reads it back from the API
    public function memoryThemeWritten(User $owner, int $themeId): void
    {
        $this->publish($owner, ['type' => 'memory_theme', 'id' => $themeId]);
    }

    // the inbox counter, published only when a notification was added, read or deleted
    public function notification(User $owner): void
    {
        $this->publish($owner, [
            'type' => 'notification',
            'unread' => $this->notificationRepository->countUnreadByOwner($owner),
            'badge' => $this->notificationRepository->countAttentionByOwner($owner),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function publish(User $owner, array $payload): void
    {
        $userId = (string) $owner->getId();
        if ('' === $userId) {
            return;
        }

        try {
            $this->hub->publish(new Update('user/'.$userId, json_encode($payload, \JSON_THROW_ON_ERROR), true));
        } catch (\Throwable $e) {
            $this->logger?->error('The Mercure hub refused a sidebar event.', ['owner_id' => $owner->getId(), 'event_type' => $payload['type'] ?? null, 'exception' => $e]);

            throw $e;
        }
    }
}
