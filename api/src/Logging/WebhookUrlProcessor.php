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

use App\Schedule\Trigger\WebhookToken;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * A task's webhook URL is its credential, and the framework logs the URI and the route parameters
 * of every request it matches: the token is taken out of whatever record carries it.
 */
#[AsMonologProcessor]
final readonly class WebhookUrlProcessor
{
    public function __invoke(LogRecord $record): LogRecord
    {
        if (!str_contains($record->message.json_encode($record->context, \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_UNESCAPED_SLASHES), WebhookToken::PATH)) {
            return $record;
        }

        $context = $this->scrub($record->context);
        if (\is_array($context['route_parameters'] ?? null) && isset($context['route_parameters']['token'])) {
            $context['route_parameters']['token'] = '<redacted>';
        }

        return $record->with(message: self::redact($record->message), context: $context);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function scrub(array $values): array
    {
        foreach ($values as $key => $value) {
            if (\is_string($value)) {
                $values[$key] = self::redact($value);
            } elseif (\is_array($value)) {
                $values[$key] = $this->scrub($value);
            }
        }

        return $values;
    }

    public static function redact(string $text): string
    {
        return preg_replace('#'.preg_quote(WebhookToken::PATH, '#').'[A-Za-z0-9_-]+#', WebhookToken::PATH.'<redacted>', $text) ?? $text;
    }
}
