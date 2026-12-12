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

use App\Entity\Passkey;
use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A whole registration ceremony, played by a software authenticator: the bundle answers every
 * failure of it with the same 401, so only a real credential proves the route still takes one.
 */
#[ResetDatabase]
#[Group('postgres')]
final class PasskeyRegistrationTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testAPasskeyIsRegisteredAndStored(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);

        $options = $this->api($client, 'POST', '/api/web/profile/passkeys/register/options', []);
        self::assertResponseIsSuccessful();

        $this->api($client, 'POST', '/api/web/profile/passkeys/register', self::attest($options, 'https://localhost'));

        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());
        $passkeys = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Passkey::class)->findAll();
        self::assertCount(1, $passkeys);
        self::assertSame($user->getId(), $passkeys[0]->getUser()?->getId());
    }

    public function testARefusedRegistrationSaysNothingOfItsCauseAndStoresNothing(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        $options = $this->api($client, 'POST', '/api/web/profile/passkeys/register/options', []);

        $problem = $this->api($client, 'POST', '/api/web/profile/passkeys/register', self::attest($options, 'https://elsewhere.example'));

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertSame('passkey_registration_failed', $problem['code']);
        self::assertStringNotContainsStringIgnoringCase('origin', (string) $client->getResponse()->getContent());
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Passkey::class)->count());
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function attest(array $options, string $origin): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
        self::assertNotFalse($key);
        $ec = openssl_pkey_get_details($key)['ec'];
        $coseKey = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($ec['x'], 32, "\0", \STR_PAD_LEFT)."\x22\x58\x20".str_pad($ec['y'], 32, "\0", \STR_PAD_LEFT);

        $credentialId = random_bytes(16);
        // rp id hash, flags (present, verified, attested credential), counter, aaguid, credential
        $authData = hash('sha256', $options['rp']['id'], true)."\x45".pack('N', 0).str_repeat("\0", 16).pack('n', \strlen($credentialId)).$credentialId.$coseKey;
        $attestationObject = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".\chr(\strlen($authData)).$authData;
        $clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        return [
            'id' => self::base64Url($credentialId),
            'rawId' => self::base64Url($credentialId),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => new \stdClass(),
            'response' => [
                'clientDataJSON' => self::base64Url($clientData),
                'attestationObject' => self::base64Url($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
