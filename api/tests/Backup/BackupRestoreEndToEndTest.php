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

namespace App\Tests\Backup;

use App\Audit\AuditLogger;
use App\Backup\ArchiveCipher;
use App\Backup\BackupArchives;
use App\Backup\BackupCreator;
use App\Backup\BackupDatabase;
use App\Backup\BackupException;
use App\Backup\BackupRestorer;
use App\Backup\TableClassification;
use App\DataFixtures\AppFixtures;
use App\Security\SecretCipher;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The whole chain on a real PostgreSQL, in a database of its own (the test database of the suite is wrapped in a
 * transaction and cannot be dumped): migrate, fill with the fixtures, back up, destroy the schema, restore.
 */
#[Group('postgres')]
final class BackupRestoreEndToEndTest extends KernelTestCase
{
    private const string PASSPHRASE = 'a passphrase for the test';

    private Connection $admin;
    private Connection $scratch;
    private string $dbName;
    private string $tmp;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Needs PostgreSQL.');
        }
        foreach (['pg_dump', 'pg_restore'] as $tool) {
            if (null === (new ExecutableFinder())->find($tool)) {
                self::markTestSkipped($tool.' is not installed.');
            }
        }

        $this->tmp = sys_get_temp_dir().'/ada-backup-e2e-'.bin2hex(random_bytes(6));
        mkdir($this->tmp.'/media/uploads/ab', 0o700, true);
        file_put_contents($this->tmp.'/media/uploads/ab/photo.png', random_bytes(5000));
        file_put_contents($this->tmp.'/media/voice.mp3', 'audio');

        $params = $connection->getParams();
        unset($params['url']);
        $this->dbName = 'ada_backup_e2e_'.bin2hex(random_bytes(4));
        $this->admin = DriverManager::getConnection([...$params, 'dbname' => 'postgres']);
        $this->admin->executeStatement('CREATE DATABASE '.$this->dbName);
        $this->scratch = DriverManager::getConnection([...$params, 'dbname' => $this->dbName]);

        $url = \sprintf('postgresql://%s:%s@%s:%s/%s?serverVersion=%s&charset=utf8', rawurlencode((string) $params['user']), rawurlencode((string) $params['password']), $params['host'], $params['port'] ?? 5432, $this->dbName, $params['serverVersion'] ?? '18');
        foreach ([['doctrine:migrations:migrate', '--no-interaction'], ['doctrine:fixtures:load', '--no-interaction', '--group='.AppFixtures::GROUP]] as $command) {
            $process = new Process([\PHP_BINARY, 'bin/console', ...$command], self::getContainer()->getParameter('kernel.project_dir'), ['APP_ENV' => 'dev', 'APP_DEBUG' => '0', 'DATABASE_URL' => $url], timeout: 300);
            $process->mustRun();
        }

        $this->scratch->executeStatement("INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES ('s1', 'x', 1440, 1)");
    }

    protected function tearDown(): void
    {
        if (isset($this->scratch)) {
            $this->scratch->close();
            $this->admin->executeStatement('DROP DATABASE IF EXISTS '.$this->dbName.' WITH (FORCE)');
            $this->admin->close();
        }
        if (isset($this->tmp) && is_dir($this->tmp)) {
            (new Process(['rm', '-rf', $this->tmp]))->run();
        }
    }

    private function database(): BackupDatabase
    {
        return new BackupDatabase($this->scratch, self::getContainer()->get('doctrine.migrations.dependency_factory'));
    }

    private function creator(): BackupCreator
    {
        return new BackupCreator($this->database(), new BackupArchives($this->tmp.'/backups'), new ArchiveCipher(1, 8 << 20), self::getContainer()->get(SecretCipher::class), new LockFactory(new InMemoryStore()), new MockClock('2026-12-21 02:00:00 UTC'), new NullLogger(), $this->tmp.'/media', '0.5.1', self::PASSPHRASE);
    }

    private function restorer(string $mediaDir): BackupRestorer
    {
        return new BackupRestorer($this->database(), new BackupArchives($this->tmp.'/backups'), new ArchiveCipher(1, 8 << 20), self::getContainer()->get(SecretCipher::class), $mediaDir, self::PASSPHRASE, self::getContainer()->get(AuditLogger::class));
    }

    /** @return array<string, int> rows of every table that is data */
    private function counts(): array
    {
        $counts = [];
        foreach ($this->scratch->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY 1") as $table) {
            if (!TableClassification::isInFlight((string) $table)) {
                $counts[(string) $table] = (int) $this->scratch->fetchOne(\sprintf('SELECT count(*) FROM "%s"', $table));
            }
        }

        return $counts;
    }

    public function testABackupSurvivesTheLossOfTheWholeSchema(): void
    {
        $before = $this->counts();
        self::assertGreaterThan(0, $before['user'], 'the fixtures filled the database');

        $archive = $this->creator()->create()->archive;
        self::assertTrue($archive->encrypted);

        // the whole instance is gone: no schema, no media
        $this->scratch->executeStatement('DROP SCHEMA public CASCADE');
        $this->scratch->executeStatement('CREATE SCHEMA public');
        (new Process(['rm', '-rf', $this->tmp.'/media']))->mustRun();

        $report = $this->restorer($this->tmp.'/media')->restore($archive->path);

        self::assertSame($before, $this->counts());
        self::assertSame($before['user'], $report->users);
        self::assertSame(2, $report->backup->files);
        self::assertSame('audio', file_get_contents($this->tmp.'/media/voice.mp3'));
        self::assertSame(0, (int) $this->scratch->fetchOne('SELECT count(*) FROM sessions'), 'a session is state in flight: after a restoration everybody signs in again');
    }

    public function testAnInstanceThatHoldsDataIsReplacedOnlyWithForce(): void
    {
        $before = $this->counts();
        $archive = $this->creator()->create()->archive;
        $this->scratch->executeStatement('DELETE FROM "user" WHERE id IN (SELECT id FROM "user" LIMIT 1)');

        try {
            $this->restorer($this->tmp.'/media')->restore($archive->path);
            self::fail('A populated instance must not be replaced without force.');
        } catch (BackupException $e) {
            self::assertStringContainsString('--force', $e->getMessage());
        }

        $this->restorer($this->tmp.'/media')->restore($archive->path, true);
        self::assertSame($before, $this->counts());
    }

    public function testAnotherConnectionOnTheDatabaseRefusesTheRestoration(): void
    {
        $archive = $this->creator()->create()->archive;
        $params = $this->scratch->getParams();
        $other = DriverManager::getConnection($params);
        $other->executeQuery('SELECT 1');

        try {
            $this->restorer($this->tmp.'/media')->restore($archive->path, true);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('other connection', $e->getMessage());
        } finally {
            $other->close();
        }
    }

    public function testTheInstanceOfAnotherSecretKeyCannotRestoreIt(): void
    {
        $archive = $this->creator()->create()->archive;
        $stranger = new BackupRestorer($this->database(), new BackupArchives($this->tmp.'/backups'), new ArchiveCipher(1, 8 << 20), new SecretCipher('a-different-secret-key'), $this->tmp.'/media', self::PASSPHRASE, self::getContainer()->get(AuditLogger::class));
        $this->scratch->executeStatement('DROP SCHEMA public CASCADE');
        $this->scratch->executeStatement('CREATE SCHEMA public');

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('encryption key');

        $stranger->restore($archive->path);
    }
}
