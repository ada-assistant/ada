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

use App\Ai\ConversationRunner;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\ScheduledTaskRun;
use App\Entity\User;
use App\Enum\ConversationType;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Enum\PrivacyLevel;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TierSurface;
use App\Mercure\UserEventPublisher;
use App\Message\RunScheduledTask;
use App\Notification\NotificationDispatcher;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\ScheduledRunScope;
use App\Schedule\TaskPromptComposer;
use App\Security\SecretCipher;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

// routed to the `chat` transport with max_retries:0 on purpose: advance() runs before dispatch,
// so a retry would re-fire the AI call and its side effects non-idempotently. The scheduledFor
// guard below covers the other re-execution path: a re-delivery of the same job (the
// transport's redelivery timeout exceeded, independent of max_retries).
#[AsMessageHandler]
final readonly class RunScheduledTaskHandler
{
    public function __construct(
        private ScheduledTaskRepository $taskRepository,
        private ConversationRunner $runner,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private NotificationDispatcher $notificationDispatcher,
        private TranslatorInterface $translator,
        private UserEventPublisher $userEventPublisher,
        private ConversationRepository $conversationRepository,
        private ScheduledTaskRunRepository $runRepository,
        private SecretCipher $cipher,
        private ChatMessageRepository $chatMessages,
        private ScheduledRunScope $scope,
        private TaskPromptComposer $prompts,
        private ConfiguredTiers $tiers,
    ) {
    }

    public function __invoke(RunScheduledTask $message): void
    {
        $task = $this->taskRepository->find($message->taskId);
        if (null === $task) {
            $this->logger->warning('RunScheduledTask: task not found; may have been deleted.', [
                'task_id' => $message->taskId,
            ]);

            return;
        }

        $owner = $task->getOwner();
        if (null === $owner) {
            $this->logger->warning('RunScheduledTask: task has no owner.', ['task_id' => $task->getId()]);

            return;
        }

        // a run queued before the account was blocked, or asked through a webhook URL its owner still knows
        if ($owner->isBlocked()) {
            $this->logger->info('RunScheduledTask: the owner is blocked; skipping.', ['task_id' => $task->getId(), 'owner_id' => $owner->getId()]);

            return;
        }

        // a scheduled occurrence (not a manual "run now") already claimed by a prior delivery of
        // the same job — the transport re-delivers when a run outlives the transport's redelivery timeout; without
        // this guard the AI turn (and its side effects) would re-execute
        if (null !== $message->scheduledFor && $this->runRepository->existsForOccurrence($task, $message->scheduledFor)) {
            $this->logger->info('RunScheduledTask: duplicate delivery for an already-claimed occurrence; skipping.', [
                'task_id' => $task->getId(),
                'scheduled_for' => $message->scheduledFor->format(\DATE_ATOM),
            ]);

            return;
        }

        $payload = $this->payloadOf($message);
        $this->scope->begin($task);

        // persist RUNNING before the AI call so a worker crash leaves a visible trace
        $run = (new ScheduledTaskRun())
            ->setTask($task)
            ->setStatus(ScheduledTaskRunStatus::RUNNING)
            ->setScheduledFor($message->scheduledFor)
            ->setTriggerType($message->trigger)
            ->setTriggerPayload($payload)
            ->setPrivacy($this->tiers->resolve($task->getModel(), TierSurface::WEB)->privacy);

        $this->entityManager->persist($run);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // rare race: another delivery of the same occurrence claimed it between the check
            // above and this flush (e.g. a scaled-up worker) — back off, it's already running.
            // Doctrine closes (and detaches) the EntityManager on a failed flush; nothing else
            // in this invocation touches it afterwards.
            $this->logger->info('RunScheduledTask: lost the race to claim this occurrence; skipping.', [
                'task_id' => $task->getId(),
                'scheduled_for' => $message->scheduledFor?->format(\DATE_ATOM),
            ]);

            return;
        }

        try {
            $channel = $this->resolveTaskConversation($task, $owner);
            $run->setConversation($channel);

            // pages listing the task now show it running, and can follow its conversation
            $this->entityManager->flush();
            $this->userEventPublisher->taskRun($owner, (int) $task->getId(), (int) $run->getId(), ScheduledTaskRunStatus::RUNNING->value, $channel->getId());

            $result = $this->runner->runScheduledTask(
                $channel,
                $task->getTitle() ?? '',
                $this->prompts->compose($task, $message->trigger, $payload),
                $owner,
            );

            $run->setOutput($result->output);

            $now = new \DateTimeImmutable();
            if ($result->silent) {
                $run->markSilent($now, (string) $result->output)->setSteps($result->steps);
            } elseif ($result->success) {
                $run->markSuccess($now);
                if (null !== $result->assistantMessageId) {
                    $run->setMessage($this->entityManager->getReference(ChatMessage::class, $result->assistantMessageId));
                }
            } else {
                $run->markFailure($now, $result->errorMessage);
                // the failure left an error row (the streamer, the quota check or the runner wrote it): the run points at it
                $run->setMessage($this->chatMessages->findLatestErrorSince($channel, $run->getStartedAt()));
            }

            $this->logger->info('A scheduled task run ended.', ['task_id' => $task->getId(), 'conversation_id' => $channel->getId(), 'success' => $result->success]);
        } catch (\Throwable $e) {
            $run->markFailure(new \DateTimeImmutable(), $e->getMessage());
            $this->logger->error('RunScheduledTask: unexpected error during execution.', [
                'task_id' => $task->getId(),
                'exception' => $e,
            ]);
        } finally {
            $this->keepNote($task, $run);
            $this->entityManager->flush();
        }

        $conversation = $run->getConversation();
        $this->userEventPublisher->taskRun($owner, (int) $task->getId(), (int) $run->getId(), $run->getStatus()->value, $conversation?->getId());
        $url = '/scheduled-tasks/'.$task->getId().'/runs/'.$run->getId();

        // a quiet run is a line of the history and nothing else: no unread dot, no notification
        if (ScheduledTaskRunStatus::SILENT === $run->getStatus()) {
            return;
        }

        // success and failure both persist an assistant reply (markActivity()-ed in
        // ConversationRunner::runScheduledTask()/scheduledTaskFailure()), so both count as new
        // activity — reveal the sidebar dot and refresh the app badge while the app stays open
        // elsewhere
        if (null !== $conversation) {
            $this->userEventPublisher->conversationActivity($conversation, true);
        }

        // notifications leave the worker, so every string is translated for the owner explicitly
        $locale = $owner->getLocale();
        $unknownTitle = $this->translator->trans('conversation.unknown_task_title', locale: $locale);

        if (ScheduledTaskRunStatus::SUCCESS === $run->getStatus()) {
            $this->notificationDispatcher->notify(
                user: $owner,
                subject: $this->translator->trans('notification.scheduled_task.success.subject', ['title' => $task->getTitle() ?? $unknownTitle], locale: $locale),
                content: $this->translator->trans('notification.scheduled_task.success.content', locale: $locale),
                importance: NotificationImportance::MEDIUM,
                url: $url,
                emailEligible: true,
                kind: NotificationKind::TASK_RESULT,
                conversation: $conversation,
            );
        } else {
            $this->notificationDispatcher->notify(
                user: $owner,
                subject: $this->translator->trans('notification.scheduled_task.failure.subject', ['title' => $task->getTitle() ?? $unknownTitle], locale: $locale),
                content: $this->translator->trans('notification.scheduled_task.failure.content', locale: $locale),
                importance: NotificationImportance::HIGH,
                url: $url,
                emailEligible: true,
                kind: NotificationKind::TASK_FAILURE,
                conversation: $conversation,
            );
        }
    }

    /**
     * What the run wrote in the task's notebook is kept whatever its outcome: a watch that stayed
     * silent must still remember the last value it saw.
     */
    private function keepNote(ScheduledTask $task, ScheduledTaskRun $run): void
    {
        $note = $this->scope->note();
        if (null === $note) {
            return;
        }

        if ('' === $note) {
            $task->clearNote();

            return;
        }

        $task->saveNote($note, $run->getPrivacy() ?? PrivacyLevel::PRIVATE, new \DateTimeImmutable());
    }

    private function payloadOf(RunScheduledTask $message): ?string
    {
        if (null === $message->payload) {
            return null;
        }

        try {
            return $this->cipher->decrypt($message->payload);
        } catch (\Throwable $e) {
            // a key rotated while the job waited: the run still happens, without what set it off
            $this->logger->warning('RunScheduledTask: the trigger payload could not be read.', ['task_id' => $message->taskId, 'exception' => $e]);

            return null;
        }
    }

    private function resolveTaskConversation(ScheduledTask $task, User $owner): Conversation
    {
        $conversation = $task->getConversation();

        if (null !== $conversation) {
            // config resync, not activity: none of the three fields below touch $lastActivityAt,
            // so a title/model/reasoning drift on the task cannot mark the reused channel unread
            if ($conversation->getTitle() !== $task->getTitle()) {
                $conversation->setTitle($task->getTitle());
            }
            // sync so a tier change on the task takes effect on the next run, not just new tasks
            if ($conversation->getModel() !== $task->getModel()) {
                $conversation->setModel($task->getModel());
            }
            // same for the reasoning toggle: the streamer only ever reads the Conversation
            if ($conversation->getReasoning() !== $task->getReasoning()) {
                $conversation->setReasoning($task->getReasoning());
            }

            return $conversation;
        }

        $conversation = (new Conversation())
            ->setOwner($owner)
            ->setType(ConversationType::SCHEDULED)
            ->setModel($task->getModel())
            ->setReasoning($task->getReasoning())
            ->setTitle($task->getTitle() ?? $this->translator->trans('conversation.scheduled_task_default_title', locale: $owner->getLocale()));

        $this->entityManager->persist($conversation);
        $task->setConversation($conversation);
        // runner needs a persisted conversation (non-null getId()) before the AI call
        $this->entityManager->flush();

        // brand new, no reply yet — starts "read"; persistReadMark() bypasses the ORM flush
        // cycle on purpose (see its docblock). The *reuse* branch above deliberately skips this:
        // each run should be free to flip an existing scheduled conversation back to unread.
        $conversation->markRead();
        $this->conversationRepository->persistReadMark($conversation);

        $this->logger->info('Created scheduled-task conversation.', [
            'task_id' => $task->getId(),
            'conversation_id' => $conversation->getId(),
        ]);

        return $conversation;
    }
}
