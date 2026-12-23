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
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ProfileApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testUpdateChangesOnlyTheGivenFields(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password']);

        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Augusta', 'email' => 'augusta@example.test']);

        self::assertResponseIsSuccessful();
        self::assertSame('Augusta Lovelace', $data['user']['name']);
        self::assertSame('augusta@example.test', $data['user']['email']);
    }

    public function testChangingTheEmailNeedsARecentSignInButTheNameDoesNot(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['email' => 'ada@example.test', 'firstName' => 'Ada', 'lastName' => 'Lovelace']));

        $problem = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Augusta', 'email' => 'thief@example.test']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);

        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Augusta', 'email' => 'ada@example.test']);

        self::assertResponseIsSuccessful();
        self::assertSame('Augusta Lovelace', $data['user']['name']);
        self::assertSame('ada@example.test', $data['user']['email']);
    }

    public function testAnotherSpellingOfTheSameEmailIsNotAChange(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['email' => 'ada@example.test']));
        UserFactory::createOne(['email' => 'taken@example.test']);

        // remember-me style session: a real change would answer reauth_required
        $data = $this->api($client, 'PATCH', '/api/web/me', ['email' => 'ADA@example.test']);

        self::assertResponseIsSuccessful();
        self::assertSame('ada@example.test', $data['user']['email']);
        self::assertEmailCount(0);
    }

    public function testANewEmailSignsOutEveryOtherBrowser(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);
        $elsewhere = $client->getCookieJar()->all();
        $client->getCookieJar()->clear();
        // the same browser, so that signing in again is not an alert of its own
        $client->getCookieJar()->set($this->browserCookie($elsewhere));
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);

        $this->api($client, 'PATCH', '/api/web/me', ['email' => 'moved@example.com']);
        self::assertResponseIsSuccessful();
        // the previous address is told, not the new one
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'user@example.com');
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();

        $client->getCookieJar()->clear();
        foreach ($elsewhere as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testEmailChangesAreRateLimitedWhateverTheAddressBecomes(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);

        for ($i = 0; $i < 5; ++$i) {
            $this->api($client, 'PATCH', '/api/web/me', ['email' => \sprintf('user%d@example.com', $i)]);
            self::assertResponseIsSuccessful();
        }
        $this->api($client, 'PATCH', '/api/web/me', ['email' => 'victim@example.com']);

        self::assertResponseStatusCodeSame(429);
        // refused before anything moved, and the rest of the profile is not held back
        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);
        self::assertResponseIsSuccessful();
        self::assertSame('user4@example.com', $data['user']['email']);
    }

    public function testUpdateRefusesAnEmailAlreadyTaken(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'taken@example.test']);
        UserFactory::createOne(['email' => 'me@example.test']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'me@example.test', 'password' => 'password']);

        $data = $this->api($client, 'PATCH', '/api/web/me', ['email' => 'taken@example.test']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('email', $data['violations'][0]['propertyPath']);
    }

    public function testUpdateRefusesAnInvalidEmail(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'PATCH', '/api/web/me', ['email' => 'not-an-email']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('email', $data['violations'][0]['propertyPath']);
    }

    public function testPreferencesAreUpdatedAndClamped(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', [
            'theme' => 'dark',
            'locale' => 'fr',
            'default_tier' => 'fast',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('dark', $data['user']['theme']);
        self::assertSame('fr', $data['user']['locale']);
        self::assertSame('fast', $data['user']['default_tier']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['locale' => '', 'default_tier' => 'removed-tier']);

        self::assertNull($data['user']['locale']);
        self::assertNull($data['user']['default_tier']);
        self::assertSame('dark', $data['user']['theme']);
    }

    public function testTheAssistantSwitchesAreOnByDefaultAndSavedOneByOne(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['theme' => 'dark']);
        self::assertTrue($data['user']['memory_generation']);
        self::assertTrue($data['user']['web_access']);
        self::assertTrue($data['user']['conversation_search']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['web_access' => false]);
        self::assertFalse($data['user']['web_access']);
        self::assertTrue($data['user']['memory_generation']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['memory_generation' => false, 'conversation_search' => false]);
        self::assertFalse($data['user']['memory_generation']);
        self::assertFalse($data['user']['conversation_search']);
        self::assertFalse($data['user']['web_access']);
    }

    public function testTimezoneIsSetExposedAndReset(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['timezone' => 'Europe/Paris']);
        self::assertSame('Europe/Paris', $data['user']['timezone']);

        $me = $this->api($client, 'GET', '/api/web/me');
        self::assertSame('Europe/Paris', $me['user']['timezone']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['theme' => 'dark']);
        self::assertSame('Europe/Paris', $data['user']['timezone']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['timezone' => '']);
        self::assertNull($data['user']['timezone']);
    }

    public function testInstructionsAreSavedTrimmedResetAndCapped(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['instructions' => "  Answer briefly.\n"]);
        self::assertSame('Answer briefly.', $data['user']['instructions']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['theme' => 'dark']);
        self::assertSame('Answer briefly.', $data['user']['instructions']);

        $this->api($client, 'PATCH', '/api/web/me/preferences', ['instructions' => str_repeat('a', 2001)]);
        self::assertResponseStatusCodeSame(422);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['instructions' => '']);
        self::assertNull($data['user']['instructions']);
    }

    public function testNotificationEmailPreferenceDefaultsToFallbackAndIsUpdated(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $me = $this->api($client, 'GET', '/api/web/me');
        self::assertSame('fallback', $me['user']['notification_email']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['notification_email' => 'always']);
        self::assertSame('always', $data['user']['notification_email']);

        $data = $this->api($client, 'PATCH', '/api/web/me/preferences', ['theme' => 'dark']);
        self::assertSame('always', $data['user']['notification_email']);

        $this->api($client, 'PATCH', '/api/web/me/preferences', ['notification_email' => 'sometimes']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testPreferencesRefuseAnUnknownTimezone(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'PATCH', '/api/web/me/preferences', ['timezone' => 'Mars/Olympus']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testPreferencesRefuseAnUnknownLocaleOrTheme(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'PATCH', '/api/web/me/preferences', ['locale' => 'xx']);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'PATCH', '/api/web/me/preferences', ['theme' => 'neon']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testPasswordChange(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['password' => 'old-password']);
        $client->loginUser($user);

        $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'old-password', 'password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->find(User::class, $user->getId());
        self::assertTrue(self::getContainer()->get('security.user_password_hasher')->isPasswordValid($stored, 'brand-new-password'));
        self::assertNotNull($stored->getPasswordChangedAt());
    }

    public function testAnAccountWithoutAPasswordIsFlaggedAndCannotSetOneWithoutARecentSignIn(): void
    {
        $client = self::createClient();
        $user = UserFactory::new()->ssoOnly()->create();
        $client->loginUser($user);

        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);
        self::assertFalse($data['user']['has_password']);

        $data = $this->api($client, 'POST', '/api/web/me/password', ['password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);
    }

    public function testAnAccountWithAPasswordIsFlagged(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);

        self::assertTrue($data['user']['has_password']);
    }

    public function testAFirstPasswordCanBeSetAfterARecentSignIn(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'sso@example.com']);
        // a real sign-in records the proof; the password is then removed behind the session's back
        $this->api($client, 'POST', '/api/web/login', ['username' => 'sso@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE "user" SET password = NULL WHERE id = :id', ['id' => $user->getId()]);

        $this->api($client, 'POST', '/api/web/me/password', ['password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(204);
        $em->clear();
        $stored = $em->find(User::class, $user->getId());
        self::assertTrue($stored->hasPassword());
        self::assertTrue(self::getContainer()->get('security.user_password_hasher')->isPasswordValid($stored, 'brand-new-password'));
    }

    public function testASetPasswordStillNeedsTheCurrentOne(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['password' => 'old-password']));

        $data = $this->api($client, 'POST', '/api/web/me/password', ['password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('current_password', $data['violations'][0]['propertyPath']);
    }

    public function testAPasswordChangeSignsOutEveryOtherBrowser(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com', 'password' => 'old-password']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'old-password', '_remember_me' => true]);
        $elsewhere = $client->getCookieJar()->all();
        $client->getCookieJar()->clear();
        // the same browser, so that signing in again is not an alert of its own
        $client->getCookieJar()->set($this->browserCookie($elsewhere));
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'old-password']);

        $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'old-password', 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'user@example.com');

        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();

        $client->getCookieJar()->clear();
        foreach ($elsewhere as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testThePasswordChangeDateIsExposed(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['password' => 'old-password']));

        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);
        self::assertNull($data['user']['password_changed_at']);

        $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'old-password', 'password' => 'brand-new-password']);
        $data = $this->api($client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);

        self::assertInstanceOf(\DateTimeImmutable::class, \DateTimeImmutable::createFromFormat(\DATE_ATOM, $data['user']['password_changed_at']));
    }

    public function testPasswordChangeRefusesAWrongCurrentPassword(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['password' => 'old-password']));

        $data = $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'wrong', 'password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('current_password', $data['violations'][0]['propertyPath']);
        self::assertEmailCount(0);
    }

    public function testPasswordChangeRefusesAShortPassword(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['password' => 'old-password']));

        $data = $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'old-password', 'password' => 'short']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $data['violations'][0]['propertyPath']);
    }

    public function testUsageReportsTheQuota(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/me/usage');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $data['input_used']);
        self::assertGreaterThan(0, $data['input_quota']);
        self::assertFalse($data['is_exhausted']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $data['reset_date']));
    }

    public function testPasswordChangeAttemptsAreRateLimited(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['password' => 'old-password']));

        for ($i = 0; $i < 5; ++$i) {
            $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'wrong', 'password' => 'brand-new-password']);
            self::assertResponseStatusCodeSame(422);
        }

        $data = $this->api($client, 'POST', '/api/web/me/password', ['current_password' => 'old-password', 'password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $data['code']);
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function browserCookie(array $cookies): Cookie
    {
        foreach ($cookies as $cookie) {
            if ('ada_browser' === $cookie->getName()) {
                return $cookie;
            }
        }

        throw new \LogicException('The sign-in set no browser cookie.');
    }
}
