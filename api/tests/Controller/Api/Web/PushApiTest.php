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
use App\Entity\UserPushSubscription;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PushApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'POST', '/api/web/push/subscribe', $this->payload());
        self::assertResponseStatusCodeSame(401);

        $this->api($client, 'POST', '/api/web/push/unsubscribe', ['endpoint' => 'https://push.example.test/a']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testSubscribingStoresTheBrowserForTheCurrentUser(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $this->api($client, 'POST', '/api/web/push/subscribe', $this->payload(), ['HTTP_USER_AGENT' => 'TestBrowser/1']);

        self::assertResponseStatusCodeSame(204);
        $subscription = $this->subscriptions()->findOneBy(['endpoint' => 'https://push.example.test/a']);
        self::assertSame($user->getId(), $subscription->getUser()->getId());
        self::assertSame('TestBrowser/1', $subscription->getUserAgent());
        self::assertSame(['aes128gcm', 'aesgcm'], $subscription->getContentEncodings());
    }

    public function testReplayingASubscriptionRefreshesItsKeysWithoutDuplicating(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'POST', '/api/web/push/subscribe', $this->payload());
        $this->api($client, 'POST', '/api/web/push/subscribe', ['keys' => ['p256dh' => 'new-key', 'auth' => 'new-auth']] + $this->payload());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->subscriptions()->count([]));
        self::assertSame('new-key', $this->subscriptions()->findOneBy([])->getP256dh());
    }

    #[DataProvider('endpointsThatAreNotAPushService')]
    public function testTheEndpointMustBeAnHttpsUrl(string $endpoint): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/push/subscribe', ['endpoint' => $endpoint] + $this->payload());

        self::assertResponseStatusCodeSame(422);
        self::assertSame('endpoint', $data['violations'][0]['propertyPath']);
        self::assertSame(0, $this->subscriptions()->count([]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endpointsThatAreNotAPushService(): iterable
    {
        yield 'plain http' => ['http://push.example.test/a'];
        yield 'another scheme' => ['gopher://127.0.0.1:6379/_x'];
        yield 'not a url' => ['push.example.test'];
    }

    public function testKnowingSomebodyElsesEndpointDoesNotRewriteTheirSubscription(): void
    {
        $client = self::createClient();
        $owner = UserFactory::createOne();
        $client->loginUser($owner);
        $this->api($client, 'POST', '/api/web/push/subscribe', $this->payload());

        $client->loginUser(UserFactory::createOne());
        $this->api($client, 'POST', '/api/web/push/subscribe', ['keys' => ['p256dh' => 'attacker-key', 'auth' => 'attacker-auth']] + $this->payload());

        self::assertResponseStatusCodeSame(204);
        $subscription = $this->subscriptions()->findOneBy([]);
        self::assertSame($owner->getId(), $subscription->getUser()->getId());
        self::assertSame('key', $subscription->getP256dh());
    }

    public function testPushGoesThroughTheClientThatRefusesPrivateAddresses(): void
    {
        self::bootKernel();

        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, self::getContainer()->get('webpush.http_client'));
    }

    public function testASubscriptionNeedsAnEndpointAndKeys(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/push/subscribe', ['endpoint' => '', 'keys' => ['p256dh' => '', 'auth' => 'a']]);

        self::assertResponseStatusCodeSame(422);
        self::assertEqualsCanonicalizing(['endpoint', 'keys.p256dh'], array_column($data['violations'], 'propertyPath'));
    }

    public function testUnsubscribingRemovesOnlyTheUsersOwnSubscription(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->subscribe($user, 'https://push.example.test/mine');
        $this->subscribe(UserFactory::createOne(), 'https://push.example.test/theirs');

        $this->api($client, 'POST', '/api/web/push/unsubscribe', ['endpoint' => 'https://push.example.test/theirs']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(2, $this->subscriptions()->count([]));

        $this->api($client, 'POST', '/api/web/push/unsubscribe', ['endpoint' => 'https://push.example.test/mine']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['https://push.example.test/theirs'], array_map(static fn (UserPushSubscription $s): string => $s->getEndpoint(), $this->subscriptions()->findAll()));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return ['endpoint' => 'https://push.example.test/a', 'keys' => ['p256dh' => 'key', 'auth' => 'auth']];
    }

    /**
     * @return EntityRepository<UserPushSubscription>
     */
    private function subscriptions(): EntityRepository
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(UserPushSubscription::class);
    }

    private function subscribe(User $user, string $endpoint): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new UserPushSubscription())->setUser($user)->setEndpoint($endpoint)->setP256dh('k')->setAuth('a')->setContentEncodings(['aes128gcm']));
        $em->flush();
    }
}
