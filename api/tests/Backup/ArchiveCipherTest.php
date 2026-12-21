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

namespace App\Tests\Backup;

use App\Backup\ArchiveCipher;
use App\Backup\BackupException;

final class ArchiveCipherTest extends BackupTestCase
{
    private function cipher(): ArchiveCipher
    {
        // the cost of a test, not of a production archive
        return new ArchiveCipher(1, 8 << 20);
    }

    private function encrypt(string $plain, string $passphrase = 'correct horse'): string
    {
        $out = '';
        $sink = $this->cipher()->encrypting(self::sink($out), $passphrase);
        foreach (str_split($plain, 10000) ?: [] as $part) {
            $sink->write($part);
        }
        $sink->close();

        return $out;
    }

    private function decrypt(string $encrypted, string $passphrase = 'correct horse'): string
    {
        $source = $this->cipher()->decrypting(self::source($encrypted), $passphrase);
        $plain = '';
        while ('' !== ($chunk = $source->read(5000))) {
            $plain .= $chunk;
        }

        return $plain;
    }

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'empty' => [0];
        yield 'a few bytes' => [5];
        yield 'one byte under a block' => [ArchiveCipher::BLOCK - 1];
        yield 'exactly one block' => [ArchiveCipher::BLOCK];
        yield 'one byte over' => [ArchiveCipher::BLOCK + 1];
        yield 'several blocks' => [ArchiveCipher::BLOCK * 3 + 123];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sizes')]
    public function testItRoundTripsWhateverTheSize(int $size): void
    {
        $plain = 0 === $size ? '' : random_bytes($size);

        $encrypted = $this->encrypt($plain);

        self::assertStringStartsWith(ArchiveCipher::MAGIC, $encrypted);
        self::assertSame($plain, $this->decrypt($encrypted));
    }

    public function testTheContentIsNotInTheEncryptedStream(): void
    {
        self::assertStringNotContainsString('a-recognizable-sentence', $this->encrypt('a-recognizable-sentence, padded'));
    }

    public function testAWrongPassphraseIsRefused(): void
    {
        $encrypted = $this->encrypt('secret content');

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('wrong passphrase');

        $this->decrypt($encrypted, 'another one');
    }

    public function testAnAlteredBlockIsRefused(): void
    {
        $encrypted = $this->encrypt(random_bytes(ArchiveCipher::BLOCK * 2));
        $encrypted = substr($encrypted, 0, 200).\chr(\ord($encrypted[200]) ^ 1).substr($encrypted, 201);

        $this->expectException(BackupException::class);

        $this->decrypt($encrypted);
    }

    public function testAnArchiveCutAtABlockBoundaryIsRefused(): void
    {
        $encrypted = $this->encrypt(random_bytes(ArchiveCipher::BLOCK * 3));
        $header = \strlen(ArchiveCipher::MAGIC) + \SODIUM_CRYPTO_PWHASH_SALTBYTES + 8 + \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
        $block = ArchiveCipher::BLOCK + \SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('incomplete');

        $this->decrypt(substr($encrypted, 0, $header + $block));
    }

    public function testAnArchiveCutShortIsRefused(): void
    {
        $encrypted = $this->encrypt(random_bytes(1000));

        $this->expectException(BackupException::class);

        $this->decrypt(substr($encrypted, 0, -5));
    }

    public function testDataAfterTheEndIsRefused(): void
    {
        // a final block that fills a whole block: what follows it cannot be taken for a part of it
        $encrypted = $this->encrypt(random_bytes(ArchiveCipher::BLOCK)).'extra';

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('after its end');

        $this->decrypt($encrypted);
    }

    public function testBytesAppendedToAShortArchiveAreRefusedToo(): void
    {
        $this->expectException(BackupException::class);

        $this->decrypt($this->encrypt('content').'extra');
    }

    public function testAHeaderAskingForAnUnreasonableDerivationIsRefusedBeforeItIsPaid(): void
    {
        $encrypted = $this->encrypt('content');
        $offset = \strlen(ArchiveCipher::MAGIC) + \SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $encrypted = substr($encrypted, 0, $offset).pack('NN', 1, 1 << 31).substr($encrypted, $offset + 8);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('unreasonable');

        $this->decrypt($encrypted);
    }

    public function testAFileThatIsNotEncryptedIsRecognizedAsSuch(): void
    {
        file_put_contents($this->tmp().'/plain.tar', str_repeat('x', 600));
        file_put_contents($this->tmp().'/enc.tar.enc', $this->encrypt('content'));

        self::assertFalse($this->cipher()->isEncrypted($this->tmp().'/plain.tar'));
        self::assertTrue($this->cipher()->isEncrypted($this->tmp().'/enc.tar.enc'));
        self::assertFalse($this->cipher()->isEncrypted($this->tmp().'/missing'));
    }

    public function testNotAnAdaArchiveIsRefused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('not encrypted by Ada');

        $this->decrypt(str_repeat('x', 200));
    }
}
