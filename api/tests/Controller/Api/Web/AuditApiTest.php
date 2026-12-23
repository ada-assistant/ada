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

namespace App\Tests\Controller\Api\Web;

use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Factory\UserFactory;
use App\Tests\Audit\AuditTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AuditApiTest extends WebTestCase
{
    use AuditTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $admin;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->resetLimiters();
        $this->admin = UserFactory::createOne(['email' => 'boss@example.test', 'roles' => [User::ROLE_ADMIN]]);
        $this->user = UserFactory::createOne(['email' => 'ada@example.test']);
    }

    public function testTheJournalIsTheAdministratorsOnly(): void
    {
        foreach (['/api/web/admin/audit', '/api/web/admin/audit/export'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(401, $url);
        }

        $this->signIn('ada@example.test');
        foreach (['/api/web/admin/audit', '/api/web/admin/audit/export'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testAnAdministratorReadsAndFiltersTheJournal(): void
    {
        $this->write(AuditAction::PASSWORD_CHANGED, $this->user);
        $this->signIn('boss@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/admin/audit');

        self::assertSame(['login.succeeded', 'password.changed'], array_column($data['events'], 'action'));
        self::assertFalse($data['has_more']);
        self::assertSame('Signed in', $data['events'][0]['label']);
        self::assertSame([['key' => 'method', 'label' => 'Method', 'value' => 'Password']], $data['events'][0]['details']);
        self::assertSame('127.0.0.1', $data['events'][0]['ip']);

        foreach ([
            'family=password' => ['password.changed'],
            'action=login.succeeded' => ['login.succeeded'],
            'outcome=failure' => [],
            'user=ADA%40' => ['password.changed'],
            'user=%25' => [],
            'from=2000-01-01&to=2000-01-02' => [],
        ] as $query => $expected) {
            self::assertSame($expected, array_column($this->api($this->client, 'GET', '/api/web/admin/audit?'.$query)['events'], 'action'), $query);
        }
    }

    public function testThePagesFollowEachOtherByACursor(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->write(AuditAction::PASSWORD_CHANGED, $this->user);
        }
        $this->signIn('boss@example.test');

        $first = $this->api($this->client, 'GET', '/api/web/admin/audit');
        self::assertCount(50, $first['events']);
        self::assertTrue($first['has_more']);

        $next = $this->api($this->client, 'GET', '/api/web/admin/audit?before='.$first['events'][49]['id']);
        self::assertCount(11, $next['events']);
        self::assertFalse($next['has_more']);
    }

    #[TestWith(['action=nope'])]
    #[TestWith(['family=nope'])]
    #[TestWith(['outcome=nope'])]
    #[TestWith(['from=2026-02-30'])]
    public function testAFilterThatMeansNothingIsRefusedRatherThanIgnored(string $query): void
    {
        $this->signIn('boss@example.test');

        $this->api($this->client, 'GET', '/api/web/admin/audit?'.$query);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheExportIsCsvThatNoSpreadsheetRunsAndIsItselfRecorded(): void
    {
        $this->write(AuditAction::ADMIN_USER_BLOCKED, $this->user, new AuditTarget('user', 1, '=HYPERLINK("https://evil.test")'));
        $this->signIn('boss@example.test');

        $this->client->request('GET', '/api/web/admin/audit/export?action=admin.user_blocked');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=utf-8');
        self::assertStringContainsString('attachment; filename=ada-audit-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $lines = array_map(static fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim((string) $this->client->getInternalResponse()->getContent())));
        self::assertCount(2, $lines);
        self::assertSame(['date', 'action', 'label'], \array_slice($lines[0], 0, 3));
        self::assertSame('\'=HYPERLINK("https://evil.test")', $lines[1][8]);
        self::assertSame(['action' => 'admin.user_blocked'], $this->journal('admin.audit_exported')[0]['context']);
    }

    public function testAnAdministratorNeverReadsTheNamesAnAccountGaveItsThings(): void
    {
        $this->write(AuditAction::DEVICE_LINKED, $this->user, new AuditTarget('device', 1, 'Work laptop'));
        $this->write(AuditAction::TOOL_APPROVED, $this->user, new AuditTarget('tool_approval', 2, 'Read the diary'), context: ['tool' => 'mcp_diary_read', 'conversation_id' => 12, 'remember' => true]);
        $this->signIn('boss@example.test');

        $events = array_column($this->api($this->client, 'GET', '/api/web/admin/audit')['events'], null, 'action');
        self::assertNull($events['device.linked']['target']);
        self::assertNull($events['tool.approved']['target']);
        self::assertSame(['remember'], array_column($events['tool.approved']['details'], 'key'));
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/admin/audit?user=laptop')['events']);

        $this->client->request('GET', '/api/web/admin/audit/export');
        $csv = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringNotContainsString('Work laptop', $csv);
        self::assertStringNotContainsString('diary', $csv);

        // their owner still reads them
        $this->signIn('ada@example.test');
        $own = array_column($this->api($this->client, 'GET', '/api/web/me/security-events')['events'], null, 'action');
        self::assertSame('Work laptop', $own['device.linked']['target']);
    }

    public function testSomeoneReadsTheirOwnLinesOnly(): void
    {
        $this->write(AuditAction::PASSWORD_CHANGED, $this->admin);
        $this->write(AuditAction::TOOL_APPROVED, $this->user);
        $this->signIn('ada@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/me/security-events');

        self::assertSame(['login.succeeded'], array_column($data['events'], 'action'));
        self::assertSame('127.0.0.1', $data['events'][0]['ip']);
    }

    public function testAnAdministratorsActOnAnAccountNeverTellsItsOwnerWhoOrFromWhere(): void
    {
        $this->signIn('boss@example.test');
        $this->api($this->client, 'POST', '/api/web/admin/users/'.$this->user->getId().'/reset-quota');
        self::assertResponseIsSuccessful();

        // their own administration of others is not their security activity
        self::assertSame(['login.succeeded'], array_column($this->api($this->client, 'GET', '/api/web/me/security-events')['events'], 'action'));

        $this->client->getCookieJar()->clear();
        $this->signIn('ada@example.test');
        $events = $this->api($this->client, 'GET', '/api/web/me/security-events')['events'];

        $reset = $events[1];
        self::assertSame('admin.quota_reset', $reset['action']);
        self::assertSame(['An administrator', null, null], [$reset['actor'], $reset['ip'], $reset['browser']]);
        self::assertStringNotContainsString('boss@', json_encode($events, \JSON_THROW_ON_ERROR));
    }

    public function testADeletedAdministratorStaysAnonymousToTheOwner(): void
    {
        $this->write(AuditAction::ADMIN_USER_BLOCKED, $this->admin, subject: $this->user);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE audit_event SET actor_id = NULL, ip = '198.51.100.7'");
        $this->signIn('ada@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/me/security-events');

        self::assertStringNotContainsString('boss@', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('198.51.100', json_encode($data, \JSON_THROW_ON_ERROR));
    }

    public function testAFailedSignInShowsItsOwnerWhereItCameFrom(): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'nope'], ['REMOTE_ADDR' => '203.0.113.9']);
        $this->signIn('ada@example.test');

        $failed = $this->api($this->client, 'GET', '/api/web/me/security-events')['events'][1];

        self::assertSame([false, '203.0.113.9'], [$failed['success'], $failed['ip']]);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function write(AuditAction $action, User $actor, ?AuditTarget $target = null, ?User $subject = null, array $context = []): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AuditLogger::class)->record(
            $action,
            $em->find(User::class, $actor->getId()),
            null === $subject ? null : $em->find(User::class, $subject->getId()),
            $target,
            $context,
            origin: AuditOrigin::WEB,
        );
    }

    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
        self::assertResponseIsSuccessful();
    }
}
