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

namespace App\Tests\Schedule\Trigger;

use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\Trigger\TriggerGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TriggerGuardTest extends TestCase
{
    private function task(): ScheduledTask
    {
        $task = (new ScheduledTask())->setOwner(new User())->setTitle('Watch');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 4);

        return $task;
    }

    public function testUnderTheCeilingTheRunIsAllowed(): void
    {
        $runs = $this->createStub(ScheduledTaskRunRepository::class);
        $runs->method('countTriggeredSince')->willReturn(2);
        $tasks = $this->createMock(ScheduledTaskRepository::class);
        $tasks->expects($this->never())->method('persistSuspension');
        $notifications = $this->createMock(NotificationDispatcher::class);
        $notifications->expects($this->never())->method('notify');

        $guard = new TriggerGuard($tasks, $runs, $notifications, $this->createStub(TranslatorInterface::class), new NullLogger(), 3);

        self::assertTrue($guard->allow($this->task(), new \DateTimeImmutable()));
    }

    public function testAtTheCeilingTheTaskIsSwitchedOffAndItsOwnerTold(): void
    {
        $task = $this->task();
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $runs = $this->createMock(ScheduledTaskRunRepository::class);
        $runs->expects($this->once())->method('countTriggeredSince')->with($task, $now->modify('-24 hours'))->willReturn(3);
        $tasks = $this->createMock(ScheduledTaskRepository::class);
        $tasks->expects($this->once())->method('persistSuspension')->with($task);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $notifications = $this->createMock(NotificationDispatcher::class);
        $notifications->expects($this->once())->method('notify')->with(
            $task->getOwner(),
            'notification.scheduled_task.suspended.subject',
            'notification.scheduled_task.suspended.quota',
            NotificationImportance::HIGH,
            '/scheduled-tasks/4',
            false,
            NotificationKind::SYSTEM,
        );

        $guard = new TriggerGuard($tasks, $runs, $notifications, $translator, new NullLogger(), 3);

        self::assertFalse($guard->allow($task, $now));
    }
}
