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

use App\Entity\Passkey;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Media\VoiceSettings;
use App\Tests\Double\StaticConfigStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AuthApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testLoginReturnsTheUser(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);

        $data = $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ada@example.test', $data['user']['email']);
        self::assertSame('Ada Lovelace', $data['user']['name']);
        self::assertSame('system', $data['user']['theme']);
    }

    public function testTheEmailIsMatchedWhateverItsCase(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'Ada@Example.test']);

        $data = $this->api($client, 'POST', '/api/web/login', ['username' => 'ADA@example.TEST', 'password' => 'password']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ada@example.test', $data['user']['email']);
    }

    public function testAWrongPasswordIsRefusedWithAJson401(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'nope']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testAnAccountWithoutAPasswordCannotSignInWithOne(): void
    {
        $client = self::createClient();
        UserFactory::new()->ssoOnly()->create(['email' => 'sso@example.test']);

        foreach (['', 'password'] as $attempt) {
            $this->api($client, 'POST', '/api/web/login', ['username' => 'sso@example.test', 'password' => $attempt]);

            self::assertResponseStatusCodeSame(401);
        }
    }

    public function testLoginIsThrottledAfterRepeatedFailures(): void
    {
        $client = self::createClient();
        $ip = '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
        $email = 'throttled-'.bin2hex(random_bytes(4)).'@example.test';
        UserFactory::createOne(['email' => $email]);

        for ($i = 0; $i < 5; ++$i) {
            $this->api($client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'nope'], ['REMOTE_ADDR' => $ip]);
            self::assertResponseStatusCodeSame(401);
        }

        $this->api($client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password'], ['REMOTE_ADDR' => $ip]);

        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('Too many failed login attempts', (string) $client->getResponse()->getContent());
    }

    public function testRememberMeInTheBodySetsTheCookie(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password', '_remember_me' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertNotNull($client->getCookieJar()->get('REMEMBERME'));
    }

    public function testMeIsAnonymous401ThenOkOnceLoggedIn(): void
    {
        $client = self::createClient();

        $data = $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $data['code']);

        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $client->loginUser($user);
        $data = $this->api($client, 'GET', '/api/web/me');

        self::assertResponseIsSuccessful();
        self::assertSame('ada@example.test', $data['user']['email']);
        self::assertSame([\sprintf('user/%d', $user->getId())], $data['mercure']['topics']);
        self::assertSame([\sprintf('user/%d/conversation/:id/events', $user->getId())], $data['mercure']['patterns']);
        self::assertTrue($data['passkey_prompt_eligible']);
        self::assertSame($_ENV['VAPID_PUBLIC_KEY'], $data['vapid_public_key']);
        // no voice model in the suite's configuration: the interface shows neither control
        self::assertSame(['dictation' => false, 'dictation_max_seconds' => 120, 'dictation_external' => false, 'read_aloud' => false, 'read_aloud_external' => false], $data['features']);
    }

    public function testMeSaysWhatTheVoiceModelsAllow(): void
    {
        $client = self::createClient();
        self::getContainer()->set(VoiceSettings::class, new VoiceSettings(new StaticConfigStore([
            'platforms' => ['p' => ['base_url' => 'https://x']],
            'models' => [
                'whisper' => ['platform' => 'p', 'model' => 'whisper-1', 'modalities' => ['input' => ['audio']]],
                'tts' => ['platform' => 'p', 'model' => 'tts', 'modalities' => ['output' => ['audio']], 'privacy' => 'private'],
            ],
            'advanced' => ['voice' => ['max_seconds' => 90, 'read_aloud' => true]],
        ])));
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/me');

        self::assertSame(['dictation' => true, 'dictation_max_seconds' => 90, 'dictation_external' => true, 'read_aloud' => true, 'read_aloud_external' => false], $data['features']);
    }

    public function testMePostsTheMercureCookieWithAnExpiry(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $this->api($client, 'GET', '/api/web/me');

        $cookies = array_filter($client->getResponse()->headers->getCookies(), static fn ($c) => '__Secure-mercure_access_token' === $c->getName());
        self::assertCount(1, $cookies);
        $cookie = array_values($cookies)[0];
        self::assertTrue($cookie->isHttpOnly());

        $payload = json_decode(base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
        self::assertGreaterThan(time() + 11 * 3600, $payload['exp']);
        self::assertSame('ada', $payload['iss']);
        self::assertSame(
            [
                ['match' => \sprintf('user/%d', $user->getId())],
                ['match' => \sprintf('user/%d/conversation/:id/events', $user->getId()), 'match_type' => 'urlpattern'],
            ],
            $payload['authorization_details'][0]['topics'],
        );
    }

    public function testAUserWithAPasskeyIsNotPromptedToAddOne(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $this->createPasskey($user);
        $client->loginUser($user);

        $data = $this->api($client, 'GET', '/api/web/me');

        self::assertFalse($data['passkey_prompt_eligible']);
    }

    public function testLogoutEndsTheSession(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'POST', '/api/web/logout');
        self::assertResponseStatusCodeSame(204);
        $cleared = array_filter($client->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => str_contains($cookie->getName(), 'mercure') && $cookie->isCleared());
        self::assertCount(1, $cleared, 'the Mercure subscriber cookie goes with the session');

        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnUnsafeRequestWithoutOriginInformationIsRefused(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test']);

        $client->request('POST', '/api/web/login', content: json_encode(['username' => 'ada@example.test', 'password' => 'password']), server: ['CONTENT_TYPE' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('csrf', json_decode((string) $client->getResponse()->getContent(), true)['code']);
    }

    private function createPasskey(User $user): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $record = CredentialRecord::create(random_bytes(16), 'public-key', ['internal'], 'none', EmptyTrustPath::create(), Uuid::v4(), random_bytes(32), (string) $user->getId(), 0);
        $em->persist(Passkey::fromCredentialRecord($record, $user));
        $em->flush();
    }
}
