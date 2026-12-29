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

namespace App\Tests\Messenger;

use App\Message\GenerateConversationTitle;
use App\Message\RunScheduledTask;
use App\Message\UserMessage;
use App\Messenger\ChatTurnBusyStamp;
use App\Messenger\ChatTurnLock;
use App\Messenger\ChatTurnLockMiddleware;
use App\Repository\ConversationRepository;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
#[ResetDatabase]
final class ChatTurnLockMiddlewareTest extends KernelTestCase
{
    /** @var list<Envelope> */
    private array $requeued = [];

    /** @var array{0: int|null, 1: int|null} */
    private array $binding = [null, null];

    protected function setUp(): void
    {
        $this->requeued = [];
        $this->binding = [null, null];
    }

    public function testAFreeConversationRunsAndReleasesItsLock(): void
    {
        $worker = $this->worker();

        self::assertTrue($this->pass($worker, $this->received(1)));
        self::assertSame([], $this->requeued);

        // released: another worker can take the conversation now
        self::assertTrue($this->pass($this->worker(), $this->received(1)));
    }

    public function testABusyConversationGoesBackToTheQueueWithADelay(): void
    {
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.conversation.1']);

        self::assertFalse($this->pass($this->worker(), $this->received(1)));

        self::assertCount(1, $this->requeued);
        $copy = $this->requeued[0];
        self::assertEquals(new UserMessage('Hello', 1, 7), $copy->getMessage());
        self::assertSame(1000, $copy->last(DelayStamp::class)?->getDelay());
        self::assertSame(1, $copy->last(ChatTurnBusyStamp::class)?->attempt);
        // a new job: no stamp of the delivery that was refused travels with it
        self::assertNull($copy->last(ReceivedStamp::class));
        self::assertNull($copy->last(TransportMessageIdStamp::class));
        // in the queue it came from: a terminal turn does not hop into the common one
        self::assertSame([$this->received(1)->last(ReceivedStamp::class)?->getTransportName()], $copy->last(TransportNamesStamp::class)?->getTransportNames());
    }

    public function testABusyTurnRetriedFromTheFailedQueueIsRoutedAgain(): void
    {
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.conversation.1']);

        $retried = new Envelope(new UserMessage('Hello', 1, 7), [new ReceivedStamp('failed'), new TransportMessageIdStamp('job-1')]);
        self::assertFalse($this->pass($this->worker(), $retried));

        self::assertNull($this->requeued[0]->last(TransportNamesStamp::class), 'never put back among the failed ones');
    }

    public function testTheDelayDoublesUpToThirtySeconds(): void
    {
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.conversation.1']);

        $delays = [];
        foreach ([0, 1, 2, 3, 4, 5, 9] as $attempt) {
            $this->forgetRequeued();
            $this->pass($this->worker(), $this->received(1, $attempt));
            $delays[] = $this->lastRequeuedDelay();
        }

        self::assertSame([1000, 2000, 4000, 8000, 16000, 30000, 30000], $delays);
    }

    public function testTheLockIsReleasedWhenTheTurnThrows(): void
    {
        $worker = $this->worker();

        try {
            $worker['middleware']->handle($this->received(1), new StackMiddleware([$worker['middleware'], new class implements MiddlewareInterface {
                public function handle(Envelope $envelope, StackInterface $stack): Envelope
                {
                    throw new \RuntimeException('the turn failed');
                }
            }]));
            self::fail('The exception must propagate.');
        } catch (\RuntimeException) {
        }

        self::assertTrue($this->pass($this->worker(), $this->received(1)));
    }

    public function testADeviceSessionRunsOneTurnAtATime(): void
    {
        // two conversations of one CLI session: the keys of the conversations differ, the session's does not
        $this->binding = [3, 9];
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.conversation.1', 'chat-turn.device-session.9']);

        self::assertFalse($this->pass($this->worker(), $this->received(2)));
        self::assertCount(1, $this->requeued);
    }

    public function testADeviceWithoutASessionIsSerializedPerDevice(): void
    {
        $this->binding = [3, null];
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.device.3']);

        self::assertFalse($this->pass($this->worker(), $this->received(2)));
    }

    public function testAScheduledTaskIsLockedPerTask(): void
    {
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.task.5']);

        $busy = new Envelope(new RunScheduledTask(5), [new ReceivedStamp('chat'), new TransportMessageIdStamp('job-9')]);
        self::assertFalse($this->pass($this->worker(), $busy));
        self::assertCount(1, $this->requeued);

        $other = new Envelope(new RunScheduledTask(6), [new ReceivedStamp('chat'), new TransportMessageIdStamp('job-10')]);
        self::assertTrue($this->pass($this->worker(), $other));
    }

    public function testNothingIsLockedOnDispatchOrForOtherMessages(): void
    {
        $holder = $this->worker();
        $holder['lock']->acquire(['chat-turn.conversation.1']);

        // no ReceivedStamp: the message is only being sent
        self::assertTrue($this->pass($this->worker(), new Envelope(new UserMessage('Hello', 1, 7))));
        self::assertTrue($this->pass($this->worker(), new Envelope(new GenerateConversationTitle(1), [new ReceivedStamp('background')])));
        self::assertSame([], $this->requeued);
    }

    private function forgetRequeued(): void
    {
        $this->requeued = [];
    }

    private function lastRequeuedDelay(): ?int
    {
        return array_last($this->requeued)?->last(DelayStamp::class)?->getDelay();
    }

    /**
     * @return array{middleware: ChatTurnLockMiddleware, lock: ChatTurnLock}
     */
    private function worker(): array
    {
        $factory = self::getContainer()->get('app.chat_turn_lock_factory');
        self::assertInstanceOf(LockFactory::class, $factory);
        $lock = new ChatTurnLock($factory, new NullLogger());

        $conversations = $this->createStub(ConversationRepository::class);
        $conversations->method('findDeviceBinding')->willReturnCallback(fn (): array => $this->binding);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (Envelope $envelope): Envelope {
            $this->requeued[] = $envelope;

            return $envelope;
        });

        return ['middleware' => new ChatTurnLockMiddleware($lock, $conversations, $bus, new NullLogger()), 'lock' => $lock];
    }

    /**
     * @param array{middleware: ChatTurnLockMiddleware, lock: ChatTurnLock} $worker
     *
     * @return bool whether the turn ran
     */
    private function pass(array $worker, Envelope $envelope): bool
    {
        $next = new class implements MiddlewareInterface {
            public bool $reached = false;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->reached = true;

                return $envelope;
            }
        };

        $worker['middleware']->handle($envelope, new StackMiddleware([$worker['middleware'], $next]));

        return $next->reached;
    }

    private function received(int $conversationId, int $busyAttempt = 0): Envelope
    {
        $stamps = [new ReceivedStamp('chat'), new TransportMessageIdStamp('job-'.$conversationId)];
        if ($busyAttempt > 0) {
            $stamps[] = new ChatTurnBusyStamp($busyAttempt);
        }

        return new Envelope(new UserMessage('Hello', $conversationId, 7), $stamps);
    }
}
