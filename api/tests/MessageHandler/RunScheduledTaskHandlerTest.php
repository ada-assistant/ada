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

namespace App\Tests\MessageHandler;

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
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Mercure\UserEventPublisher;
use App\Message\RunScheduledTask;
use App\MessageHandler\RunScheduledTaskHandler;
use App\Notification\NotificationDispatcher;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\ScheduledRunScope;
use App\Schedule\ScheduledTaskRunResult;
use App\Schedule\TaskPromptComposer;
use App\Security\SecretCipher;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RunScheduledTaskHandlerTest extends TestCase
{
    private ScheduledTaskRepository&Stub $taskRepository;
    private ConversationRunner&MockObject $runner;
    private EntityManagerInterface&MockObject $em;
    private LoggerInterface&MockObject $logger;
    private NotificationDispatcher&MockObject $notificationDispatcher;
    private TranslatorInterface&Stub $translator;
    private UserEventPublisher&MockObject $userEventPublisher;
    private ConversationRepository&Stub $conversationRepository;
    private ScheduledTaskRunRepository&Stub $runRepository;
    private ChatMessageRepository&Stub $chatMessages;
    private ScheduledRunScope $scope;
    private ConfiguredTiers $tiers;

    protected function setUp(): void
    {
        $this->taskRepository = $this->createStub(ScheduledTaskRepository::class);
        $this->runner = $this->createMock(ConversationRunner::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->notificationDispatcher = $this->createMock(NotificationDispatcher::class);
        $this->translator = $this->createStub(TranslatorInterface::class);
        $this->translator->method('trans')->willReturnArgument(0);
        $this->userEventPublisher = $this->createMock(UserEventPublisher::class);
        $this->conversationRepository = $this->createStub(ConversationRepository::class);
        $this->runRepository = $this->createStub(ScheduledTaskRunRepository::class);
        $this->runRepository->method('existsForOccurrence')->willReturn(false);
        $this->chatMessages = $this->createStub(ChatMessageRepository::class);
        $this->scope = new ScheduledRunScope();
        $this->tiers = self::tiers('public');
    }

    private static function tiers(string $privacy): ConfiguredTiers
    {
        return new ConfiguredTiers(['fast' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => $privacy, 'label' => 'Fast', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true, 'inline_memory' => true, 'vision' => false]]);
    }

    private function buildHandler(): RunScheduledTaskHandler
    {
        return new RunScheduledTaskHandler(
            $this->taskRepository,
            $this->runner,
            $this->em,
            $this->logger,
            $this->notificationDispatcher,
            $this->translator,
            $this->userEventPublisher,
            $this->conversationRepository,
            $this->runRepository,
            new SecretCipher(str_repeat('k', 32), null, 'previous-key'),
            $this->chatMessages,
            $this->scope,
            new TaskPromptComposer($this->runRepository, $this->tiers),
            $this->tiers,
        );
    }

    private function makeTask(int $id, ?Conversation $conversation = null): ScheduledTask
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);

        $task = (new ScheduledTask())
            ->setOwner($owner)
            ->setTitle('My task')
            ->setPrompt('Do the thing')
            ->setCronExpression('0 8 * * *')
            ->setActive(true);

        if (null !== $conversation) {
            $task->setConversation($conversation);
        }

        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, $id);

        return $task;
    }

    private function makeConversation(): Conversation
    {
        $channel = new Conversation();
        $channel->setType(ConversationType::SCHEDULED)->setTitle('My task');
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($channel, 99);

        return $channel;
    }

    // -------------------------------------------------------------------------
    // Happy path — success
    // -------------------------------------------------------------------------

    public function testRunsTaskOnExistingConversation(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);

        $this->taskRepository->method('find')->willReturn($task);

        // One persist (ScheduledTaskRun only — conversation already exists), at least 2 flushes.
        $this->em->expects($this->once())->method('persist')
            ->with($this->isInstanceOf(ScheduledTaskRun::class));
        $this->em->expects($this->atLeast(2))->method('flush');

        $this->logger->expects($this->never())->method('warning');

        $this->runner->expects($this->once())
            ->method('runScheduledTask')
            ->with($channel, 'My task', 'Do the thing', $task->getOwner())
            ->willReturn(new ScheduledTaskRunResult(true, null));

        $this->notificationDispatcher->expects($this->once())->method('notify')
            ->with(
                $task->getOwner(),
                $this->stringContains('success'),
                $this->anything(),
                NotificationImportance::MEDIUM,
                $this->anything(),
                true,
            );

        $this->userEventPublisher->expects($this->once())->method('conversationActivity')->with($channel, true);

        ($this->buildHandler())(new RunScheduledTask(1));
    }

    public function testCreatesConversationWhenNoneExists(): void
    {
        $task = $this->makeTask(1);  // no conversation linked

        $this->taskRepository->method('find')->willReturn($task);

        $this->logger->expects($this->never())->method('warning');

        // 2 persists: ScheduledTaskRun + Conversation (lazy creation).
        $this->em->expects($this->exactly(2))->method('persist');
        $this->em->expects($this->atLeast(2))->method('flush');

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null));
        $this->notificationDispatcher->expects($this->once())->method('notify');
        $this->userEventPublisher->expects($this->once())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(1));

        // The task must now have a linked conversation.
        $this->assertNotNull($task->getConversation());
        $this->assertTrue($task->getConversation()->isScheduled());
        $this->assertSame('My task', $task->getConversation()->getTitle());
    }

    public function testNewConversationHasScheduledTypeAndTaskTitle(): void
    {
        $task = $this->makeTask(1);  // no conversation linked
        $this->taskRepository->method('find')->willReturn($task);
        $this->em->expects($this->exactly(2))->method('persist');
        $this->em->expects($this->atLeast(2))->method('flush');
        $this->logger->expects($this->never())->method('warning');

        $createdChannel = null;
        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturnCallback(static function (Conversation $channel) use (&$createdChannel): ScheduledTaskRunResult {
                $createdChannel = $channel;

                return new ScheduledTaskRunResult(true, null);
            });

        $this->notificationDispatcher->expects($this->once())->method('notify');
        $this->userEventPublisher->expects($this->once())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(1));

        $this->assertNotNull($createdChannel);
        $this->assertTrue($createdChannel->isScheduled());
        $this->assertSame('My task', $createdChannel->getTitle());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCreatesConversationWithTaskTier(): void
    {
        $task = $this->makeTask(1);  // no conversation linked
        $task->setModel('medium');
        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1));

        $this->assertSame('medium', $task->getConversation()?->getModel());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSyncsTierOnExistingConversationWhenTaskTierChanges(): void
    {
        $channel = $this->makeConversation(); // entity default: null (resolves to the default tier)
        $task = $this->makeTask(1, $channel);
        $task->setModel('medium');

        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1));

        $this->assertSame('medium', $channel->getModel());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResyncingTaskConfigOnAReusedChannelDoesNotMarkActivity(): void
    {
        // title/model/reasoning resync is config, not content the user reads — resolveTaskConversation()
        // must not move lastActivityAt. The real markActivity() call lives inside
        // ConversationRunner::runScheduledTask(), mocked out here and never invoked.
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $task->setTitle('Renamed task')->setModel('medium')->setReasoning('deep');

        $before = $channel->getLastActivityAt();

        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1));

        $this->assertSame('Renamed task', $channel->getTitle());
        $this->assertSame('medium', $channel->getModel());
        $this->assertSame('deep', $channel->getReasoning());
        $this->assertSame($before, $channel->getLastActivityAt());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotificationUrlPointsToTheRunPageInTheSpa(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null, 'output', 123));

        // a path inside the SPA: the inbox stores it, the dispatcher makes it absolute for the e-mail
        $this->notificationDispatcher->expects($this->once())->method('notify')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                '/scheduled-tasks/1/runs/55',
                true,
                NotificationKind::TASK_RESULT,
                $channel,
            );

        ($this->buildHandler())(new RunScheduledTask(1));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARunPointsAtTheBubbleItWrote(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $run = $this->claimRunsAs(55);
        $answer = new ChatMessage();
        $this->em->method('getReference')->willReturnCallback(static fn (string $class, mixed $id): ?ChatMessage => ChatMessage::class === $class && 123 === $id ? $answer : null);

        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(true, null, 'output', 123));

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame($answer, $run()->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFailedRunPointsAtTheErrorRowItLeftBehind(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $run = $this->claimRunsAs(55);
        $error = (new ChatMessage())->setError(true);
        $this->chatMessages->method('findLatestErrorSince')->willReturn($error);

        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(false, 'boom'));

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame($error, $run()->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARunThatWroteNothingPointsAtNoMessage(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $run = $this->claimRunsAs(55);

        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertNull($run()->getMessage());
    }

    /**
     * Gives the persisted run an id, as the database would, and hands the run back.
     *
     * @return \Closure(): ScheduledTaskRun
     */
    private function claimRunsAs(int $id): \Closure
    {
        $holder = new \stdClass();
        $holder->run = null;
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use ($holder, $id): void {
            if ($entity instanceof ScheduledTaskRun) {
                (new \ReflectionProperty(ScheduledTaskRun::class, 'id'))->setValue($entity, $id);
                $holder->run = $entity;
            }
        });

        return static fn (): ScheduledTaskRun => $holder->run ?? throw new \LogicException('No run was persisted.');
    }

    // -------------------------------------------------------------------------
    // Failure path
    // -------------------------------------------------------------------------

    #[AllowMockObjectsWithoutExpectations]
    public function testRunnerReturnsFailureRecordsFailureRunAndNotifiesHigh(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);

        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(false, 'Token quota exceeded.'));

        // Notification must be HIGH importance on failure.
        $this->notificationDispatcher->expects($this->once())->method('notify')
            ->with(
                $task->getOwner(),
                $this->stringContains('failure'),
                $this->anything(),
                NotificationImportance::HIGH,
                $this->anything(),
                true,
            );

        ($this->buildHandler())(new RunScheduledTask(1));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRunnerThrowsRecordsFailureAndDoesNotRethrow(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);

        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willThrowException(new \RuntimeException('DB exploded'));

        // The error must be logged.
        $this->logger->expects($this->once())->method('error');

        // The exception must NOT be re-thrown (no retry expected).
        // Notification is HIGH for failure.
        $this->notificationDispatcher->expects($this->once())->method('notify')
            ->with(
                $task->getOwner(),
                $this->stringContains('failure'),
                $this->anything(),
                NotificationImportance::HIGH,
                $this->anything(),
                true,
            );

        // Must not throw.
        ($this->buildHandler())(new RunScheduledTask(1));
    }

    // -------------------------------------------------------------------------
    // Early returns (no crash, just warnings)
    // -------------------------------------------------------------------------

    public function testUnknownTaskIdLogsWarningAndReturns(): void
    {
        $this->taskRepository->method('find')->willReturn(null);

        $this->em->expects($this->never())->method('persist');
        $this->logger->expects($this->once())->method('warning');
        $this->runner->expects($this->never())->method('runScheduledTask');
        $this->notificationDispatcher->expects($this->never())->method('notify');
        $this->userEventPublisher->expects($this->never())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(999));
    }

    public function testTaskWithoutOwnerLogsWarningAndReturns(): void
    {
        $task = new ScheduledTask();
        $task->setTitle('Orphan')->setPrompt('p');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 5);

        $this->taskRepository->method('find')->willReturn($task);

        $this->em->expects($this->never())->method('persist');
        $this->logger->expects($this->once())->method('warning');
        $this->runner->expects($this->never())->method('runScheduledTask');
        $this->notificationDispatcher->expects($this->never())->method('notify');
        $this->userEventPublisher->expects($this->never())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(5));
    }

    public function testATaskOfABlockedAccountDoesNotRun(): void
    {
        $task = $this->makeTask(5);
        $task->getOwner()?->setIsBlocked(true);
        $this->taskRepository->method('find')->willReturn($task);

        $this->em->expects($this->never())->method('persist');
        $this->logger->expects($this->once())->method('info');
        $this->userEventPublisher->expects($this->never())->method('conversationActivity');
        $this->runner->expects($this->never())->method('runScheduledTask');
        $this->notificationDispatcher->expects($this->never())->method('notify');

        ($this->buildHandler())(new RunScheduledTask(5));
    }

    // -------------------------------------------------------------------------
    // Occurrence deduplication (scheduledFor) — a re-delivery of the
    // same job must not re-execute the AI call.
    // -------------------------------------------------------------------------

    public function testDuplicateDeliveryOfClaimedOccurrenceIsSkipped(): void
    {
        $task = $this->makeTask(1, $this->makeConversation());
        $this->taskRepository->method('find')->willReturn($task);

        $this->runRepository = $this->createStub(ScheduledTaskRunRepository::class);
        $this->runRepository->method('existsForOccurrence')->willReturn(true);

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('duplicate delivery'));
        $this->runner->expects($this->never())->method('runScheduledTask');
        $this->notificationDispatcher->expects($this->never())->method('notify');
        $this->userEventPublisher->expects($this->never())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(1, new \DateTimeImmutable('2026-07-21T08:00:00')));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testManualRunNoScheduledForIsNeverDeduplicated(): void
    {
        $task = $this->makeTask(1, $this->makeConversation());
        $this->taskRepository->method('find')->willReturn($task);

        // even if some occurrence happens to be already claimed, a manual "run now" (no
        // scheduledFor) must still execute — existsForOccurrence must not even be consulted.
        $this->runRepository = $this->createMock(ScheduledTaskRunRepository::class);
        $this->runRepository->expects($this->never())->method('existsForOccurrence');

        $this->runner->expects($this->once())->method('runScheduledTask')
            ->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testConcurrentClaimRaceIsCaughtAndSkipped(): void
    {
        $task = $this->makeTask(1, $this->makeConversation());
        $this->taskRepository->method('find')->willReturn($task);

        // Exception::getMessage()/getCode() are final — can't be stubbed, so build a real one.
        $driverException = new class('Duplicate entry') extends \Exception implements \Doctrine\DBAL\Driver\Exception {
            public function getSQLState(): string
            {
                return '23000';
            }
        };

        // another delivery of the same occurrence wins the race between our existsForOccurrence
        // check and our own flush — the unique constraint is the hard backstop.
        $this->em->method('flush')->willThrowException(
            new UniqueConstraintViolationException($driverException, null),
        );

        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('lost the race'));
        $this->runner->expects($this->never())->method('runScheduledTask');
        $this->notificationDispatcher->expects($this->never())->method('notify');

        ($this->buildHandler())(new RunScheduledTask(1, new \DateTimeImmutable('2026-07-21T08:00:00')));
    }

    public function testATriggeredRunHandsItsPayloadToThePromptAndKeepsItOnTheRun(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);

        $run = null;
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use (&$run): void {
            $run = $entity instanceof ScheduledTaskRun ? $entity : $run;
        });

        $this->runner->expects($this->once())
            ->method('runScheduledTask')
            ->with($channel, 'My task', "Do the thing\n\n<trigger_data source=\"webhook\">\n{\"build\":\"ok\"}\n</trigger_data>", $task->getOwner())
            ->willReturn(new ScheduledTaskRunResult(true, null));

        $cipher = new SecretCipher(str_repeat('k', 32));
        ($this->buildHandler())(new RunScheduledTask(1, new \DateTimeImmutable('2026-12-10T09:00:00'), TaskTrigger::WEBHOOK, $cipher->encrypt('{"build":"ok"}')));

        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        self::assertSame(TaskTrigger::WEBHOOK, $run->getTriggerType());
        self::assertSame('{"build":"ok"}', $run->getTriggerPayload());
    }

    public function testAPayloadEncryptedWithAPreviousKeyIsStillRead(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);

        $this->runner->expects($this->once())
            ->method('runScheduledTask')
            ->with($channel, 'My task', "Do the thing\n\n<trigger_data source=\"webhook\">\n{\"build\":\"ok\"}\n</trigger_data>", $task->getOwner())
            ->willReturn(new ScheduledTaskRunResult(true, null));

        // a job queued before a rotation carries the key of its time
        $queued = (new SecretCipher('previous-key'))->encrypt('{"build":"ok"}');
        ($this->buildHandler())(new RunScheduledTask(1, new \DateTimeImmutable('2026-12-10T09:00:00'), TaskTrigger::WEBHOOK, $queued));
    }

    public function testAPayloadThatCannotBeReadDoesNotStopTheRun(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);

        $this->logger->expects($this->once())->method('warning');
        $this->runner->expects($this->once())
            ->method('runScheduledTask')
            ->with($channel, 'My task', 'Do the thing', $task->getOwner())
            ->willReturn(new ScheduledTaskRunResult(true, null));

        ($this->buildHandler())(new RunScheduledTask(1, null, TaskTrigger::WEBHOOK, 'not a ciphertext'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASilentRunIsAFinishedRunWithItsReasonAndNothingElse(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel)->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT);
        $this->taskRepository->method('find')->willReturn($task);
        $run = $this->claimRunsAs(55);
        $steps = [['tool' => 'web_fetch', 'detail' => null, 'started_at' => '2026-12-20T08:00:00+00:00', 'ended_at' => '2026-12-20T08:00:01+00:00', 'ok' => true]];

        $this->runner->method('runScheduledTask')->willReturn(ScheduledTaskRunResult::silent('Price unchanged at 449 €', $steps));

        // a quiet run: no notification, no unread dot, no bubble
        $this->notificationDispatcher->expects($this->never())->method('notify');
        $this->userEventPublisher->expects($this->never())->method('conversationActivity');

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame(ScheduledTaskRunStatus::SILENT, $run()->getStatus());
        self::assertSame('Price unchanged at 449 €', $run()->getOutput());
        self::assertSame($steps, $run()->getSteps());
        self::assertNull($run()->getMessage());
        self::assertNotNull($run()->getFinishedAt());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTheRunRecordsThePrivacyOfTheTierThatRanIt(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $run = $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(true, null, 'out'));

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame(PrivacyLevel::PUBLIC, $run()->getPrivacy());
    }

    /**
     * @return iterable<string, array{ScheduledTaskRunResult}>
     */
    public static function everyOutcome(): iterable
    {
        yield 'a delivered result' => [new ScheduledTaskRunResult(true, null, 'out')];
        yield 'a silent run' => [ScheduledTaskRunResult::silent('quiet', [])];
        yield 'a failure' => [new ScheduledTaskRunResult(false, 'boom')];
    }

    #[DataProvider('everyOutcome')]
    #[AllowMockObjectsWithoutExpectations]
    public function testTheNotebookIsKeptWhateverTheOutcome(ScheduledTaskRunResult $outcome): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel)->setRemember(true);
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturnCallback(function () use ($outcome): ScheduledTaskRunResult {
            $this->scope->saveNote('last price: 449');

            return $outcome;
        });

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame('last price: 449', $task->getNote());
        self::assertSame(PrivacyLevel::PUBLIC, $task->getNotePrivacy());
        self::assertNotNull($task->getNoteUpdatedAt());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTheNotebookIsKeptEvenWhenTheRunnerThrows(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel)->setRemember(true);
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturnCallback(function (): never {
            $this->scope->saveNote('seen before the crash');

            throw new \RuntimeException('boom');
        });

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame('seen before the crash', $task->getNote());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnEmptyNotebookClearsIt(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel)->setRemember(true)->saveNote('old', PrivacyLevel::PUBLIC, new \DateTimeImmutable());
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturnCallback(function (): ScheduledTaskRunResult {
            $this->scope->saveNote('');

            return new ScheduledTaskRunResult(true, null, 'out');
        });

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertNull($task->getNote());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARunThatDidNotTouchTheNotebookLeavesItAlone(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel)->setRemember(true)->saveNote('kept', PrivacyLevel::PUBLIC, new \DateTimeImmutable());
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(true, null, 'out'));

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame('kept', $task->getNote());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTheScopeOfOneRunNeverLeaksIntoTheNextOneOfTheSameWorker(): void
    {
        $channel = $this->makeConversation();
        $first = $this->makeTask(1, $channel)->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT)->setRemember(true);
        $second = $this->makeTask(2, $channel);
        $this->taskRepository->method('find')->willReturnOnConsecutiveCalls($first, $second);
        $this->claimRunsAs(55);
        $calls = 0;
        $this->runner->method('runScheduledTask')->willReturnCallback(function () use (&$calls): ScheduledTaskRunResult {
            if (1 === ++$calls) {
                $this->scope->staySilent('quiet');
                $this->scope->saveNote('first task note');
            } else {
                self::assertNull($this->scope->silentReason());
                self::assertNull($this->scope->note());
                self::assertFalse($this->scope->allowsSilence());
            }

            return new ScheduledTaskRunResult(true, null, 'out');
        });

        $handler = $this->buildHandler();
        $handler(new RunScheduledTask(1));
        $handler(new RunScheduledTask(2));

        self::assertNull($second->getNote());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARunIsAnnouncedWhenItStartsAndWhenItEnds(): void
    {
        $channel = $this->makeConversation();
        $task = $this->makeTask(1, $channel);
        $this->taskRepository->method('find')->willReturn($task);
        $this->claimRunsAs(55);
        $this->runner->method('runScheduledTask')->willReturn(new ScheduledTaskRunResult(false, 'boom'));

        $announced = [];
        $this->userEventPublisher->method('taskRun')->willReturnCallback(static function (User $owner, int $taskId, int $runId, string $status, ?int $conversationId) use (&$announced): void {
            $announced[] = [$taskId, $runId, $status, $conversationId];
        });

        ($this->buildHandler())(new RunScheduledTask(1));

        self::assertSame([[1, 55, 'running', $channel->getId()], [1, 55, 'failure', $channel->getId()]], $announced);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testADuplicateDeliveryAnnouncesNothing(): void
    {
        $task = $this->makeTask(1, $this->makeConversation());
        $this->taskRepository->method('find')->willReturn($task);
        $runs = $this->createStub(ScheduledTaskRunRepository::class);
        $runs->method('existsForOccurrence')->willReturn(true);
        $this->runRepository = $runs;

        $this->userEventPublisher->expects($this->never())->method('taskRun');

        ($this->buildHandler())(new RunScheduledTask(1, new \DateTimeImmutable('2026-12-10T09:00:00')));
    }
}
