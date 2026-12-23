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

use App\Ai\ToolApprovalResolver;
use App\Entity\ChannelAccount;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Factory\ConversationFactory;
use App\Factory\McpConnectorFactory;
use App\Factory\ToolApprovalRequestFactory;
use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\User\UserAdministration;
use App\User\UserChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ActsAuditTest extends WebTestCase
{
    use AuditTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->resetLimiters();
        $this->user = UserFactory::createOne(['email' => 'ada@example.test', 'roles' => [User::ROLE_ADMIN]]);
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password']);
    }

    public function testWhatIsDoneToADeviceIsRecorded(): void
    {
        $em = $this->em();
        $device = (new UserDevice())->setUser($em->find(User::class, $this->user->getId()))->setName('laptop')->setSlug('laptop')->setPlatform('darwin-arm64')->setTokenHash(hash('sha256', 'ada_secret'));
        $em->persist($device);
        $em->flush();
        $id = $device->getId();

        $this->api($this->client, 'PATCH', '/api/web/devices/'.$id.'/settings', ['allow_public_tiers' => false]);
        $this->api($this->client, 'PATCH', '/api/web/devices/'.$id.'/settings', ['allow_public_tiers' => true]);
        $this->api($this->client, 'POST', '/api/web/devices/'.$id.'/revoke');
        $this->api($this->client, 'POST', '/api/web/devices/'.$id.'/revoke');
        $this->api($this->client, 'DELETE', '/api/web/devices/'.$id);

        self::assertSame(['login.succeeded', 'device.trust_changed', 'device.revoked', 'device.deleted'], $this->actions());
        $row = $this->journal('device.deleted')[0];
        self::assertSame(['device', (string) $id, 'laptop'], [$row['target_type'], $row['target_id'], $row['target_label']]);
        self::assertTrue($this->journal('device.trust_changed')[0]['context']['allow_public_tiers']);
    }

    public function testATerminalSigningItselfOutIsRecordedAsComingFromIt(): void
    {
        $em = $this->em();
        $device = (new UserDevice())->setUser($em->find(User::class, $this->user->getId()))->setName('laptop')->setSlug('laptop')->setPlatform('darwin-arm64')->setTokenHash(hash('sha256', 'ada_secret'));
        $em->persist($device);
        $em->flush();

        $this->client->request('DELETE', '/api/cli/session', server: ['HTTP_AUTHORIZATION' => 'Bearer ada_secret']);

        self::assertResponseIsSuccessful();
        self::assertSame(['cli', $this->user->getId()], [$this->journal('device.revoked')[0]['origin'], $this->journal('device.revoked')[0]['actor_id']]);
    }

    public function testAConnectorIsNamedByItsLabelAndNeverByItsAddress(): void
    {
        $connector = McpConnectorFactory::createOne(['owner' => $this->user, 'label' => 'Tracker', 'url' => 'https://mcp.example.test/secret-path']);

        $this->api($this->client, 'PUT', '/api/web/connectors/'.$connector->getId().'/permissions', ['read_only_default' => 'deny']);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'POST', '/api/web/connectors/'.$connector->getId().'/disconnect');
        $this->api($this->client, 'DELETE', '/api/web/connectors/'.$connector->getId());

        self::assertSame(['login.succeeded', 'connector.permissions_changed', 'connector.disconnected', 'connector.deleted'], $this->actions());
        self::assertSame('Tracker', $this->journal('connector.deleted')[0]['target_label']);
        self::assertStringNotContainsString('secret-path', json_encode($this->journal(), \JSON_THROW_ON_ERROR));
    }

    public function testAnUnlinkedMessagingAccountAndAnExportAreRecorded(): void
    {
        $em = $this->em();
        $account = new ChannelAccount($em->find(User::class, $this->user->getId()), 'fake', 'U1', 'Ada');
        $em->persist($account);
        $em->flush();

        $this->api($this->client, 'DELETE', '/api/web/channels/accounts/'.$account->getId());
        $this->client->request('GET', '/api/web/memory/export');

        self::assertSame(['channel' => 'fake'], $this->journal('channel.unlinked')[0]['context']);
        self::assertSame(['kind' => 'memory'], $this->journal('data.exported')[0]['context']);
    }

    public function testAnApprovalIsRecordedWithTheToolAndNeverItsArguments(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => $this->user]);
        $request = ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'argumentsSummary' => 'rm -rf /home']);
        $resolver = self::getContainer()->get(ToolApprovalResolver::class);

        $resolver->deny($this->em()->find($request::class, $request->getId()), $this->user->getId());

        $row = $this->journal('tool.denied')[0];
        self::assertSame($this->user->getId(), $row['actor_id']);
        self::assertSame(['tool' => 'demo_tool', 'conversation_id' => $conversation->getId(), 'remember' => false], $row['context']);
        self::assertStringNotContainsString('rm -rf', json_encode($this->journal(), \JSON_THROW_ON_ERROR));
    }

    public function testWhatAnAdministratorDoesToAnAccountNamesBoth(): void
    {
        $this->api($this->client, 'POST', '/api/web/admin/users', ['email' => 'bob@example.test']);
        self::assertResponseStatusCodeSame(201);
        $id = (int) $this->journal('admin.user_created')[0]['subject_id'];
        $url = '/api/web/admin/users/'.$id;

        $this->api($this->client, 'PATCH', $url, ['first_name' => 'Bob', 'input_quota' => 10]);
        $this->api($this->client, 'POST', $url.'/block');
        $this->api($this->client, 'POST', $url.'/unblock');
        $this->api($this->client, 'PATCH', $url, ['is_admin' => true]);
        $this->api($this->client, 'POST', $url.'/reset-quota');
        $this->api($this->client, 'DELETE', $url, ['email' => 'bob@example.test']);

        self::assertSame(
            ['login.succeeded', 'admin.user_created', 'admin.user_updated', 'admin.user_blocked', 'admin.user_unblocked', 'admin.role_changed', 'admin.quota_reset', 'admin.user_deleted'],
            $this->actions(),
        );
        self::assertSame(['fields' => 'first_name,input_quota', 'input_quota' => 10], $this->journal('admin.user_updated')[0]['context']);
        $deleted = $this->journal('admin.user_deleted')[0];
        self::assertSame([$this->user->getId(), 'ada@example.test', (string) $id, 'bob@example.test'], [$deleted['actor_id'], $deleted['actor_label'], $deleted['target_id'], $deleted['target_label']]);
    }

    public function testADeletedAccountStillSaysWhoItWas(): void
    {
        UserFactory::createOne(['email' => 'other-admin@example.test', 'roles' => [User::ROLE_ADMIN]]);

        $this->api($this->client, 'DELETE', '/api/web/me', ['password' => 'password']);
        self::assertResponseStatusCodeSame(204);

        $row = $this->journal('account.deleted')[0];
        self::assertSame([null, 'ada@example.test', null, 'ada@example.test', 'web'], [$row['actor_id'], $row['actor_label'], $row['subject_id'], $row['target_label'], $row['origin']]);
        self::assertSame(['login.succeeded', 'account.deleted'], $this->actions());
    }

    public function testTheConsoleIsNamedAsSuch(): void
    {
        $administration = self::getContainer()->get(UserAdministration::class);
        $bob = $administration->create('bob@example.test');
        $administration->update($bob, new UserChanges(lastName: 'Martin'));

        self::assertSame(['console', 'console'], array_column(\array_slice($this->journal(), 1), 'origin'));
        self::assertNull($this->journal('admin.user_updated')[0]['actor_id']);
    }

    public function testASavedSectionIsRecordedWithoutItsValues(): void
    {
        $revision = $this->api($this->client, 'GET', '/api/web/admin/config')['revision'];

        $this->api($this->client, 'PUT', '/api/web/admin/config/web_search', ['revision' => $revision, 'value' => ['api_key' => 'tvly-very-secret']]);
        self::assertResponseIsSuccessful();

        $row = $this->journal('admin.config_changed')[0];
        self::assertSame(['web_search', $this->user->getId()], [$row['context']['sections'], $row['actor_id']]);
        self::assertStringNotContainsString('tvly-very-secret', json_encode($this->journal(), \JSON_THROW_ON_ERROR));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
