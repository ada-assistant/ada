<?php

declare(strict_types=1);

namespace Ada\Cli\Runner;

enum OutputFormat: string
{
    case Text = 'text';
    case Json = 'json';
    // one JSON object per line while the turn runs, the last one being the result
    case StreamJson = 'stream-json';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
