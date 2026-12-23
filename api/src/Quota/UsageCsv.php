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

namespace App\Quota;

use App\Http\CsvLine;
use App\Repository\UsageRecordRepository;

/**
 * The lines of the usage history as a spreadsheet file.
 */
final readonly class UsageCsv
{
    private const array COLUMNS = ['day', 'account', 'source', 'tier', 'model', 'input_tokens', 'output_tokens', 'cached_input_tokens', 'weighted_input_tokens', 'weighted_output_tokens', 'units', 'cost', 'currency'];

    public function __construct(
        private UsageRecordRepository $records,
        private UsageReport $report,
    ) {
    }

    /**
     * @param resource $stream
     */
    public function write($stream, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $currency = $this->report->currency();
        CsvLine::write($stream, self::COLUMNS);

        foreach ($this->records->lines($from, $to) as $line) {
            CsvLine::write($stream, [
                substr((string) $line['day'], 0, 10),
                (string) ($line['email'] ?? (null === $line['instance_key'] ? 'deleted account' : 'instance')),
                (string) $line['source'],
                (string) $line['tier'],
                (string) $line['model'],
                (string) $line['input_tokens'],
                (string) $line['output_tokens'],
                (string) $line['cached_input_tokens'],
                (string) $line['weighted_input_tokens'],
                (string) $line['weighted_output_tokens'],
                (string) $line['units'],
                null === $line['cost_micros'] ? '' : number_format((int) $line['cost_micros'] / 1_000_000, 6, '.', ''),
                $currency,
            ]);
        }
    }
}
