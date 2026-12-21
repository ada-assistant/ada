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

/** built by ArchiveCipher::encrypting(): holds the state of one stream, never shared */
final class EncryptingSink implements ByteSink
{
    private string $buffer = '';

    public function __construct(private readonly ByteSink $inner, private string $state)
    {
    }

    public function write(string $bytes): void
    {
        $this->buffer .= $bytes;
        // a block is only sent when more data follows it: the last one, however small or large, takes the final tag
        while (\strlen($this->buffer) > ArchiveCipher::BLOCK) {
            $this->inner->write(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, substr($this->buffer, 0, ArchiveCipher::BLOCK)));
            $this->buffer = substr($this->buffer, ArchiveCipher::BLOCK);
        }
    }

    public function close(): void
    {
        $this->inner->write(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $this->buffer, '', \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL));
        $this->buffer = '';
        $this->inner->close();
    }
}
