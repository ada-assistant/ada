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

namespace App\Tests\Schedule\Provider;

use App\Message\PollTaskTriggers;
use App\Message\RunDueScheduledTasks;
use App\Schedule\Provider\ScheduledTaskSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Contracts\Cache\CacheInterface;

final class ScheduledTaskScheduleTest extends TestCase
{
    public function testTheScheduleTicksForDueTasksAndForTheTriggers(): void
    {
        $schedule = new ScheduledTaskSchedule($this->createStub(CacheInterface::class))->getSchedule();

        $messages = [];
        foreach ($schedule->getRecurringMessages() as $recurring) {
            $provider = $recurring->getProvider();
            $messages[(new \ReflectionProperty($provider, 'messages'))->getValue($provider)[0]::class] = (string) $recurring->getTrigger();
        }

        $this->assertSame([RunDueScheduledTasks::class => 'every 1 minute', PollTaskTriggers::class => 'every 5 minutes'], $messages);
    }

    public function testRecurringMessageUsesPeriodicalTrigger(): void
    {
        $schedule = new ScheduledTaskSchedule($this->createStub(CacheInterface::class))->getSchedule();

        $message = $schedule->getRecurringMessages()[0];

        $this->assertInstanceOf(PeriodicalTrigger::class, $message->getTrigger());
    }

    public function testProviderYieldsRunDueScheduledTasksMessage(): void
    {
        $schedule = new ScheduledTaskSchedule($this->createStub(CacheInterface::class))->getSchedule();

        $recurringMessage = $schedule->getRecurringMessages()[0];

        // RecurringMessage::every() wraps the message in a StaticMessageProvider.
        // Access its internal `messages` array via reflection since there is no public accessor.
        $provider = $recurringMessage->getProvider();
        $property = new \ReflectionProperty($provider, 'messages');
        $messages = $property->getValue($provider);

        $this->assertIsArray($messages);
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(RunDueScheduledTasks::class, $messages[0]);
    }
}
