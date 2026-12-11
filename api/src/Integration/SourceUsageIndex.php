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

namespace App\Integration;

use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Repository\ChatMessageRepository;
use Psr\Clock\ClockInterface;

/**
 * Which scheduled tasks read which calendar or feed, derived from the sources their recent
 * answers recorded on their steps (TurnStepCollector::attachSource()).
 */
final readonly class SourceUsageIndex
{
    private const string WINDOW = 'P30D';

    public function __construct(
        private ChatMessageRepository $messages,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param 'calendar'|'feed' $type
     *
     * @return list<array{id: int, title: string}>
     */
    public function tasksUsing(User $owner, string $type, int $id): array
    {
        $tasks = [];
        foreach ($this->messages->findScheduledTaskSteps($owner, $this->since()) as $row) {
            if (isset($tasks[$row['task_id']])) {
                continue;
            }

            foreach ($this->sourcesOf($row['steps']) as $source) {
                if ($source['type'] === $type && $source['id'] === $id) {
                    $tasks[$row['task_id']] = ['id' => $row['task_id'], 'title' => $row['title']];

                    break;
                }
            }
        }

        usort($tasks, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return $tasks;
    }

    /**
     * @return list<array{type: string, id: int}>
     */
    public function sourcesReadBy(ScheduledTask $task): array
    {
        $owner = $task->getOwner();
        if (!$owner instanceof User) {
            return [];
        }

        $read = [];
        foreach ($this->messages->findScheduledTaskSteps($owner, $this->since(), $task) as $row) {
            foreach ($this->sourcesOf($row['steps']) as $source) {
                $read[$source['type'].':'.$source['id']] = $source;
            }
        }

        return array_values($read);
    }

    private function since(): \DateTimeImmutable
    {
        return $this->clock->now()->sub(new \DateInterval(self::WINDOW));
    }

    /**
     * @param list<array<string, mixed>>|null $steps
     *
     * @return \Generator<int, array{type: string, id: int}>
     */
    private function sourcesOf(?array $steps): \Generator
    {
        foreach ($steps ?? [] as $step) {
            // what a sub-task read counts for the turn that delegated it
            if (\is_array($step['children'] ?? null)) {
                yield from $this->sourcesOf($step['children']);
            }
            foreach ($step['sources'] ?? [] as $source) {
                if (\is_array($source) && \is_string($source['type'] ?? null) && \is_int($source['id'] ?? null)) {
                    yield ['type' => $source['type'], 'id' => $source['id']];
                }
            }
        }
    }
}
