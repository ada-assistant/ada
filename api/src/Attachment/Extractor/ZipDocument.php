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

namespace App\Attachment\Extractor;

use App\Attachment\OfficeFormat;

/**
 * A zip-based document opened for reading, bounded before and while it is read: an archive of a few
 * kilobytes can declare gigabytes, and a size declared in a crafted archive is not to be trusted either.
 */
final class ZipDocument
{
    private const int MAX_ENTRIES = 2000;
    private const int MAX_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;
    private const int MAX_RATIO = 100;
    private const int MAX_NODES = 2_000_000;

    private int $nodes = 0;

    private function __construct(private readonly \ZipArchive $zip)
    {
    }

    public static function open(string $path): self
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('Not a readable archive.');
        }
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new \RuntimeException('The archive holds too many entries.');
        }

        $declared = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $declared += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        if ($declared > self::MAX_UNCOMPRESSED_BYTES || $declared > self::MAX_RATIO * max(1, (int) filesize($path))) {
            throw new \RuntimeException('The archive expands to more than it may.');
        }

        return new self($zip);
    }

    public function format(): ?OfficeFormat
    {
        return OfficeFormat::inArchive($this->zip);
    }

    public function has(string $entry): bool
    {
        return false !== $this->zip->locateName($entry);
    }

    /**
     * @return list<string>
     */
    public function entries(): array
    {
        $names = [];
        for ($i = 0; $i < $this->zip->numFiles; ++$i) {
            $names[] = (string) $this->zip->getNameIndex($i);
        }

        return $names;
    }

    /**
     * Walks an XML entry node by node, as a stream. Nothing is fetched from outside the archive, and a
     * DOCTYPE — which no office document carries — ends the read before any entity is met.
     *
     * @return \Generator<int, \XMLReader>
     */
    public function nodes(string $entry): \Generator
    {
        $stream = $this->zip->getStream($entry);
        if (false === $stream) {
            return;
        }

        $previous = libxml_use_internal_errors(true);
        $reader = \XMLReader::fromStream($stream, null, \LIBXML_NONET);
        try {
            while ($reader->read()) {
                if (\XMLReader::DOC_TYPE === $reader->nodeType) {
                    throw new \RuntimeException('The document declares a DOCTYPE.');
                }
                if (++$this->nodes > self::MAX_NODES) {
                    throw new \RuntimeException('The document is too large to read.');
                }

                yield $reader;
            }
        } finally {
            $reader->close();
            fclose($stream);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
