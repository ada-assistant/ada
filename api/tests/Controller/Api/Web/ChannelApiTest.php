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

use App\Channel\ChannelLinkTokens;
use App\Channel\ExternalUser;
use App\Channel\InboundEvent;
use App\Entity\ChannelAccount;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Message\ChannelInbound;
use App\Message\ChannelPrivateNotice;
use App\Tests\Double\FakeChannel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ChannelApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testEverythingRequiresASignedInAccount(): void
    {
        $client = $this->client();

        $this->api($client, 'GET', '/api/web/channels/accounts');
        self::assertResponseStatusCodeSame(401);
        $this->api($client, 'POST', '/api/web/channels/link', ['token' => str_repeat('a', 43)]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheLinkPageShowsWhichAccountItWouldLinkWithoutSpendingTheToken(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());
        $token = $this->token('u1', 'Léa');

        $data = $this->api($client, 'GET', '/api/web/channels/link?token='.$token);
        self::assertResponseIsSuccessful();
        self::assertSame(['channel' => FakeChannel::NAME, 'display_name' => 'Léa'], $data);

        $this->api($client, 'GET', '/api/web/channels/link?token='.$token);
        self::assertResponseIsSuccessful();
    }

    public function testAnUnknownTokenIsAnExpiredLink(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());

        $problem = $this->api($client, 'GET', '/api/web/channels/link?token='.str_repeat('a', 43));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('link_expired', $problem['code']);
    }

    public function testConfirmingLinksTheAccountSaysSoInTheAppAndAnswersTheWaitingMessage(): void
    {
        $client = $this->client();
        $user = $this->login($client);
        $token = $this->token('u1', 'Léa', 'Hello Ada');

        $data = $this->api($client, 'POST', '/api/web/channels/link', ['token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertSame([FakeChannel::NAME, 'Léa', true], [$data['channel'], $data['display_name'], $data['active']]);
        $queued = array_map(static fn ($envelope) => $envelope->getMessage(), self::getContainer()->get('messenger.transport.channels')->getSent());
        self::assertEquals(new ChannelPrivateNotice(FakeChannel::NAME, 'u1', 'Your account is linked. You can talk to me here.'), $queued[0]);
        self::assertInstanceOf(ChannelInbound::class, $queued[1]);
        self::assertSame(['Hello Ada', 'replay|e1'], [$queued[1]->event->text, $queued[1]->event->dedupeKey]);

        $account = $this->accountOf('u1');
        self::assertSame($user->getId(), $account?->getUser()->getId());

        // single use
        $problem = $this->api($client, 'POST', '/api/web/channels/link', ['token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('link_expired', $problem['code']);
    }

    // a stolen session cookie must not be enough to read someone's memory from a chat app
    public function testAStaleSessionCannotConfirmAndDoesNotSpendTheToken(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());
        $token = $this->token('u1');

        $problem = $this->api($client, 'POST', '/api/web/channels/link', ['token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNull($this->accountOf('u1'));
        self::assertNotNull(self::getContainer()->get(ChannelLinkTokens::class)->peek($token));
    }

    public function testAnAccountSomeoneElseLinkedIsNeverTakenOver(): void
    {
        $client = $this->client();
        $victim = UserFactory::createOne();
        $this->link($victim, 'u1');
        $this->login($client);

        $problem = $this->api($client, 'POST', '/api/web/channels/link', ['token' => $this->token('u1')]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('already_linked', $problem['code']);
        self::assertSame($victim->getId(), $this->accountOf('u1')?->getUser()->getId());
    }

    public function testConfirmingAnAccountAlreadyOnesOwnChangesNothing(): void
    {
        $client = $this->client();
        $user = $this->login($client);
        $this->link($user, 'u1');

        $this->api($client, 'POST', '/api/web/channels/link', ['token' => $this->token('u1')]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ChannelAccount::class)->count([]));
    }

    public function testAMalformedTokenIsRefusedBeforeAnythingIsLookedUp(): void
    {
        $client = $this->client();
        $this->login($client);

        $this->api($client, 'POST', '/api/web/channels/link', ['token' => 'short']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testThePersonSeesOnlyTheirOwnLinkedAccounts(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $this->link($user, 'u1', 'Léa');
        $this->link($user, 'u9', 'Léa (old)', 'gone-app');
        $this->link(UserFactory::createOne(), 'u2', 'Someone else');
        $client->loginUser($user);

        $data = $this->api($client, 'GET', '/api/web/channels/accounts');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [[FakeChannel::NAME, 'Léa', true], ['gone-app', 'Léa (old)', false]],
            array_map(static fn (array $a): array => [$a['channel'], $a['display_name'], $a['active']], $data['items']),
        );
    }

    public function testNotificationsAreSentToALinkedAccountOnlyOnceItsOwnerAsks(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $mine = $this->link($user, 'u1');
        $theirs = $this->link(UserFactory::createOne(), 'u2');
        $client->loginUser($user);
        self::assertFalse($mine->receivesNotifications());

        $data = $this->api($client, 'PATCH', '/api/web/channels/accounts/'.$mine->getId(), ['notifications' => true]);
        self::assertResponseIsSuccessful();
        self::assertTrue($data['notifications']);
        self::assertTrue($this->accountOf('u1')?->receivesNotifications());

        $this->api($client, 'PATCH', '/api/web/channels/accounts/'.$theirs->getId(), ['notifications' => true]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->accountOf('u2')?->receivesNotifications());
    }

    public function testUnlinkingRemovesTheAccountAndSomeoneElsesAnswersAsMissing(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $mine = $this->link($user, 'u1');
        $theirs = $this->link(UserFactory::createOne(), 'u2');
        $client->loginUser($user);

        $this->api($client, 'DELETE', '/api/web/channels/accounts/'.$theirs->getId());
        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->accountOf('u2'));

        $this->api($client, 'DELETE', '/api/web/channels/accounts/'.$mine->getId());
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->accountOf('u1'));
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient();
        FakeChannel::reset();
        self::getContainer()->get('cache.app')->clear();
        self::getContainer()->get('cache.rate_limiter')->clear();

        return $client;
    }

    // a real login, not loginUser(): only an interactive login records the proof the 15-minute gate reads
    private function login(KernelBrowser $client): User
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();

        return $user;
    }

    private function token(string $externalId, string $name = '', ?string $parkedText = null): string
    {
        $user = new ExternalUser($externalId, $name);

        return self::getContainer()->get(ChannelLinkTokens::class)->issue(
            FakeChannel::NAME,
            $user,
            null === $parkedText ? null : InboundEvent::message(FakeChannel::NAME, 'e1', $user, 'dm-1', true, $parkedText),
        );
    }

    private function link(User $user, string $externalId, string $name = '', string $channel = FakeChannel::NAME): ChannelAccount
    {
        $account = new ChannelAccount($user, $channel, $externalId, $name);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($account);
        $em->flush();

        return $account;
    }

    private function accountOf(string $externalId): ?ChannelAccount
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(ChannelAccount::class)->findOneBy(['channel' => FakeChannel::NAME, 'externalUserId' => $externalId]);
    }
}
