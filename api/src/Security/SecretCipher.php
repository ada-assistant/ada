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
 * Symmetric encryption for secrets at rest (libsodium secretbox) with a key ring: new values are written with
 * the current key (ADA_ENCRYPTION_KEY, else APP_SECRET) as "v1:<key id>:<base64>"; the previous keys
 * (ADA_ENCRYPTION_KEY_PREVIOUS, comma-separated) only read. A value without prefix predates the key ring and is
 * tried against every key. decrypt() refuses anything no key reads: a silently-returned ciphertext would end up
 * used as a URL.
 */
final readonly class SecretCipher
{
    private const string PREFIX = 'v1:';

    private string $currentId;

    private bool $appSecretFallback;

    /** @var array<array-key, string> derived keys by id, the current one first; php makes an int of an id made of digits */
    private array $keys;

    public function __construct(
        #[Autowire('%env(APP_SECRET)%')]
        string $appSecret,
        #[Autowire('%env(default::ADA_ENCRYPTION_KEY)%')]
        ?string $encryptionKey = null,
        #[Autowire('%env(default::ADA_ENCRYPTION_KEY_PREVIOUS)%')]
        ?string $previousKeys = null,
    ) {
        $this->appSecretFallback = '' === (string) $encryptionKey;
        $secret = $this->appSecretFallback ? $appSecret : (string) $encryptionKey;

        if ('' === $secret) {
            throw new \LogicException('No encryption key: set APP_SECRET (or ADA_ENCRYPTION_KEY) in api/.env.local, e.g. with `php -r "echo bin2hex(random_bytes(16));"`.');
        }

        $secrets = [$secret];
        foreach (explode(',', (string) $previousKeys) as $previous) {
            if ('' !== ($previous = trim($previous))) {
                $secrets[] = $previous;
            }
        }

        $keys = [];
        foreach ($secrets as $candidate) {
            $key = sodium_crypto_generichash($candidate, '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            $id = substr(bin2hex(sodium_crypto_generichash('ada-key-id', $key)), 0, 8);

            if (isset($keys[$id])) {
                throw new \LogicException(\sprintf('The encryption key ring holds key %s twice: remove the duplicate from ADA_ENCRYPTION_KEY_PREVIOUS.', $id));
            }

            $keys[$id] = $key;
        }

        $this->keys = $keys;
        $this->currentId = (string) array_key_first($keys);
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->keys[$this->currentId]);

        return self::PREFIX.$this->currentId.':'.base64_encode($nonce.$cipher);
    }

    public function decrypt(string $value): string
    {
        $keyId = $this->keyIdOf($value);
        $payload = null === $keyId ? $value : substr($value, \strlen(self::PREFIX) + \strlen($keyId) + 1);

        $decoded = base64_decode($payload, true);

        if (false === $decoded || \strlen($decoded) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \UnexpectedValueException('The value is not an encrypted secret.');
        }

        $nonce = substr($decoded, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        if (null !== $keyId && !isset($this->keys[$keyId])) {
            throw new \UnexpectedValueException(\sprintf('The secret was encrypted with key %s, which is not in the key ring.', $keyId));
        }

        foreach (null === $keyId ? $this->keys : [$this->keys[$keyId]] as $key) {
            $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $key);

            if (false !== $plaintext) {
                return $plaintext;
            }
        }

        throw new \UnexpectedValueException('The secret cannot be decrypted: wrong key or corrupted value.');
    }

    /** the id of the key a value was written with, null for a value that predates the key ring */
    public function keyIdOf(string $value): ?string
    {
        return 1 === preg_match('/^v1:([0-9a-f]{8}):/', $value, $m) ? $m[1] : null;
    }

    public function needsRotation(string $value): bool
    {
        return $this->currentId !== $this->keyIdOf($value);
    }

    public function currentKeyId(): string
    {
        return $this->currentId;
    }

    /** @return list<string> */
    public function previousKeyIds(): array
    {
        return array_map(strval(...), \array_slice(array_keys($this->keys), 1));
    }

    public function usesAppSecretFallback(): bool
    {
        return $this->appSecretFallback;
    }
}
