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

namespace App\Tests\Controller\Api\Web\Admin;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Message\PurgeOldNotifications;
use App\Message\UserMessage;
use App\Messenger\FailedMessages;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Health\HealthFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AdminStatusApiTest extends WebTestCase
{
    use HealthFixtures;
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // one kernel for the whole test: the in-memory transports keep what was sent to them
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        $this->applyEveryMigration();
        $this->createQueueTable();
        $this->forgetHealth();
    }

    public function testOnlyAnAdministratorSeesTheInstance(): void
    {
        foreach (['/api/web/admin/status', '/api/web/admin/failed-messages'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(401, $url);
        }

        UserFactory::createOne(['email' => 'user@example.com']);
        $this->signIn('user@example.com');
        foreach (['/api/web/admin/status', '/api/web/admin/failed-messages'] as $url) {
            $this->api($this->client, 'GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $this->api($this->client, 'POST', '/api/web/admin/failed-messages/1/retry');
        self::assertResponseStatusCodeSame(403);
        $this->api($this->client, 'DELETE', '/api/web/admin/failed-messages/1');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheStatusNamesWhatDoesNotRun(): void
    {
        $this->signInAsAdmin();

        $status = $this->api($this->client, 'GET', '/api/web/admin/status');

        self::assertFalse($status['ok']);
        $checks = array_column($status['checks'], null, 'name');
        self::assertSame('Worker for “chat”', $checks['worker.chat']['label']);
        self::assertFalse($checks['worker.chat']['ok']);
    }

    public function testAFailedMessageIsListedWithoutItsContent(): void
    {
        $this->failed(new UserMessage('a private question, SECRET', 7, 3), 'chat');
        $this->signInAsAdmin();

        $this->api($this->client, 'GET', '/api/web/admin/failed-messages');
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('SECRET', $body);

        $list = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $list['total']);
        self::assertSame('UserMessage', $list['messages'][0]['message']);
        self::assertSame('chat', $list['messages'][0]['transport']);
        self::assertSame(\RuntimeException::class, $list['messages'][0]['error_class']);
        self::assertFalse($list['messages'][0]['replayable']);
        self::assertSame(7, $list['messages'][0]['conversation_id']);
    }

    public function testAChatTurnIsNeverSentAgain(): void
    {
        $this->failed(new UserMessage('hello', 7), 'chat');
        $this->signInAsAdmin();
        $id = $this->firstId();

        $problem = $this->api($this->client, 'POST', '/api/web/admin/failed-messages/'.$id.'/retry');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_replayable', $problem['code']);
        self::assertSame(1, self::getContainer()->get(FailedMessages::class)->count());
    }

    public function testAMaintenanceMessageGoesBackToItsTransportAndIsJournaled(): void
    {
        $this->failed(new PurgeOldNotifications(), 'background');
        $this->signInAsAdmin();
        $id = $this->firstId();

        $this->api($this->client, 'POST', '/api/web/admin/failed-messages/'.$id.'/retry');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, self::getContainer()->get(FailedMessages::class)->count());
        $sent = self::getContainer()->get('messenger.transport.background')->getSent();
        self::assertInstanceOf(PurgeOldNotifications::class, $sent[0]->getMessage());
        self::assertSame('admin.message_retried', self::getContainer()->get(Connection::class)->fetchOne("SELECT action FROM audit_event WHERE action LIKE 'admin.%'"));
    }

    public function testAMessageIsDeletedOnce(): void
    {
        $this->failed(new UserMessage('hello', 7), 'chat');
        $this->signInAsAdmin();
        $id = $this->firstId();

        $this->api($this->client, 'DELETE', '/api/web/admin/failed-messages/'.$id);
        self::assertResponseStatusCodeSame(204);
        $this->api($this->client, 'DELETE', '/api/web/admin/failed-messages/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeletingNeedsFreshCredentials(): void
    {
        $this->failed(new UserMessage('hello', 7), 'chat');
        $this->client->loginUser(UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]));

        $problem = $this->api($this->client, 'DELETE', '/api/web/admin/failed-messages/1');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    private function failed(object $message, string $transport): void
    {
        self::getContainer()->get('messenger.transport.failed')->send(new Envelope($message, [
            new SentToFailureTransportStamp($transport),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('it quotes the SECRET')),
        ]));
    }

    private function firstId(): string
    {
        return $this->api($this->client, 'GET', '/api/web/admin/failed-messages')['messages'][0]['id'];
    }

    private function signInAsAdmin(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        $this->signIn('boss@example.com');
    }

    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
    }
}
