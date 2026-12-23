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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds a call to the day's line, in one statement so that concurrent workers never lose one, and outside
 * the ORM so that nothing else is flushed with it. Never throws: a measure must not fail what it measures.
 */
class UsageRecorder
{
    private const int NAME_LENGTH = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly ModelPricing $pricing,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function record(UsageEntry $entry): void
    {
        try {
            $this->upsert($entry);
        } catch (\Throwable $e) {
            $this->logger->error('A usage line could not be recorded; the tokens are missing from the history.', [
                'owner_id' => $entry->userId,
                'model_tier' => $entry->tier,
                'exception' => $e,
            ]);
        }
    }

    private function upsert(UsageEntry $entry): void
    {
        $day = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $tier = mb_substr($entry->tier, 0, self::NAME_LENGTH);
        $model = mb_substr($entry->model, 0, self::NAME_LENGTH);
        $instanceKey = null === $entry->userId ? implode('|', [$day, $entry->source->value, $tier, $model]) : null;
        $conflict = null === $instanceKey ? 'day, user_id, source, tier, model' : 'instance_key';

        $this->connection->executeStatement(
            <<<SQL
                INSERT INTO usage_record (day, user_id, source, tier, model, instance_key, input_tokens, output_tokens,
                    cached_input_tokens, weighted_input_tokens, weighted_output_tokens, units, cost_micros)
                VALUES (:day, :user, :source, :tier, :model, :instance_key, :input, :output, :cached, :weighted_input, :weighted_output, 1, :cost)
                ON CONFLICT ($conflict) DO UPDATE SET
                    input_tokens = usage_record.input_tokens + excluded.input_tokens,
                    output_tokens = usage_record.output_tokens + excluded.output_tokens,
                    cached_input_tokens = usage_record.cached_input_tokens + excluded.cached_input_tokens,
                    weighted_input_tokens = usage_record.weighted_input_tokens + excluded.weighted_input_tokens,
                    weighted_output_tokens = usage_record.weighted_output_tokens + excluded.weighted_output_tokens,
                    units = usage_record.units + excluded.units,
                    cost_micros = CASE WHEN excluded.cost_micros IS NULL THEN usage_record.cost_micros
                        ELSE COALESCE(usage_record.cost_micros, 0) + excluded.cost_micros END
                SQL,
            [
                'day' => $day,
                'user' => $entry->userId,
                'source' => $entry->source->value,
                'tier' => $tier,
                'model' => $model,
                'instance_key' => $instanceKey,
                'input' => $entry->inputTokens,
                'output' => $entry->outputTokens,
                'cached' => $entry->cachedInputTokens,
                'weighted_input' => $entry->weightedInputTokens,
                'weighted_output' => $entry->weightedOutputTokens,
                'cost' => $this->pricing->cost($entry),
            ],
            ['user' => Types::INTEGER, 'cost' => Types::BIGINT],
        );
    }
}
