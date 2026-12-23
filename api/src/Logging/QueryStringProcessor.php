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

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * The framework logs the URI of every request it matches, and a query string carries what people search for, the
 * address of a feed and the one-time codes of the OAuth callbacks: only the path is kept.
 */
#[AsMonologProcessor]
final readonly class QueryStringProcessor
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $uri = $record->context['request_uri'] ?? null;
        if (!\is_string($uri) || !str_contains($uri, '?')) {
            return $record;
        }

        return $record->with(context: ['request_uri' => strstr($uri, '?', true)] + $record->context);
    }
}
