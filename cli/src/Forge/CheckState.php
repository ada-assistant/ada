<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

enum CheckState: string
{
    case Success = 'success';
    case Failure = 'failure';
    case Pending = 'pending';
    case Cancelled = 'cancelled';
    case Skipped = 'skipped';

    /**
     * @param list<array<string, mixed>> $checks
     */
    public static function overall(array $checks): string
    {
        $states = array_column($checks, 'state');

        return match (true) {
            [] === $states => 'none',
            \in_array(self::Failure->value, $states, true), \in_array(self::Cancelled->value, $states, true) => 'failing',
            \in_array(self::Pending->value, $states, true) => 'pending',
            default => 'passing',
        };
    }
}
