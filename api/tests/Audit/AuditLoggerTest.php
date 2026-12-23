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

namespace App\Tests\Audit;

use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\AuditEvent;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Enum\AuditOutcome;
use App\Factory\UserFactory;
use App\Repository\AuditEventRepository;
use App\Tests\Double\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AuditLoggerTest extends KernelTestCase
{
    public function testItWritesWhoDidWhatFromWhere(): void
    {
        $actor = UserFactory::createOne(['email' => 'admin@example.test']);
        $subject = UserFactory::createOne();

        $this->logger(Request::create('/api/web/admin/users/1', server: ['REMOTE_ADDR' => '203.0.113.42', 'HTTP_USER_AGENT' => 'Firefox']))
            ->record(AuditAction::ADMIN_ROLE_CHANGED, $actor, $subject, new AuditTarget('user', 7, 'bob@example.test'), ['admin' => true]);

        $event = $this->events()[0];
        self::assertSame(AuditAction::ADMIN_ROLE_CHANGED, $event->getAction());
        self::assertSame(AuditOutcome::SUCCESS, $event->getOutcome());
        self::assertSame($actor->getId(), $event->getActor()?->getId());
        self::assertSame('admin@example.test', $event->getActorLabel());
        self::assertSame($subject->getId(), $event->getSubject()?->getId());
        self::assertSame(['user', '7', 'bob@example.test'], [$event->getTargetType(), $event->getTargetId(), $event->getTargetLabel()]);
        self::assertSame(AuditOrigin::WEB, $event->getOrigin());
        self::assertSame('203.0.113.42', $event->getIp());
        self::assertSame('Firefox', $event->getUserAgent());
        self::assertSame(['admin' => true], $event->getContext());
    }

    public function testOnlyTheKeysDeclaredForAnActionAreKeptAndTheirValuesAreShort(): void
    {
        $this->logger()->record(AuditAction::TOOL_APPROVED, context: ['tool' => str_repeat('x', 300), 'arguments' => 'rm -rf /', 'remember' => ['nested']]);

        self::assertSame(['tool' => str_repeat('x', 100)], $this->events()[0]->getContext());
    }

    public function testTheOriginSaysWhetherATerminalAWorkerOrTheWebActed(): void
    {
        $this->logger(Request::create('/api/cli/conversations'))->record(AuditAction::LOGOUT);
        $this->logger(Request::create('/api/%63li/conversations'))->record(AuditAction::LOGOUT);
        $this->logger()->record(AuditAction::LOGOUT);
        $this->logger()->record(AuditAction::LOGOUT, origin: AuditOrigin::CONSOLE);

        self::assertSame(
            [AuditOrigin::CLI, AuditOrigin::CLI, AuditOrigin::SYSTEM, AuditOrigin::CONSOLE],
            array_reverse(array_map(static fn (AuditEvent $e) => $e->getOrigin(), $this->events())),
        );
        self::assertNull($this->events()[0]->getIp());
        self::assertNull($this->events()[0]->getUserAgent());
    }

    public function testAnAddressIsTruncatedWhenTheInstanceSaysSo(): void
    {
        $this->logger(Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.42']), storeIp: false)->record(AuditAction::LOGOUT);

        self::assertSame('203.0.113.0', $this->events()[0]->getIp());
    }

    public function testWhatAnyoneTypedCannotMakeTheLineRefused(): void
    {
        $this->logger(Request::create('/', server: ['HTTP_USER_AGENT' => "bad\xc3\x28\0".str_repeat('a', 400)]))->record(AuditAction::LOGOUT);

        $agent = (string) $this->events()[0]->getUserAgent();
        self::assertTrue(mb_check_encoding($agent, 'UTF-8'));
        self::assertStringNotContainsString("\0", $agent);
        self::assertSame(255, mb_strlen($agent));
    }

    public function testItFlushesNothingThatSomeoneElseLeftPending(): void
    {
        $user = UserFactory::createOne(['firstName' => 'Ada']);
        $user->setFirstName('Changed');

        $this->logger()->record(AuditAction::LOGOUT, $user);

        self::assertSame('Ada', $this->connection()->fetchOne('SELECT first_name FROM "user" WHERE id = ?', [$user->getId()]));
    }

    public function testAJournalThatCannotBeWrittenNeverStopsTheAct(): void
    {
        $this->assertAFailedWriteIsOnlyLogged();
    }

    // on PostgreSQL a failed statement poisons the transaction it ran in, unless it had a savepoint of its own
    #[Group('postgres')]
    public function testAFailedWriteLeavesTheCallersTransactionUsable(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $this->assertAFailedWriteIsOnlyLogged();
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        } finally {
            $connection->rollBack();
        }
    }

    private function assertAFailedWriteIsOnlyLogged(): void
    {
        $user = UserFactory::createOne();
        $log = new RecordingLogger();
        // an actor that does not exist breaks the foreign key on PostgreSQL; a missing table breaks everywhere
        $this->connection()->executeStatement('ALTER TABLE audit_event RENAME TO audit_event_gone');

        try {
            $this->logger(Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.42']), log: $log)->record(AuditAction::PASSWORD_CHANGED, $user);
        } finally {
            $this->connection()->executeStatement('ALTER TABLE audit_event_gone RENAME TO audit_event');
        }

        self::assertCount(1, $log->records);
        self::assertSame('password.changed', $log->records[0]['context']['action']);
        self::assertStringNotContainsString('203.0.113', json_encode($log->records[0], \JSON_THROW_ON_ERROR));
    }

    private function logger(?Request $request = null, bool $storeIp = true, ?RecordingLogger $log = null): AuditLogger
    {
        $requests = new RequestStack();
        if (null !== $request) {
            $requests->push($request);
        }

        return new AuditLogger($this->connection(), $requests, new MockClock(), $log ?? new RecordingLogger(), $storeIp);
    }

    /**
     * @return list<AuditEvent> newest first
     */
    private function events(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return array_values(self::getContainer()->get(AuditEventRepository::class)->findBy([], ['id' => 'DESC']));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
