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

use App\Ai\Tier\ConfiguredTiers;
use App\Api\Resource\AdminUsageResource;
use App\Api\Resource\UsageHistoryResource;
use App\Api\Resource\UsageMonthResource;
use App\Api\Resource\UsageRowResource;
use App\Config\InstanceConfigStore;
use App\Entity\User;
use App\Repository\UsageRecordRepository;
use App\Repository\UserRepository;
use Psr\Clock\ClockInterface;

/**
 * The usage history as the screens read it. Writes nothing.
 */
final readonly class UsageReport
{
    private const array COUNTERS = ['input_tokens', 'output_tokens', 'cached_input_tokens', 'weighted_input_tokens', 'weighted_output_tokens', 'units'];

    public function __construct(
        private UsageRecordRepository $records,
        private UserRepository $users,
        private ConfiguredTiers $tiers,
        private InstanceConfigStore $config,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param 'user'|'model'|'tier'|'source'|'day'|'month' $group
     */
    public function instance(\DateTimeImmutable $from, \DateTimeImmutable $to, string $group, ?int $userId = null): AdminUsageResource
    {
        // no portable month in SQL: the days are folded here
        $lines = $this->records->sum('month' === $group ? 'day' : $group, $from, $to, $userId);

        $grouped = [];
        foreach ($lines as $line) {
            $key = match ($group) {
                'user' => 1 === (int) $line['instance'] ? 'instance' : (string) ($line['user_id'] ?? 'deleted'),
                'month' => substr((string) $line['day'], 0, 7),
                'day' => substr((string) $line['day'], 0, 10),
                default => (string) $line[$group],
            };
            $grouped[$key][] = $line;
        }

        $emails = 'user' === $group ? $this->emails(array_keys($grouped)) : [];
        $rows = [];
        foreach ($grouped as $key => $of) {
            $key = (string) $key;
            $label = match ($group) {
                'user' => $emails[$key] ?? '',
                'tier' => $this->tiers->get($key)->label ?? $key,
                default => '',
            };
            $rows[] = self::row($key, $label, 'model' === $group ? $key : '', $of);
        }

        if (\in_array($group, ['day', 'month'], true)) {
            usort($rows, static fn (UsageRowResource $a, UsageRowResource $b): int => $b->key <=> $a->key);
        } else {
            usort($rows, self::heaviestFirst(...));
        }

        return new AdminUsageResource($rows, self::row('total', '', '', $lines), $this->currency(), $from->format('Y-m-d'), $to->format('Y-m-d'));
    }

    // one account's own months, this one included
    public function history(User $user, int $months): UsageHistoryResource
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $from = $now->modify('first day of this month')->modify(\sprintf('-%d months', $months - 1));

        $grouped = [];
        foreach ($this->records->sum('history', $from, $now, (int) $user->getId()) as $line) {
            $grouped[substr((string) $line['day'], 0, 7)][$line['tier'].'|'.$line['model']][] = $line;
        }
        krsort($grouped);

        $result = [];
        foreach ($grouped as $month => $perModel) {
            $rows = [];
            foreach ($perModel as $lines) {
                $tier = (string) $lines[0]['tier'];
                $rows[] = self::row($tier, $this->tiers->get($tier)->label ?? $tier, (string) $lines[0]['model'], $lines);
            }
            usort($rows, self::heaviestFirst(...));
            $result[] = new UsageMonthResource((string) $month, $rows, self::row('total', '', '', array_merge(...array_values($perModel))));
        }

        return new UsageHistoryResource($result, $this->currency());
    }

    public function currency(): string
    {
        return $this->config->current()->usage()['currency'];
    }

    /**
     * @param list<int|string> $keys
     *
     * @return array<string, string>
     */
    private function emails(array $keys): array
    {
        $emails = [];
        foreach ($this->users->findBy(['id' => array_filter($keys, is_numeric(...))]) as $user) {
            $emails[(string) $user->getId()] = (string) $user->getEmail();
        }

        return $emails;
    }

    /**
     * @param list<array<string, int|string|null>> $lines
     */
    private static function row(string $key, string $label, string $model, array $lines): UsageRowResource
    {
        $sums = [];
        foreach (self::COUNTERS as $counter) {
            $sums[$counter] = array_sum(array_map(static fn (array $line): int => (int) $line[$counter], $lines));
        }
        $costs = array_filter(array_column($lines, 'cost_micros'), static fn (mixed $cost): bool => null !== $cost);

        return new UsageRowResource(
            $key,
            $label,
            $model,
            $sums['input_tokens'],
            $sums['output_tokens'],
            $sums['cached_input_tokens'],
            $sums['weighted_input_tokens'],
            $sums['weighted_output_tokens'],
            $sums['units'],
            [] === $costs ? null : array_sum(array_map(intval(...), $costs)) / 1_000_000,
        );
    }

    // by real tokens, then by what was debited: a month taken over from the counter has only the latter
    private static function heaviestFirst(UsageRowResource $a, UsageRowResource $b): int
    {
        return [$b->inputTokens + $b->outputTokens, $b->weightedInputTokens + $b->weightedOutputTokens]
            <=> [$a->inputTokens + $a->outputTokens, $a->weightedInputTokens + $a->weightedOutputTokens];
    }
}
