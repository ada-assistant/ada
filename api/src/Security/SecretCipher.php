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

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Symmetric encryption for secrets at rest (libsodium secretbox). Key derived from
 * ADA_ENCRYPTION_KEY when set, else APP_SECRET. decrypt() refuses anything that is not a
 * ciphertext produced with this key: a silently-returned ciphertext would end up used as a URL.
 */
final readonly class SecretCipher
{
    private string $key;

    public function __construct(
        #[Autowire('%env(APP_SECRET)%')]
        string $appSecret,
        #[Autowire('%env(default::ADA_ENCRYPTION_KEY)%')]
        ?string $encryptionKey = null,
    ) {
        $secret = ('' !== (string) $encryptionKey) ? (string) $encryptionKey : $appSecret;

        if ('' === $secret) {
            throw new \LogicException('No encryption key: set APP_SECRET (or ADA_ENCRYPTION_KEY) in api/.env.local, e.g. with `php -r "echo bin2hex(random_bytes(16));"`.');
        }

        $this->key = sodium_crypto_generichash($secret, '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->key);

        return base64_encode($nonce.$cipher);
    }

    public function decrypt(string $value): string
    {
        $decoded = base64_decode($value, true);

        if (false === $decoded || \strlen($decoded) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \UnexpectedValueException('The value is not an encrypted secret.');
        }

        $nonce = substr($decoded, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);

        if (false === $plaintext) {
            throw new \UnexpectedValueException('The secret cannot be decrypted: wrong key or corrupted value.');
        }

        return $plaintext;
    }
}
