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
use App\Message\UserMessage;
use App\Messenger\RejectRedeliveredChatTurnMiddleware;
use App\Repository\ChatDeliveryRepository;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
#[ResetDatabase]
final class RejectRedeliveredChatTurnMiddlewareTest extends KernelTestCase
{
    private RejectRedeliveredChatTurnMiddleware $middleware;

    protected function setUp(): void
    {
        // the claim lives in the database, which is what every worker shares
        $this->middleware = new RejectRedeliveredChatTurnMiddleware(
            self::getContainer()->get(ChatDeliveryRepository::class),
            new NullLogger(),
        );
    }

    public function testTheFirstDeliveryIsHandled(): void
    {
        $this->pass($this->middleware, $this->received('job-1'), true);
    }

    public function testTheSameDeliveryIsNotHandledTwice(): void
    {
        $this->pass($this->middleware, $this->received('job-1'), true);

        // the transport handed the message out again once its redelivery timeout elapsed
        $this->pass($this->middleware, $this->received('job-1'), false);
    }

    /**
     * "Retry" and "Regenerate" re-dispatch the very same user message on purpose — each is a new
     * job, so keying on the delivery must let them through.
     */
    public function testAReDispatchOfTheSameMessageIsANewDelivery(): void
    {
        $this->pass($this->middleware, $this->received('job-1'), true);
        $this->pass($this->middleware, $this->received('job-2'), true);
    }

    /**
     * The middleware also runs on dispatch, before the message reaches a transport. Claiming
     * there would mark the job the worker has not seen yet, and every turn would look like a
     * duplicate.
     */
    public function testDispatchIsNeverClaimed(): void
    {
        $dispatched = new Envelope(new UserMessage('Hello', 1, 7));

        $this->pass($this->middleware, $dispatched, true);

        // the worker still gets to run it
        $this->pass($this->middleware, $this->received('job-1'), true);
    }

    public function testADeliveryWithoutATransportIdIsHandled(): void
    {
        // in-memory/sync transports carry no TransportMessageIdStamp: nothing to deduplicate on
        $envelope = new Envelope(new UserMessage('Hello', 1, 7), [new ReceivedStamp('chat')]);

        $this->pass($this->middleware, $envelope, true);
        $this->pass($this->middleware, $envelope, true);
    }

    /**
     * A re-delivery after a worker crash is the recovery mechanism for a background job and must
     * keep working — the guard is deliberately chat-only.
     */
    public function testOtherMessagesAreNeverBlocked(): void
    {
        $envelope = new Envelope(new GenerateConversationTitle(1), [
            new ReceivedStamp('background'),
            new TransportMessageIdStamp('job-1'),
        ]);

        $this->pass($this->middleware, $envelope, true);
        $this->pass($this->middleware, $envelope, true);
    }

    private function received(string $deliveryId): Envelope
    {
        return new Envelope(new UserMessage('Hello', 1, 7), [
            new ReceivedStamp('chat'),
            new TransportMessageIdStamp($deliveryId),
        ]);
    }

    public function testADatabaseThatCannotAnswerStopsTheTurn(): void
    {
        $repository = $this->createMock(ChatDeliveryRepository::class);
        $repository->method('claim')->willThrowException(new \RuntimeException('database gone away'));
        $middleware = new RejectRedeliveredChatTurnMiddleware($repository, new NullLogger());

        $this->expectException(\RuntimeException::class);

        $this->pass($middleware, $this->received('job-1'), false);
    }

    private function pass(RejectRedeliveredChatTurnMiddleware $middleware, Envelope $envelope, bool $expectNext): void
    {
        $next = new class implements MiddlewareInterface {
            public bool $reached = false;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->reached = true;

                return $envelope;
            }
        };

        $middleware->handle($envelope, new StackMiddleware([$middleware, $next]));

        self::assertSame($expectNext, $next->reached);
    }
}
