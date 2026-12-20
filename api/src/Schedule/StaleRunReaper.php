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

namespace App\Schedule;

use App\Enum\ScheduledTaskRunStatus;
use App\Mercure\UserEventPublisher;
use App\Repository\ScheduledTaskRunRepository;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Fails scheduled-task runs left in RUNNING beyond a safety threshold: a fatal PHP error
 * (e.g. out-of-memory) bypasses both catch and finally, so the row would stay RUNNING forever.
 * The threshold is far larger than any legitimate run, so an in-flight run is never reaped.
 */
final readonly class StaleRunReaper
{
    private const int STALE_AFTER_SECONDS = 600;

    public function __construct(
        private ScheduledTaskRunRepository $repository,
        private LoggerInterface $logger,
        private UserEventPublisher $userEvents,
        private UserRepository $users,
    ) {
    }

    /**
     * @return int the number of runs reaped
     */
    public function reap(\DateTimeImmutable $now): int
    {
        $threshold = $now->sub(new \DateInterval('PT'.self::STALE_AFTER_SECONDS.'S'));

        // read before they are turned over: a page left open on one of them must stop saying "running"
        $stale = $this->repository->findStaleRunning($threshold);

        $count = $this->repository->failStaleRunning(
            $threshold,
            $now,
            'Run marked as failed after the worker stopped without finishing it (likely a crash, e.g. out of memory).',
        );

        foreach ($stale as $run) {
            $owner = $this->users->find($run['owner']);
            if (null !== $owner) {
                $this->userEvents->taskRun($owner, $run['task'], $run['run'], ScheduledTaskRunStatus::FAILURE->value, $run['conversation']);
            }
        }

        if ($count > 0) {
            $this->logger->warning('Reaped stale RUNNING scheduled-task runs.', [
                'count' => $count,
                'stale_after_seconds' => self::STALE_AFTER_SECONDS,
            ]);
        }

        return $count;
    }
}
