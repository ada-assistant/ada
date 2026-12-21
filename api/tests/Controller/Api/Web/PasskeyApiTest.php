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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PasskeyApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/passkeys');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListIsScopedToTheUserAndCarriesNoCredentialMaterial(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->createPasskey($user, 'Laptop');
        $this->createPasskey(UserFactory::createOne(), 'Not mine');

        $data = $this->api($client, 'GET', '/api/web/passkeys');
        $body = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertSame(['Laptop'], array_column($data['passkeys'], 'label'));
        self::assertSame(['id', 'label', 'created_at', 'last_used_at'], array_keys($data['passkeys'][0]));
        self::assertStringNotContainsString('public-key', $body);
    }

    public function testAPasskeyIsRenamedAndAnEmptyLabelClearsIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $passkey = $this->createPasskey($user, 'Laptop');

        $data = $this->api($client, 'PATCH', '/api/web/passkeys/'.$passkey->getId(), ['label' => '  Phone ']);
        self::assertResponseIsSuccessful();
        self::assertSame('Phone', $data['label']);

        $data = $this->api($client, 'PATCH', '/api/web/passkeys/'.$passkey->getId(), ['label' => '']);
        self::assertNull($data['label']);

        $this->api($client, 'PATCH', '/api/web/passkeys/'.$passkey->getId(), ['label' => str_repeat('a', 101)]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAPasskeyIsDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        $id = $this->createPasskey($user)->getId();

        $this->api($client, 'DELETE', '/api/web/passkeys/'.$id);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(Passkey::class, $id));
    }

    public function testDeletingAPasskeyNeedsARecentSignIn(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $id = $this->createPasskey($user)->getId();

        $problem = $this->api($client, 'DELETE', '/api/web/passkeys/'.$id);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(Passkey::class, $id));
    }

    public function testTheLastWayToSignInCannotBeDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        $id = $this->createPasskey($user)->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE "user" SET password = NULL WHERE id = ?', [$user->getId()]);
        $em->clear();

        $problem = $this->api($client, 'DELETE', '/api/web/passkeys/'.$id);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('last_login_method', $problem['code']);
    }

    public function testRegisteringAPasskeyNeedsARecentSignIn(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $problem = $this->api($client, 'POST', '/api/web/profile/passkeys/register/options', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);

        // the router decodes a path before matching it: an escaped letter reaches the same route
        $problem = $this->api($client, 'POST', '/api/web/profile/p%61sskeys/register/options', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersPasskeyIsForbidden(string $method): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $passkey = $this->createPasskey(UserFactory::createOne());

        $this->api($client, $method, '/api/web/passkeys/'.$passkey->getId(), 'PATCH' === $method ? ['label' => 'x'] : null);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'rename' => ['PATCH'];
        yield 'delete' => ['DELETE'];
    }

    private function createPasskey(User $user, ?string $label = null): Passkey
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $passkey = Passkey::fromCredentialRecord(CredentialRecord::create(
            random_bytes(16),
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::v4(),
            random_bytes(32),
            (string) $user->getId(),
            0,
        ), $user);
        $passkey->setLabel($label);
        $em->persist($passkey);
        $em->flush();

        return $passkey;
    }
}
