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

namespace App\Backup;

/**
 * Encrypts an archive as it is written (libsodium secretstream, XChaCha20-Poly1305, 64 KiB blocks) with a key stretched
 * from a passphrase. The header in clear holds the magic, the salt and the cost; the last block carries the final tag, so
 * an archive cut short is refused instead of read as a smaller one. It is not the key of the secrets in the database:
 * losing one must not lose both.
 */
final readonly class ArchiveCipher
{
    public const string MAGIC = "ADAENC1\n";
    public const int BLOCK = 65536;

    // read from an archive that is not trusted: a header must not make the restoration allocate gigabytes
    private const int MAX_OPS = 10;
    private const int MAX_MEM = 1 << 30;
    private const int MIN_MEM = 8 << 20;

    public function __construct(
        private int $opsLimit = \SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
        private int $memLimit = \SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
    ) {
    }

    public function isEncrypted(string $path): bool
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return false;
        }
        $magic = fread($handle, \strlen(self::MAGIC));
        fclose($handle);

        return self::MAGIC === $magic;
    }

    public function encrypting(ByteSink $inner, string $passphrase): ByteSink
    {
        $salt = random_bytes(\SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = sodium_crypto_pwhash(\SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $this->opsLimit, $this->memLimit, \SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);

        $inner->write(self::MAGIC.$salt.pack('NN', $this->opsLimit, $this->memLimit).$header);

        return new EncryptingSink($inner, $state);
    }

    public function decrypting(ByteSource $inner, string $passphrase): ByteSource
    {
        $header = self::readAll($inner, \strlen(self::MAGIC) + \SODIUM_CRYPTO_PWHASH_SALTBYTES + 8 + \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (!str_starts_with($header, self::MAGIC)) {
            throw new BackupException('This archive is not encrypted by Ada.');
        }

        $offset = \strlen(self::MAGIC);
        $salt = substr($header, $offset, \SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $offset += \SODIUM_CRYPTO_PWHASH_SALTBYTES;
        /** @var array{ops: int, mem: int} $cost */
        $cost = unpack('Nops/Nmem', substr($header, $offset, 8));
        $streamHeader = substr($header, $offset + 8);

        if ($cost['ops'] < 1 || $cost['ops'] > self::MAX_OPS || $cost['mem'] < self::MIN_MEM || $cost['mem'] > self::MAX_MEM) {
            throw new BackupException('The header of the archive asks for an unreasonable key derivation: it is not trusted.');
        }

        $key = sodium_crypto_pwhash(\SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $cost['ops'], $cost['mem'], \SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $key);
        sodium_memzero($key);

        return new DecryptingSource($inner, $state);
    }

    /** @internal reads exactly $length bytes, or what is left when $partialAtEnd */
    public static function readAll(ByteSource $source, int $length, bool $partialAtEnd = false): string
    {
        $data = '';
        while (\strlen($data) < $length) {
            $chunk = $source->read($length - \strlen($data));
            if ('' === $chunk) {
                break;
            }
            $data .= $chunk;
        }

        if (\strlen($data) < $length && !$partialAtEnd) {
            throw new BackupException('The archive ends abruptly: it is incomplete.');
        }

        return $data;
    }
}
