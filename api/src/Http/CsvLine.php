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

namespace App\Http;

final class CsvLine
{
    /**
     * A spreadsheet runs a cell that starts like a formula, and some cells are anyone's to choose.
     *
     * @param resource     $stream
     * @param list<string> $cells
     */
    public static function write($stream, array $cells): void
    {
        fputcsv($stream, array_map(static fn (string $cell): string => 1 === preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell, $cells), ',', '"', '');
    }
}
