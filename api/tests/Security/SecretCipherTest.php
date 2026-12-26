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

    public function testNewValuesCarryTheIdOfTheirKey(): void
    {
        $cipher = new SecretCipher('app-secret', 'key-a');

        $encrypted = $cipher->encrypt('secret');

        self::assertMatchesRegularExpression('/^v1:[0-9a-f]{8}:/', $encrypted);
        self::assertSame($cipher->currentKeyId(), $cipher->keyIdOf($encrypted));
        self::assertFalse($cipher->needsRotation($encrypted));
    }

    public function testAValueWrittenBeforeTheKeyRingStillReads(): void
    {
        // the format of 0.5: base64(nonce.cipher), no prefix
        $key = sodium_crypto_generichash('app-secret', '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $legacy = base64_encode($nonce.sodium_crypto_secretbox('old-secret', $nonce, $key));
        $cipher = new SecretCipher('app-secret');

        self::assertNull($cipher->keyIdOf($legacy));
        self::assertSame('old-secret', $cipher->decrypt($legacy));
        self::assertTrue($cipher->needsRotation($legacy));
    }

    public function testAPreviousKeyReadsWhatTheCurrentOneCannot(): void
    {
        $old = new SecretCipher('app-secret', 'key-a');
        $new = new SecretCipher('app-secret', 'key-b', 'key-a');
        $encrypted = $old->encrypt('secret');

        self::assertSame('secret', $new->decrypt($encrypted));
        self::assertTrue($new->needsRotation($encrypted));
        self::assertSame([$old->currentKeyId()], $new->previousKeyIds());
        self::assertFalse($new->needsRotation($new->encrypt($new->decrypt($encrypted))));
    }

    public function testAPreviousKeyAlsoReadsALegacyValue(): void
    {
        $key = sodium_crypto_generichash('app-secret', '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $legacy = base64_encode($nonce.sodium_crypto_secretbox('old-secret', $nonce, $key));

        // the first rotation of an installation that ran on APP_SECRET
        $cipher = new SecretCipher('app-secret', 'dedicated', ' ,app-secret');

        self::assertSame('old-secret', $cipher->decrypt($legacy));
    }

    public function testAnIdThatIsNotInTheRingIsNamedWithoutTheValue(): void
    {
        $encrypted = (new SecretCipher('app-secret', 'key-a'))->encrypt('very-secret-value');
        $ring = new SecretCipher('app-secret', 'key-b');

        try {
            $ring->decrypt($encrypted);
            self::fail('The value must not be readable.');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString((new SecretCipher('app-secret', 'key-a'))->currentKeyId(), $e->getMessage());
            self::assertStringNotContainsString('very-secret-value', $e->getMessage());
        }
    }

    public function testATamperedValueIsRefused(): void
    {
        $cipher = new SecretCipher('app-secret');
        $encrypted = $cipher->encrypt('secret');
        $tampered = substr($encrypted, 0, -6).('AAAAA=' === substr($encrypted, -6) ? 'BBBBB=' : 'AAAAA=');

        $this->expectException(\UnexpectedValueException::class);

        $cipher->decrypt($tampered);
    }

    public function testTheSameKeyTwiceInTheRingIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/twice/');

        new SecretCipher('app-secret', 'key-a', 'key-b,key-a');
    }

    // PHP turns an array key made of digits into an int; "numeric-id-64" derives the key id 10218857
    public function testAKeyWhoseIdIsOnlyDigitsWorksAsAnyOther(): void
    {
        $current = new SecretCipher('app-secret', 'numeric-id-64');
        $encrypted = $current->encrypt('secret');

        self::assertSame('10218857', $current->currentKeyId());
        self::assertSame('secret', $current->decrypt($encrypted));
        self::assertFalse($current->needsRotation($encrypted));

        $rotated = new SecretCipher('app-secret', 'newer', 'numeric-id-64');

        self::assertSame(['10218857'], $rotated->previousKeyIds());
        self::assertSame('secret', $rotated->decrypt($encrypted));
    }

    public function testTheFallbackOnAppSecretIsReported(): void
    {
        self::assertTrue((new SecretCipher('app-secret'))->usesAppSecretFallback());
        self::assertTrue((new SecretCipher('app-secret', ''))->usesAppSecretFallback());
        self::assertFalse((new SecretCipher('app-secret', 'dedicated'))->usesAppSecretFallback());
    }
}
