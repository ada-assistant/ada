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

namespace App\Backup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Everything a backup asks of PostgreSQL, through the client tools of the image: the connection comes from the
 * parameters of the DBAL connection, the password goes by the environment of the process and never by its command line,
 * and no message carries the address of the server or what a command printed beyond a few cleaned lines.
 */
class BackupDatabase
{
    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $migrations,
    ) {
    }

    /** @throws BackupException */
    public function assertReady(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            throw new BackupException('Backups need the PostgreSQL database Ada runs on.');
        }

        $finder = new ExecutableFinder();
        foreach (['pg_dump', 'pg_restore'] as $tool) {
            if (null === $finder->find($tool)) {
                throw new BackupException(\sprintf('%s is not installed here: the PostgreSQL client is in the image of Ada (postgresql18-client).', $tool));
            }
        }

        $client = $this->clientMajor();
        $server = intdiv($this->serverVersionNumber(), 10000);
        if ($server > $client) {
            throw new BackupException(\sprintf('The database is PostgreSQL %d and the client of this image is %d, which cannot dump a newer server: use an image with a client of version %d.', $server, $client, $server));
        }
    }

    public function dump(string $file, string ...$excludedTables): void
    {
        $this->run(['pg_dump', '--format=custom', '--no-owner', '--no-acl', '--file='.$file, ...array_map(static fn (string $t): string => '--exclude-table-data='.$t, $excludedTables)]);
    }

    public function restore(string $file): void
    {
        $this->run(['pg_restore', '--clean', '--if-exists', '--no-owner', '--no-acl', '--single-transaction', '--exit-on-error', '--dbname='.$this->param('dbname'), $file]);
    }

    /** the server version as PostgreSQL numbers it: 180001 for 18.1 */
    public function serverVersionNumber(): int
    {
        return (int) $this->connection->fetchOne('SHOW server_version_num');
    }

    /** the last migration applied, the head of the schema the archive carries */
    public function migrationHead(): string
    {
        return (string) $this->connection->fetchOne('SELECT MAX(version) FROM doctrine_migration_versions');
    }

    /** the head of the schema this code knows: what an archive has to carry to be restored here */
    public function codeMigrationHead(): string
    {
        $versions = array_map(static fn ($migration): string => (string) $migration->getVersion(), $this->migrations->getMigrationPlanCalculator()->getMigrations()->getItems());

        return [] === $versions ? '' : max($versions);
    }

    /** nothing to lose: no schema yet, or no account in it */
    public function isEmpty(): bool
    {
        if (null === $this->connection->fetchOne("SELECT to_regclass('public.\"user\"')")) {
            return true;
        }

        return 0 === (int) $this->connection->fetchOne('SELECT count(*) FROM "user"');
    }

    /** connections other than this one open on the database: what a restoration would pull the tables from under */
    public function otherConnections(): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()');
    }

    /** @param 'user'|'conversation' $table */
    public function count(string $table): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT count(*) FROM "%s"', $table));
    }

    private function clientMajor(): int
    {
        $process = new Process(['pg_dump', '--version']);
        $process->run();

        return self::majorOf($process->getOutput());
    }

    /** the major version in the output of `pg_dump --version`, 0 when there is none */
    public static function majorOf(string $output): int
    {
        // "pg_dump (PostgreSQL) 18.7", or "pg_dump (PostgreSQL) 18.1 (Ubuntu 18.1-1.pgdg24.04+2)"
        return 1 === preg_match('/\(PostgreSQL\)\s+(\d+)/', $output, $m) ? (int) $m[1] : 0;
    }

    /** @param list<string> $command */
    private function run(array $command): void
    {
        $env = ['PGHOST' => $this->param('host'), 'PGPORT' => $this->param('port'), 'PGUSER' => $this->param('user'), 'PGPASSWORD' => $this->param('password'), 'PGDATABASE' => $this->param('dbname')];
        $process = new Process($command, null, array_filter($env, static fn (string $v): bool => '' !== $v), timeout: null);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new BackupException(\sprintf('%s failed (exit code %d): %s', $command[0], (int) $process->getExitCode(), $this->clean($process->getErrorOutput())));
        }
    }

    private function param(string $name): string
    {
        $value = $this->connection->getParams()[$name] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }

    /** the last lines of what the tool said, without the password it was given or the host it reached */
    private function clean(string $output): string
    {
        $lines = \array_slice(array_filter(array_map('trim', explode("\n", $output))), -3);
        $text = implode(' / ', $lines);
        foreach (['password', 'host'] as $secret) {
            if ('' !== ($value = $this->param($secret))) {
                $text = str_replace($value, '***', $text);
            }
        }

        return mb_substr($text, 0, 400);
    }
}
