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

use App\Security\SecretCipher;
use PHPUnit\Framework\TestCase;

final class SecretCipherTest extends TestCase
{
    public function testRoundTripWithAppSecret(): void
    {
        $cipher = new SecretCipher('app-secret');

        $encrypted = $cipher->encrypt('caldav-password');

        self::assertNotSame('caldav-password', $encrypted);
        self::assertSame('caldav-password', $cipher->decrypt($encrypted));
    }

    public function testDedicatedEncryptionKeyTakesPrecedence(): void
    {
        $withKey = new SecretCipher('app-secret', 'dedicated-key');
        $withSecret = new SecretCipher('app-secret');

        $encrypted = $withKey->encrypt('secret');

        self::assertSame('secret', $withKey->decrypt($encrypted));

        // not readable via APP_SECRET
        $this->expectException(\UnexpectedValueException::class);
        $withSecret->decrypt($encrypted);
    }

    public function testNonceMakesEachCiphertextUnique(): void
    {
        $cipher = new SecretCipher('app-secret');

        self::assertNotSame($cipher->encrypt('same'), $cipher->encrypt('same'));
    }

    public function testDecryptRefusesAValueThatIsNotACiphertext(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        (new SecretCipher('app-secret'))->decrypt('plaintext-url');
    }

    public function testDecryptRefusesAValueEncryptedWithAnotherKey(): void
    {
        $encrypted = (new SecretCipher('app-secret', 'key-a'))->encrypt('secret');

        $this->expectException(\UnexpectedValueException::class);

        (new SecretCipher('app-secret', 'key-b'))->decrypt($encrypted);
    }

    public function testAnEmptySecretIsRefused(): void
    {
        $this->expectException(\LogicException::class);

        new SecretCipher('', '');
    }
}
