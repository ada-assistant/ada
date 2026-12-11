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

namespace App\Tests\Tool\Schedule;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Repository\ScheduledTaskRepository;
use App\Tool\Schedule\ScheduleDeleteTool;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ScheduleDeleteToolTest extends TestCase
{
    private User $owner;
    private ConversationContext $context;

    protected function setUp(): void
    {
        $this->owner = new User();
        $conversation = new Conversation();
        $conversation->setOwner($this->owner);

        $this->context = new ConversationContext();
        $this->context->set($conversation);
    }

    private function buildTool(?ScheduledTask $task = null, bool $expectRemove = false): ScheduleDeleteTool
    {
        $repo = $this->createStub(ScheduledTaskRepository::class);
        $repo->method('findOneByIdAndOwner')->willReturn($task);

        if ($expectRemove) {
            $em = $this->createMock(EntityManagerInterface::class);
            $em->expects($this->once())->method('remove')->with($task);
            $em->expects($this->once())->method('flush');
        } else {
            $em = $this->createStub(EntityManagerInterface::class);
        }

        return new ScheduleDeleteTool($this->context, $repo, $em);
    }

    public function testDeleteReturnsValidJson(): void
    {
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task')->setPrompt('prompt');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 42);

        $tool = $this->buildTool($task, true);

        $result = ($tool)(42);

        $this->assertJson($result);
    }

    public function testDeleteReturnsDeletedTrueAndId(): void
    {
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task')->setPrompt('prompt');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 42);

        $tool = $this->buildTool($task, true);

        $result = ($tool)(42);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['deleted']);
        $this->assertSame(42, $data['id']);
    }

    public function testDeleteCallsRemoveAndFlush(): void
    {
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task')->setPrompt('prompt');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 1);

        $this->buildTool($task, true)(1);
    }

    public function testDeleteNotFoundReturnsError(): void
    {
        $tool = $this->buildTool(null);

        $result = ($tool)(99);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['deleted']);
        $this->assertStringContainsString('not found', (string) $data['error']);
    }

    public function testDeleteAnotherUsersTaskReturnsError(): void
    {
        // findOneByIdAndOwner returns null when owner doesn't match.
        $tool = $this->buildTool(null);

        $result = ($tool)(1);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['deleted']);
        $this->assertArrayHasKey('error', $data);
    }

    public function testNoOwnerThrows(): void
    {
        $tool = new ScheduleDeleteTool(
            new ConversationContext(),
            $this->createStub(ScheduledTaskRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No authenticated user in the current conversation context');

        ($tool)(1);
    }
}
