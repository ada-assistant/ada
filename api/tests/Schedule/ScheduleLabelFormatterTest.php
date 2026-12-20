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
use PHPUnit\Framework\Attributes\DataProvider;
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

        self::assertSame('Chaque lundi à 09:00', $this->format($task, 'fr'));
        self::assertStringContainsString('Monday', $this->format($task, 'en'));
    }

    public function testSundayIsAWeekday(): void
    {
        $task = ScheduledTaskFactory::new()->weekly(0, '10:00')->create();

        self::assertSame('Chaque dimanche à 10:00', $this->format($task, 'fr'));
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

    public function testACronTheFormCannotSayIsLabelledCustom(): void
    {
        $task = ScheduledTaskFactory::createOne(['cronExpression' => '*/15 9-17 * * 1-5', 'runAt' => null]);

        self::assertSame('Planning personnalisé (*/15 9-17 * * 1-5)', $this->format($task, 'fr'));
        self::assertSame('Custom schedule (*/15 9-17 * * 1-5)', $this->format($task, 'en'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cronLabels(): iterable
    {
        yield 'weekdays' => ['0 9 * * 1-5', 'Du lundi au vendredi à 09:00', 'Monday to Friday at 09:00'];
        yield 'two separate days' => ['30 8 * * 1,3', 'Lundi et mercredi à 08:30', 'Monday and Wednesday at 08:30'];
        yield 'a run and a day' => ['0 9 * * 1,2,3,5', 'Du lundi au mercredi et vendredi à 09:00', 'Monday to Wednesday and Friday at 09:00'];
        yield 'every day listed' => ['0 9 * * 0-6', 'Chaque jour à 09:00', 'Every day at 09:00'];
        yield 'every four hours' => ['0 */4 * * *', 'Toutes les 4 heures', 'Every 4 hours'];
        yield 'every hour at a minute' => ['15 * * * *', 'Toutes les heures à la minute 15', 'Every hour at minute 15'];
        yield 'first of the month' => ['0 8 1 * *', 'Le 1er de chaque mois à 08:00', 'On day 1 of each month at 08:00'];
        yield 'last of the month' => ['0 8 L * *', 'Le dernier jour de chaque mois à 08:00', 'On the last day of each month at 08:00'];
    }

    #[DataProvider('cronLabels')]
    public function testEveryFrequencyHasASentence(string $cron, string $fr, string $en): void
    {
        $task = ScheduledTaskFactory::createOne(['cronExpression' => $cron, 'runAt' => null]);

        self::assertSame($fr, $this->format($task, 'fr'));
        self::assertSame($en, $this->format($task, 'en'));
    }

    public function testAnEndDateIsAppended(): void
    {
        $task = ScheduledTaskFactory::createOne(['cronExpression' => '0 9 * * *', 'runAt' => null, 'timezone' => 'Europe/Paris', 'endsAt' => new \DateTimeImmutable('2027-06-30 23:59:59', new \DateTimeZone('Europe/Paris'))]);

        self::assertSame('Chaque jour à 09:00, jusqu’au 30 juin 2027', $this->format($task, 'fr'));
    }
}
