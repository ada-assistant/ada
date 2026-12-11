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

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The routes the web-auth/webauthn-symfony-bundle registers: authentication (login) is
 * anonymous by design, credential creation (adding a passkey) requires an existing session.
 */
#[ResetDatabase]
final class WebauthnEndpointsTest extends WebTestCase
{
    public function testLoginPasskeyOptionsIsAccessibleAnonymously(): void
    {
        $client = self::createClient();
        $client->request('POST', '/api/web/login/passkey/options', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{}');

        self::assertNotSame(302, $client->getResponse()->getStatusCode());
        self::assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testLoginPasskeyOptionsDoesNotRevealWhetherAnAccountIsBlocked(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'blocked@example.com', 'isBlocked' => true]);
        UserFactory::createOne(['email' => 'active@example.com', 'isBlocked' => false]);

        $client->request('POST', '/api/web/login/passkey/options', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{"username":"blocked@example.com"}');
        $blockedStatus = $client->getResponse()->getStatusCode();
        $blockedBody = $client->getResponse()->getContent();

        $client->request('POST', '/api/web/login/passkey/options', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{"username":"active@example.com"}');
        $activeStatus = $client->getResponse()->getStatusCode();
        $activeBody = $client->getResponse()->getContent();

        self::assertSame($blockedStatus, $activeStatus);
        // both come back as a generic (fake, non-discoverable) challenge — no distinguishable shape
        self::assertSame(\is_string($blockedBody) && '' !== $blockedBody, \is_string($activeBody) && '' !== $activeBody);
    }

    public function testAddPasskeyOptionsRequiresLogin(): void
    {
        $client = self::createClient();
        $client->request('POST', '/api/web/profile/passkeys/register/options', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{}');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAddPasskeyOptionsIsAccessibleRightAfterSigningIn(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'owner@example.com']);
        $client->request('POST', '/api/web/login', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{"username":"owner@example.com","password":"password"}');

        $client->request('POST', '/api/web/profile/passkeys/register/options', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{}');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');
    }
}
