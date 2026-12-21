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

namespace App\Tests\Command;

use App\Backup\BackupArchives;
use App\Command\BackupListCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupCommandsTest extends KernelTestCase
{
    public function testCreateExplainsThatItNeedsPostgreSqlWhereThereIsNone(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:backup:create'));

        $status = $tester->execute([]);

        self::assertSame(1, $status);
        self::assertStringContainsString('PostgreSQL', $tester->getDisplay());
    }

    public function testCreateRefusesAKeepBelowOne(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:backup:create'));

        self::assertSame(1, $tester->execute(['--keep' => '0']));
        self::assertStringContainsString('--keep', $tester->getDisplay());
    }

    public function testListShowsTheArchivesOfTheDirectory(): void
    {
        $dir = sys_get_temp_dir().'/ada-backup-list-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/ada-backup-20261221-020000Z-0.5.1.tar.enc', str_repeat('x', 2048));
        $output = new BufferedOutput();

        (new BackupListCommand(new BackupArchives($dir)))(new SymfonyStyle(new ArrayInput([]), $output));

        $display = $output->fetch();
        self::assertStringContainsString('ada-backup-20261221-020000Z-0.5.1.tar.enc', $display);
        self::assertStringContainsString('yes', $display);
        unlink($dir.'/ada-backup-20261221-020000Z-0.5.1.tar.enc');
        rmdir($dir);
    }
}
