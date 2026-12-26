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

use App\Command\SecretsRotateCommand;
use App\Command\SecretsStatusCommand;
use App\Factory\CalendarFactory;
use App\Factory\FeedFactory;
use App\Security\EncryptedColumns;
use App\Security\SecretCipher;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[Group('postgres')]
final class SecretsRotateCommandTest extends KernelTestCase
{
    private SecretCipher $old;
    private SecretCipher $ring;
    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->old = new SecretCipher('app', 'old-key');
        $this->ring = new SecretCipher('app', 'new-key', 'old-key');
        $this->output = new BufferedOutput();
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function rotate(bool $dryRun = false): int
    {
        return (new SecretsRotateCommand(self::getContainer()->get(EncryptedColumns::class), $this->ring))(new SymfonyStyle(new ArrayInput([]), $this->output), $dryRun);
    }

    private function runStatus(SecretCipher $cipher): int
    {
        return (new SecretsStatusCommand(self::getContainer()->get(EncryptedColumns::class), $cipher))(new SymfonyStyle(new ArrayInput([]), $this->output));
    }

    private function store(string $table, int $id, string $value): void
    {
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET url = ? WHERE id = ?', $table), [$value, $id]);
    }

    private function stored(string $table, int $id): string
    {
        return (string) $this->connection()->fetchOne(\sprintf('SELECT url FROM %s WHERE id = ?', $table), [$id]);
    }

    /** @return array{int, int} a calendar and a feed whose URL was written with the old key */
    private function seed(): array
    {
        $calendar = (int) CalendarFactory::createOne()->getId();
        $feed = (int) FeedFactory::createOne()->getId();
        $this->store('calendar', $calendar, $this->old->encrypt('https://cal.example/secret.ics'));
        $this->store('feed', $feed, $this->old->encrypt('https://feed.example/secret.xml'));

        return [$calendar, $feed];
    }

    public function testTheStatusMarksACurrentKeyWhoseIdIsOnlyDigits(): void
    {
        $cipher = new SecretCipher('app', 'numeric-id-64');
        $this->store('calendar', (int) CalendarFactory::createOne()->getId(), $cipher->encrypt('https://cal.example/secret.ics'));

        self::assertSame(Command::SUCCESS, $this->runStatus($cipher));
        self::assertStringContainsString('10218857 (current)', $this->output->fetch());
    }

    public function testADryRunCountsAndWritesNothing(): void
    {
        [$calendar, $feed] = $this->seed();
        $before = [$this->stored('calendar', $calendar), $this->stored('feed', $feed)];

        self::assertSame(Command::SUCCESS, $this->rotate(true));

        self::assertSame($before, [$this->stored('calendar', $calendar), $this->stored('feed', $feed)]);
        self::assertStringContainsString('calendar.url', $this->output->fetch());
    }

    public function testEveryValueMovesToTheCurrentKeyAndASecondPassFindsNothing(): void
    {
        [$calendar, $feed] = $this->seed();

        self::assertSame(Command::SUCCESS, $this->rotate());

        foreach (['calendar' => [$calendar, 'https://cal.example/secret.ics'], 'feed' => [$feed, 'https://feed.example/secret.xml']] as $table => [$id, $plain]) {
            $value = $this->stored($table, $id);
            self::assertSame($this->ring->currentKeyId(), $this->ring->keyIdOf($value));
            self::assertSame($plain, $this->ring->decrypt($value));
        }

        $this->output->fetch();
        self::assertSame(Command::SUCCESS, $this->rotate());
        self::assertStringNotContainsString('calendar.url', $this->output->fetch());
    }

    public function testAValueNoKeyReadsIsReportedWithoutStoppingTheBatch(): void
    {
        [$calendar, $feed] = $this->seed();
        $stranger = (new SecretCipher('app', 'unknown-key'))->encrypt('lost-value');
        $this->store('calendar', $calendar, $stranger);

        self::assertSame(Command::FAILURE, $this->rotate());

        $out = $this->output->fetch();
        self::assertStringContainsString(\sprintf('calendar.url #%d', $calendar), $out);
        self::assertStringNotContainsString('lost-value', $out);
        self::assertSame($stranger, $this->stored('calendar', $calendar), 'an unreadable value is kept as it is');
        self::assertSame($this->ring->currentKeyId(), $this->ring->keyIdOf($this->stored('feed', $feed)));
    }

    public function testAWriteThatHappenedMeanwhileIsNotOverwritten(): void
    {
        [$calendar] = $this->seed();
        $columns = self::getContainer()->get(EncryptedColumns::class);
        $column = ['table' => 'calendar', 'id' => 'id', 'column' => 'url'];
        $read = $this->stored('calendar', $calendar);
        $fresh = $this->ring->encrypt('https://cal.example/refreshed.ics');
        $this->store('calendar', $calendar, $fresh);

        self::assertFalse($columns->replace($column, $calendar, $read, $this->ring->encrypt('stale')));
        self::assertSame($fresh, $this->stored('calendar', $calendar));
    }

    public function testNullAndEmptyValuesAreNotSecrets(): void
    {
        [$calendar] = $this->seed();
        $this->store('calendar', $calendar, '');

        $values = iterator_to_array(self::getContainer()->get(EncryptedColumns::class)->values(['table' => 'calendar', 'id' => 'id', 'column' => 'url']));

        self::assertSame([], $values);
        self::assertSame(Command::SUCCESS, $this->rotate());
    }

    public function testTheStatusCountsByKeyAndWarnsOnceAPreviousKeyIsUnused(): void
    {
        $this->seed();

        self::assertSame(Command::SUCCESS, $this->runStatus($this->ring), 'old values remain: the previous key is still needed');
        self::assertStringContainsString($this->old->currentKeyId(), $this->output->fetch());

        $this->rotate();
        $this->output->fetch();

        self::assertSame(Command::FAILURE, $this->runStatus($this->ring));
        self::assertStringContainsString('no longer encrypts anything', $this->output->fetch());
    }

    public function testTheStatusWarnsWhenTheKeyDerivesFromAppSecret(): void
    {
        self::assertSame(Command::FAILURE, $this->runStatus(new SecretCipher('app')));
        self::assertStringContainsString('ADA_ENCRYPTION_KEY', $this->output->fetch());
    }
}
