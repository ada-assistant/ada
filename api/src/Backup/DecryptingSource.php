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

/** built by ArchiveCipher::decrypting(): holds the state of one stream, never shared */
final class DecryptingSource implements ByteSource
{
    private string $plain = '';
    private bool $final = false;

    public function __construct(private readonly ByteSource $inner, private string $state)
    {
    }

    public function read(int $length): string
    {
        while (\strlen($this->plain) < $length && !$this->final) {
            $this->nextBlock();
        }

        $out = substr($this->plain, 0, $length);
        $this->plain = substr($this->plain, \strlen($out));

        return $out;
    }

    public function close(): void
    {
        $this->inner->close();
    }

    private function nextBlock(): void
    {
        $block = ArchiveCipher::readAll($this->inner, ArchiveCipher::BLOCK + \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES, true);
        if ('' === $block) {
            throw new BackupException('The encrypted archive ends abruptly: it is incomplete.');
        }

        $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($this->state, $block);
        if (false === $opened) {
            throw new BackupException('The archive cannot be decrypted: wrong passphrase, or the archive is corrupted.');
        }

        $this->plain .= $opened[0];
        if (\SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $opened[1]) {
            $this->final = true;
            if ('' !== $this->inner->read(1)) {
                throw new BackupException('The encrypted archive carries data after its end: it is not trusted.');
            }
        }
    }
}
