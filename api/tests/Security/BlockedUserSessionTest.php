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

namespace App\Tests\Security;

use App\Entity\User;
use App\Entity\WebSession;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class BlockedUserSessionTest extends WebTestCase
{
    public function testBlockingAnAccountClosesItsOpenSession(): void
    {
        $client = self::createClient();
        $this->login($client, rememberMe: false);

        $client->request('GET', '/api/web/me');
        self::assertResponseStatusCodeSame(200);

        $this->block();
        $client->request('GET', '/api/web/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(WebSession::class)->count());
        // the browser must not keep listening to the user's topics until its subscriber token expires
        $mercure = array_values(array_filter($client->getResponse()->headers->getCookies(), static fn (Cookie $cookie) => '__Secure-mercure_access_token' === $cookie->getName()));
        self::assertCount(1, $mercure);
        self::assertTrue($mercure[0]->isCleared());
    }

    public function testARememberMeCookieDoesNotBringABlockedAccountBack(): void
    {
        $client = self::createClient();
        $this->login($client, rememberMe: true);
        self::assertNotNull($client->getCookieJar()->get('REMEMBERME'));

        $this->block();
        $client->request('GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    private function login(KernelBrowser $client, bool $rememberMe): void
    {
        UserFactory::createOne(['email' => 'user@example.com', 'password' => 'correct-password']);

        $client->request('POST', '/api/web/login', content: json_encode(['username' => 'user@example.com', 'password' => 'correct-password', '_remember_me' => $rememberMe], \JSON_THROW_ON_ERROR), server: [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'CONTENT_TYPE' => 'application/json',
        ]);
        self::assertResponseStatusCodeSame(200);
    }

    private function block(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'user@example.com']);
        \assert($user instanceof User);

        $user->setIsBlocked(true);
        $em->flush();
    }
}
