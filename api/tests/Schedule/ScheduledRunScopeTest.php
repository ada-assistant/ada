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
use App\Enum\TaskNotifyMode;
use App\Schedule\ScheduledRunScope;
use App\Tool\Schedule\TaskNoteSaveTool;
use App\Tool\Schedule\TaskStaySilentTool;
use PHPUnit\Framework\TestCase;

final class ScheduledRunScopeTest extends TestCase
{
    public function testItAllowsNothingUntilARunBegins(): void
    {
        $scope = new ScheduledRunScope();

        self::assertFalse($scope->allowsSilence());
        self::assertFalse($scope->allowsNote());
    }

    public function testItFollowsTheSettingsOfTheTask(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT)->setRemember(true));

        self::assertTrue($scope->allowsSilence());
        self::assertTrue($scope->allowsNote());
    }

    public function testTheReasonIsOneLineOfPlainText(): void
    {
        $scope = new ScheduledRunScope();
        $scope->staySilent("**Price** unchanged\n\n at `449 €` [link](http://x)");

        self::assertSame('Price unchanged at 449 € link (http://x)', $scope->silentReason());

        $scope->staySilent(str_repeat('é', 500));
        self::assertSame(ScheduledRunScope::MAX_REASON, mb_strlen((string) $scope->silentReason()));
    }

    public function testAnEmptyReasonStillSaysSomething(): void
    {
        $scope = new ScheduledRunScope();
        $scope->staySilent('  **  ');

        self::assertSame('—', $scope->silentReason());
    }

    public function testTheNotebookIsCappedAndAnEmptyOneMeansClear(): void
    {
        $scope = new ScheduledRunScope();
        self::assertNull($scope->note());

        $scope->saveNote(str_repeat('a', 5000));
        self::assertSame(ScheduledRunScope::MAX_NOTE, mb_strlen((string) $scope->note()));

        $scope->saveNote('  ');
        self::assertSame('', $scope->note());
    }

    public function testBeginningAGivesTheNextRunACleanSlate(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT)->setRemember(true));
        $scope->staySilent('quiet');
        $scope->saveNote('last price: 449');

        $scope->begin(new ScheduledTask());

        self::assertNull($scope->silentReason());
        self::assertNull($scope->note());
        self::assertFalse($scope->allowsSilence());
        self::assertFalse($scope->allowsNote());
    }

    public function testTheToolsRefuseWhenTheTaskDidNotAskForThem(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin(new ScheduledTask());

        $silent = json_decode((new TaskStaySilentTool($scope))('nothing'), true);
        $note = json_decode((new TaskNoteSaveTool($scope))('x'), true);

        self::assertFalse($silent['silent']);
        self::assertFalse($note['saved']);
        self::assertNull($scope->silentReason());
        self::assertNull($scope->note());
    }

    public function testTheToolsWriteIntoTheScopeOnly(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT)->setRemember(true));

        self::assertTrue(json_decode((new TaskStaySilentTool($scope))('Price unchanged'), true)['silent']);
        self::assertTrue(json_decode((new TaskNoteSaveTool($scope))('last: 449'), true)['saved']);

        self::assertSame('Price unchanged', $scope->silentReason());
        self::assertSame('last: 449', $scope->note());
    }
}
