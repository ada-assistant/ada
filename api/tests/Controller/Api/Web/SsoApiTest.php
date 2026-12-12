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
use App\Entity\UserIdentity;
use App\Factory\UserFactory;
use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoIdentity;
use App\Tests\Double\FakeSsoProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SsoApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        FakeSsoProvider::reset();
        FakeSsoProvider::$configured = true;
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        FakeSsoProvider::reset();
        parent::tearDown();
    }

    public function testTheLoginPageListsOnlyTheProvidersThatAreSetUp(): void
    {
        FakeSsoProvider::$configured = false;
        $data = $this->api($this->client, 'GET', '/api/web/login/sso');
        self::assertResponseIsSuccessful();
        self::assertSame([], $data['providers']);

        FakeSsoProvider::$configured = true;
        $data = $this->api($this->client, 'GET', '/api/web/login/sso');

        self::assertSame([['id' => 'fake', 'label' => 'Fake ID', 'icon' => 'lucide:key-round']], $data['providers']);
    }

    public function testStartingWithAnUnknownOrUnconfiguredProviderGoesBackToTheLoginPage(): void
    {
        $this->start('nope');
        self::assertResponseRedirects('/login?sso_error=sso_failed');

        FakeSsoProvider::$configured = false;
        $this->start('fake');
        self::assertResponseRedirects('/login?sso_error=sso_failed');
    }

    public function testASignInLandsOnTheRequestedPageWithASession(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $this->link($user, 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');

        $this->start('fake', ['redirect' => '/profile#security']);
        self::assertResponseRedirects('https://idp.example.test/authorize?state=abc');

        $this->returnFromProvider();
        self::assertResponseRedirects('/profile#security');
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();
    }

    public function testASignInIsListedAsAnSsoSession(): void
    {
        $this->link(UserFactory::createOne(['email' => 'ada@example.test']), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake');
        $this->returnFromProvider();

        $data = $this->api($this->client, 'GET', '/api/web/me/sessions');

        self::assertSame(['sso'], array_column($data['sessions'], 'method'));
    }

    public function testTheSessionListsTheProvidersAnAccountCanConfirmWith(): void
    {
        $user = UserFactory::new()->ssoOnly()->create(['email' => 'sso@example.test']);
        $this->link($user, 'sub-1');
        $this->client->loginUser($user);

        $methods = $this->api($this->client, 'GET', '/api/web/me')['sign_in_methods'];

        self::assertSame(['password' => false, 'passkey' => false, 'sso' => [['id' => 'fake', 'label' => 'Fake ID', 'icon' => 'lucide:key-round']]], $methods);

        FakeSsoProvider::$configured = false;
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/me')['sign_in_methods']['sso']);
    }

    public function testARedirectToAnotherSiteIsIgnored(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');

        foreach (['//evil.test', 'https://evil.test', '/\\evil.test', "/ok\r\nSet-Cookie: a=b"] as $redirect) {
            $this->start('fake', ['redirect' => $redirect]);
            $this->returnFromProvider();

            self::assertResponseRedirects('/');
            $this->client->request('POST', '/api/web/logout', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        }
    }

    public function testRememberMeSetsTheCookie(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');

        $this->start('fake', ['remember' => '1']);
        $this->returnFromProvider();

        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testNoRememberMeCookieWithoutAskingForIt(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');

        $this->start('fake');
        $this->returnFromProvider();

        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testACallbackWithoutAStartedSignInIsRefused(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_invalid_state');
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testACallbackCannotBePlayedTwice(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake');
        $this->returnFromProvider();
        self::assertResponseRedirects('/');
        $this->client->request('POST', '/api/web/logout', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_invalid_state');
    }

    public function testAProviderFailureGoesBackToTheLoginPageKeepingWhereThePersonWasGoing(): void
    {
        FakeSsoProvider::$authenticateError = new SsoException(SsoException::DENIED);
        $this->start('fake', ['redirect' => '/settings', 'reauth' => '1']);

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_denied&redirect=%2Fsettings&reauth=1');
    }

    public function testAStartThatFailsAtTheProviderSaysSoAndLeavesNoAttemptBehind(): void
    {
        FakeSsoProvider::$startError = new SsoException(SsoException::FAILED);
        $this->start('fake');
        self::assertResponseRedirects('/login?sso_error=sso_failed');

        FakeSsoProvider::$startError = null;
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->link(UserFactory::createOne(), 'sub-1');
        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_invalid_state');
    }

    public function testAnUnknownAccountIsRefused(): void
    {
        FakeSsoProvider::$identity = $this->identity('stranger', 'stranger@example.test');
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_unknown_account');
    }

    public function testAnAccountNobodySignsInToYetIsLinkedByAVerifiedEmail(): void
    {
        $user = UserFactory::new()->ssoOnly()->create(['email' => 'ada@example.test']);
        FakeSsoProvider::$identity = $this->identity('sub-9', 'ada@example.test', verified: true);
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/');
        $links = self::getContainer()->get(EntityManagerInterface::class)->getRepository(UserIdentity::class)->findBy(['provider' => 'fake', 'subject' => 'sub-9']);
        self::assertCount(1, $links);
        self::assertSame($user->getId(), $links[0]->getUser()->getId());
    }

    public function testAnAccountThatAlreadySignsInIsNotLinkedByEmail(): void
    {
        // anyone may have typed this address in their profile: the owner of the account attaches the identity
        UserFactory::createOne(['email' => 'ada@example.test']);
        FakeSsoProvider::$identity = $this->identity('sub-9', 'ada@example.test', verified: true);
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_link_required');
        self::assertSame([], $this->em()->getRepository(UserIdentity::class)->findAll());
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnUnverifiedEmailLinksNothing(): void
    {
        UserFactory::createOne(['email' => 'ada@example.test']);
        FakeSsoProvider::$identity = $this->identity('sub-9', 'ada@example.test', verified: false);
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_email_unverified');
    }

    public function testABlockedAccountIsRefused(): void
    {
        $this->link(UserFactory::createOne(['isBlocked' => true]), 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_blocked');
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnAccountCreatedBySsoHasNoPasswordAndTheNamesOfTheProvider(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = $this->identity('new-sub', 'new@example.test', verified: true, first: 'Grace', last: 'Hopper');
        $this->start('fake');

        $this->returnFromProvider();

        self::assertResponseRedirects('/');
        $data = $this->api($this->client, 'GET', '/api/web/me');
        self::assertSame('new@example.test', $data['user']['email']);
        self::assertSame('Grace Hopper', $data['user']['name']);
        self::assertFalse($data['user']['has_password']);
    }

    public function testARecentSsoSignInIsEnoughToDeleteAnAccountWithoutAPassword(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = $this->identity('new-sub', 'new@example.test', verified: true, authTime: time() - 30);
        $this->start('fake');
        $this->returnFromProvider();

        $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(204);
    }

    public function testAnOldSsoSignInHasToBeRepeatedBeforeDeletingTheAccount(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = $this->identity('new-sub', 'new@example.test', verified: true, authTime: time() - 7200);
        $this->start('fake');
        $this->returnFromProvider();

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    public function testASignInTheProviderDoesNotDateIsNotARecentOne(): void
    {
        $user = UserFactory::new()->ssoOnly()->create();
        $this->link($user, 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake');
        $this->returnFromProvider();

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    public function testAReauthenticationTheProviderDoesNotDateIsARecentSignIn(): void
    {
        $user = UserFactory::new()->ssoOnly()->create();
        $this->link($user, 'sub-1');
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake', ['reauth' => '1']);
        $this->returnFromProvider();

        $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(204);
    }

    public function testAReauthenticationAnsweredByAnotherAccountDoesNotSwapTheSession(): void
    {
        $current = UserFactory::createOne(['email' => 'current@example.test']);
        $other = UserFactory::createOne(['email' => 'other@example.test']);
        $this->link($other, 'sub-other');
        $this->client->loginUser($current);
        FakeSsoProvider::$identity = $this->identity('sub-other');
        $this->start('fake', ['reauth' => '1']);

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_failed&reauth=1');
        $data = $this->api($this->client, 'GET', '/api/web/me');
        self::assertSame('current@example.test', $data['user']['email']);
    }

    public function testAReauthenticationAnsweredByAnUnknownIdentityCreatesNothing(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        $this->client->loginUser(UserFactory::createOne(['email' => 'current@example.test']));
        FakeSsoProvider::$identity = $this->identity('stranger', 'stranger@example.test', verified: true);
        $this->start('fake', ['reauth' => '1']);

        $this->returnFromProvider();

        self::assertResponseRedirects('/login?sso_error=sso_failed&reauth=1');
        self::assertSame([], $this->em()->getRepository(UserIdentity::class)->findAll());
        self::assertCount(1, $this->em()->getRepository(User::class)->findAll());
    }

    public function testAnIdentityIsAttachedFromTheProfile(): void
    {
        $user = $this->signIn();
        // no e-mail needed: the account itself says the identity is its own
        FakeSsoProvider::$identity = $this->identity('sub-7');

        $data = $this->api($this->client, 'POST', '/api/web/me/identities/fake/link');
        self::assertResponseIsSuccessful();
        self::assertSame('https://idp.example.test/authorize?state=abc', $data['authorization_url']);
        // the person proves themselves at the provider, whatever session it holds
        self::assertSame([true], FakeSsoProvider::$reauthSeen);

        $this->returnFromProvider();

        self::assertResponseRedirects('/profile#security');
        $links = $this->em()->getRepository(UserIdentity::class)->findBy(['provider' => 'fake', 'subject' => 'sub-7']);
        self::assertCount(1, $links);
        self::assertSame($user->getId(), $links[0]->getUser()->getId());
        $data = $this->api($this->client, 'GET', '/api/web/me');
        self::assertSame('owner@example.test', $data['user']['email']);
    }

    public function testAnIdentityOfAnotherAccountCannotBeAttached(): void
    {
        $this->link(UserFactory::createOne(), 'sub-other');
        $this->signIn();
        FakeSsoProvider::$identity = $this->identity('sub-other');
        $this->api($this->client, 'POST', '/api/web/me/identities/fake/link');

        $this->returnFromProvider();

        self::assertResponseRedirects('/profile?sso_error=sso_identity_taken#security');
        $data = $this->api($this->client, 'GET', '/api/web/me');
        self::assertSame('owner@example.test', $data['user']['email']);
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/me/identities')['identities']);
    }

    public function testAttachingIsNotAnsweredInAnotherAccountsSession(): void
    {
        $this->signIn();
        FakeSsoProvider::$identity = $this->identity('sub-7');
        $this->api($this->client, 'POST', '/api/web/me/identities/fake/link');
        $this->client->loginUser(UserFactory::createOne());

        $this->returnFromProvider();

        self::assertResponseRedirects('/profile?sso_error=sso_invalid_state#security');
        self::assertSame([], $this->em()->getRepository(UserIdentity::class)->findAll());
    }

    public function testAttachingNeedsARecentSignIn(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $problem = $this->api($this->client, 'POST', '/api/web/me/identities/fake/link');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertSame([], FakeSsoProvider::$reauthSeen);
    }

    public function testAttachingNeedsASessionAndAProviderThatIsSetUp(): void
    {
        $this->api($this->client, 'POST', '/api/web/me/identities/fake/link');
        self::assertResponseStatusCodeSame(401);

        $this->signIn();
        $this->api($this->client, 'POST', '/api/web/me/identities/nope/link');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAttachingIsRefusedToARequestFromAnotherSite(): void
    {
        $this->signIn();

        $this->client->request('POST', '/api/web/me/identities/fake/link', server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], FakeSsoProvider::$reauthSeen);
    }

    public function testAReauthenticationAnsweredByTheSameAccountIsAccepted(): void
    {
        $current = UserFactory::createOne();
        $this->link($current, 'sub-1');
        $this->client->loginUser($current);
        FakeSsoProvider::$identity = $this->identity('sub-1');
        $this->start('fake', ['reauth' => '1']);

        $this->returnFromProvider();

        self::assertResponseRedirects('/');
    }

    public function testAReauthenticationIsPassedToTheProvider(): void
    {
        $this->start('fake', ['reauth' => '1']);
        $this->start('fake');

        self::assertSame([true, false], FakeSsoProvider::$reauthSeen);
    }

    public function testTooManyStartsAreThrottled(): void
    {
        $ip = '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
        for ($i = 0; $i < 20; ++$i) {
            $this->start('fake', server: ['REMOTE_ADDR' => $ip]);
            self::assertResponseRedirects('https://idp.example.test/authorize?state=abc');
        }

        $this->start('fake', server: ['REMOTE_ADDR' => $ip]);

        self::assertResponseRedirects('/login?sso_error=sso_throttled');
    }

    public function testIdentitiesAreListedAndDetached(): void
    {
        $user = $this->signIn();
        $link = $this->link($user, 'sub-1', 'ada@idp.test');

        $data = $this->api($this->client, 'GET', '/api/web/me/identities');
        self::assertCount(1, $data['identities']);
        self::assertSame('fake', $data['identities'][0]['provider']);
        self::assertSame('Fake ID', $data['identities'][0]['provider_label']);
        self::assertSame('ada@idp.test', $data['identities'][0]['email']);

        // the account has a password: the identity can go
        $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$link->getId());
        self::assertResponseStatusCodeSame(204);
        $data = $this->api($this->client, 'GET', '/api/web/me/identities');
        self::assertSame([], $data['identities']);
    }

    public function testTheLastWayToSignInCannotBeDetached(): void
    {
        $user = UserFactory::new()->ssoOnly()->create();
        $link = $this->link($user, 'sub-1');
        $this->signInThroughSso('sub-1');

        $problem = $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$link->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertSame('last_login_method', $problem['code']);
    }

    public function testAnIdentityCanGoWhenAnotherOneRemains(): void
    {
        $user = UserFactory::new()->ssoOnly()->create();
        $first = $this->link($user, 'sub-1');
        $this->link($user, 'sub-2');
        $this->signInThroughSso('sub-2');

        $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$first->getId());

        self::assertResponseStatusCodeSame(204);
    }

    public function testDetachingNeedsARecentSignIn(): void
    {
        $user = UserFactory::createOne();
        $link = $this->link($user, 'sub-1');
        $this->client->loginUser($user);

        $problem = $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$link->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertCount(1, $this->em()->getRepository(UserIdentity::class)->findAll());
    }

    public function testSomeoneElsesIdentityCannotBeDetached(): void
    {
        $link = $this->link(UserFactory::createOne(), 'sub-1');
        $this->client->loginUser(UserFactory::createOne());

        $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$link->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testIdentitiesNeedASession(): void
    {
        $this->api($this->client, 'GET', '/api/web/me/identities');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function start(string $provider, array $query = [], array $server = []): void
    {
        $server += ['REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)];
        $this->client->request('GET', '/api/web/login/sso/'.$provider.([] === $query ? '' : '?'.http_build_query($query)), server: $server);
    }

    private function returnFromProvider(string $provider = 'fake'): void
    {
        $this->client->request('GET', '/api/web/login/sso/'.$provider.'/callback?code=c&state=abc');
    }

    private function signIn(): User
    {
        $user = UserFactory::createOne(['email' => 'owner@example.test']);
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'owner@example.test', 'password' => 'password']);
        self::assertResponseIsSuccessful();

        return $user;
    }

    private function signInThroughSso(string $subject): void
    {
        FakeSsoProvider::$identity = $this->identity($subject, authTime: time());
        $this->start('fake');
        $this->returnFromProvider();
        self::assertResponseRedirects('/');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function identity(string $subject, ?string $email = null, bool $verified = false, ?string $first = null, ?string $last = null, ?int $authTime = null): SsoIdentity
    {
        return new SsoIdentity('fake', $subject, $email, $verified, $first, $last, $authTime);
    }

    private function link(User $user, string $subject, ?string $email = null): UserIdentity
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $link = new UserIdentity($em->getReference(User::class, $user->getId()), 'fake', $subject, $email);
        $em->persist($link);
        $em->flush();

        return $link;
    }
}
