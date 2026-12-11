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

namespace App\Tests\Schedule;

use App\Entity\ScheduledTask;
use App\Factory\ScheduledTaskFactory;
use App\Schedule\ScheduleLabelFormatter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduleLabelFormatterTest extends KernelTestCase
{
    private function format(ScheduledTask $task, string $locale): string
    {
        return self::getContainer()->get(ScheduleLabelFormatter::class)->format($task, $locale);
    }

    public function testDaily(): void
    {
        $task = ScheduledTaskFactory::new()->daily('07:30')->create();

        self::assertSame('Chaque jour à 07:30', $this->format($task, 'fr'));
        self::assertStringContainsString('07:30', $this->format($task, 'en'));
    }

    public function testWeeklyNamesTheDayInTheRequestedLanguage(): void
    {
        $task = ScheduledTaskFactory::new()->weekly(1, '09:00')->create();

        self::assertSame('Chaque Lundi à 09:00', $this->format($task, 'fr'));
        self::assertStringContainsString('Monday', $this->format($task, 'en'));
    }

    public function testSundayIsAWeekday(): void
    {
        $task = ScheduledTaskFactory::new()->weekly(0, '10:00')->create();

        self::assertSame('Chaque Dimanche à 10:00', $this->format($task, 'fr'));
    }

    public function testOnceIsFormattedInTheTaskTimezone(): void
    {
        $task = ScheduledTaskFactory::createOne([
            'runAt' => new \DateTimeImmutable('2026-10-12 12:00:00', new \DateTimeZone('UTC')),
            'timezone' => 'Europe/Paris',
        ]);

        $label = $this->format($task, 'en');

        self::assertStringContainsString('Oct 12, 2026', $label);
        self::assertStringContainsString('2:00', $label);
    }

    public function testAnAdvancedCronIsReturnedAsIs(): void
    {
        $task = ScheduledTaskFactory::createOne(['cronExpression' => '*/15 9-17 * * 1-5', 'runAt' => null]);

        self::assertSame('*/15 9-17 * * 1-5', $this->format($task, 'fr'));
    }
}
