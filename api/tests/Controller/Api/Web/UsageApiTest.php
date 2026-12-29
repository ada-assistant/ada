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

use App\Entity\User;
use App\Enum\UsageSource;
use App\Factory\UserFactory;
use App\Quota\UsageEntry;
use App\Quota\UsageRecorder;
use App\Tests\Audit\AuditTestTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class UsageApiTest extends WebTestCase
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

    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
        self::assertResponseIsSuccessful();
    }

    private function record(?User $user, UsageSource $source, string $model, int $input, string $tier = 'fast'): void
    {
        self::getContainer()->get(UsageRecorder::class)->record(new UsageEntry($user?->getId(), $source, $tier, $model, $input, 10, 0, $input, 10));
    }

    private function seed(): void
    {
        $this->record($this->user, UsageSource::CHAT, 'small', 100);
        $this->record($this->admin, UsageSource::CHAT, 'big', 500);
        $this->record(null, UsageSource::UTILITY, 'small', 50, '');
        // what is left of a deleted account
        self::getContainer()->get(Connection::class)->insert('usage_record', ['day' => gmdate('Y-m-d'), 'source' => 'chat', 'tier' => 'fast', 'model' => 'big', 'input_tokens' => 7]);
    }

    public function testTheInstanceUsageIsTheAdministratorsOnly(): void
    {
        foreach (['/api/web/admin/usage', '/api/web/admin/usage/export'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(401, $url);
        }

        $this->signIn('ada@example.test');
        foreach (['/api/web/admin/usage', '/api/web/admin/usage/export'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testAnAdministratorSeesWhoConsumedWhat(): void
    {
        $this->seed();
        $this->signIn('boss@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/admin/usage');

        self::assertSame(['boss@example.test', 'ada@example.test', '', ''], array_column($data['rows'], 'label'));
        self::assertSame([(string) $this->admin->getId(), (string) $this->user->getId(), 'instance', 'deleted'], array_column($data['rows'], 'key'));
        self::assertSame(657, $data['total']['input_tokens']);
        self::assertSame('EUR', $data['currency']);
        self::assertNull($data['total']['cost']);
    }

    /**
     * @param list<string> $keys
     */
    #[TestWith(['model', ['big', 'small']])]
    #[TestWith(['source', ['chat', 'utility']])]
    #[TestWith(['tier', ['fast', '']])]
    public function testTheUsageGroupsOneWayAtATime(string $group, array $keys): void
    {
        $this->seed();
        $this->signIn('boss@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/admin/usage?group_by='.$group);

        self::assertSame($keys, array_column($data['rows'], 'key'));
    }

    public function testDaysFoldIntoMonthsAndOneAccountCanBeAsked(): void
    {
        $this->seed();
        $this->signIn('boss@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/admin/usage?group_by=month&user='.$this->user->getId());

        self::assertSame([gmdate('Y-m')], array_column($data['rows'], 'key'));
        self::assertSame(100, $data['total']['input_tokens']);
    }

    #[TestWith(['group_by=user_id', 'invalid_group'])]
    #[TestWith(['from=2026-02-30', 'invalid_period'])]
    #[TestWith(['from=2026-05-02&to=2026-05-01', 'invalid_period'])]
    #[TestWith(['from=2023-01-01&to=2026-01-01', 'invalid_period'])]
    public function testAQuestionThatMeansNothingIsRefused(string $query, string $code): void
    {
        $this->signIn('boss@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/admin/usage?'.$query);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($code, $data['code']);
    }

    public function testTheExportNamesAccountsSafelyAndIsRecorded(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE "user" SET email = :email WHERE id = :id', ['email' => '=cmd@example.test', 'id' => $this->user->getId()]);
        $this->seed();
        $this->signIn('boss@example.test');

        $this->client->request('GET', '/api/web/admin/usage/export');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=utf-8');
        $lines = array_map(static fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim((string) $this->client->getInternalResponse()->getContent())));
        self::assertSame(['day', 'account', 'source'], \array_slice($lines[0], 0, 3));
        self::assertEqualsCanonicalizing(["'=cmd@example.test", 'boss@example.test', 'instance', 'deleted account'], array_column(\array_slice($lines, 1), 1));
        self::assertSame(['from' => gmdate('Y-m-01'), 'to' => gmdate('Y-m-d')], $this->journal('admin.usage_exported')[0]['context']);
    }

    public function testSomeoneReadsTheirOwnHistoryOnly(): void
    {
        $this->seed();
        $this->signIn('ada@example.test');

        $data = $this->api($this->client, 'GET', '/api/web/me/usage/history');

        self::assertSame([gmdate('Y-m')], array_column($data['months'], 'month'));
        self::assertSame(100, $data['months'][0]['total']['input_tokens']);
        self::assertSame([['small', 100]], array_map(static fn (array $row) => [$row['model'], $row['input_tokens']], $data['months'][0]['rows']));
    }
}
