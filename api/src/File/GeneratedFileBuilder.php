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

namespace App\File;

use App\Enum\MediaKind;

/**
 * Turns what the model wrote into the bytes and the name of a downloadable file. Everything the
 * model sends is untrusted: the name is cleaned, the extension must be a known text one, and a
 * spreadsheet cell can never start a formula.
 */
final readonly class GeneratedFileBuilder
{
    public function __construct(private FilenameCleaner $names = new FilenameCleaner())
    {
    }

    // plain text only: svg, html and scripts are listed because they are source code, and are served as an inert download
    public const array TEXT_EXTENSIONS = [
        'txt', 'md', 'json', 'yaml', 'yml', 'toml', 'ini', 'xml', 'html', 'css', 'sql', 'sh', 'bash', 'zsh', 'ps1', 'scss', 'log',
        'js', 'ts', 'jsx', 'tsx', 'vue', 'py', 'php', 'rb', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'cs',
    ];

    private const array DELIMITERS = [',' => 'csv', ';' => 'csv', "\t" => 'tsv'];

    /**
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function text(string $filename, string $content): array
    {
        $name = $this->cleanName($filename);
        if (!self::isTextName($name)) {
            throw new \InvalidArgumentException(\sprintf('Parameter "filename" must end with one of: .%s. For a table use csv_create.', implode(', .', self::TEXT_EXTENSIONS)));
        }

        return $this->file($name, $content, 'text/plain');
    }

    public static function isTextName(string $filename): bool
    {
        return \in_array(strtolower(pathinfo($filename, \PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true);
    }

    /**
     * The way in for a binary format written with a library (OfficeFileBuilder): the
     * name and the size are checked here, the content is the caller's business.
     *
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function binary(string $filename, string $bytes, string $mime): array
    {
        if ('' === $bytes) {
            throw new \InvalidArgumentException('The file would be empty.');
        }
        if (\strlen($bytes) > MediaKind::File->maxBytes()) {
            throw new \InvalidArgumentException(\sprintf('The file exceeds the %d MB limit.', MediaKind::File->maxBytes() / 1024 / 1024));
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'filename' => $this->cleanName($filename)];
    }

    /**
     * @param list<mixed> $rows each row a list of scalar cells
     *
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function csv(string $filename, array $rows, string $delimiter = ','): array
    {
        $delimiter = 'tab' === strtolower($delimiter) ? "\t" : $delimiter;
        if (!isset(self::DELIMITERS[$delimiter])) {
            throw new \InvalidArgumentException('Parameter "delimiter" must be ",", ";" or "tab".');
        }
        if ([] === $rows) {
            throw new \InvalidArgumentException('Parameter "rows" must contain at least one row.');
        }

        $handle = fopen('php://temp', 'w+');
        \assert(false !== $handle);
        foreach ($rows as $index => $row) {
            if (!\is_array($row)) {
                throw new \InvalidArgumentException(\sprintf('Row %d of "rows" must be a list of cells.', $index + 1));
            }
            fputcsv($handle, array_map(fn (mixed $cell): string => $this->cell($cell, $index + 1), array_values($row)), $delimiter, '"', '', "\r\n");
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        $extension = self::DELIMITERS[$delimiter];
        $base = pathinfo($this->cleanName($filename), \PATHINFO_FILENAME);

        // the BOM is what makes Excel read the accents as UTF-8
        return $this->file(\sprintf('%s.%s', '' === $base ? 'table' : $base, $extension), "\xEF\xBB\xBF".$csv, 'csv' === $extension ? 'text/csv' : 'text/plain');
    }

    /**
     * @return array{bytes: string, mime: string, filename: string}
     */
    private function file(string $name, string $bytes, string $mime): array
    {
        if ('' === trim($bytes, "\xEF\xBB\xBF \t\r\n")) {
            throw new \InvalidArgumentException('The file would be empty.');
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            throw new \InvalidArgumentException('The content must be valid UTF-8 text.');
        }

        return $this->binary($name, $bytes, $mime);
    }

    private function cell(mixed $cell, int $row): string
    {
        if (null === $cell) {
            return '';
        }
        if (\is_bool($cell)) {
            return $cell ? 'true' : 'false';
        }
        if (!\is_scalar($cell)) {
            throw new \InvalidArgumentException(\sprintf('Row %d of "rows" holds a cell that is not a string or a number.', $row));
        }

        return \is_string($cell) ? self::inertCell($cell) : (string) $cell;
    }

    // a leading =, +, - or @ makes a spreadsheet run the cell as a formula; a plain number is safe
    public static function inertCell(string $value): string
    {
        return '' !== $value && !is_numeric($value) && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }

    private function cleanName(string $filename): string
    {
        return $this->names->clean($filename);
    }
}
