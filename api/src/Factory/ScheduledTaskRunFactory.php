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

namespace App\Factory;

use App\Entity\ScheduledTaskRun;
use App\Enum\ScheduledTaskRunStatus;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ScheduledTaskRun>
 */
final class ScheduledTaskRunFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return ScheduledTaskRun::class;
    }

    protected function defaults(): array
    {
        return [
            'task' => ScheduledTaskFactory::new(),
            'status' => ScheduledTaskRunStatus::SUCCESS,
            'startedAt' => \DateTimeImmutable::createFromMutable(self::faker()->dateTimeBetween('-2 hours', '-30 minutes')),
            'finishedAt' => \DateTimeImmutable::createFromMutable(self::faker()->dateTimeBetween('-29 minutes', '-1 minute')),
            'errorMessage' => null,
            'output' => null,
        ];
    }

    protected function initialize(): static
    {
        return $this;
    }

    public function success(): static
    {
        return $this->with([
            'status' => ScheduledTaskRunStatus::SUCCESS,
            'errorMessage' => null,
            'output' => self::faker()->paragraph(),
        ]);
    }

    public function failed(string $errorMessage = 'Something went wrong.'): static
    {
        return $this->with([
            'status' => ScheduledTaskRunStatus::FAILURE,
            'errorMessage' => $errorMessage,
        ]);
    }

    public function running(): static
    {
        return $this->with([
            'status' => ScheduledTaskRunStatus::RUNNING,
            'finishedAt' => null,
            'errorMessage' => null,
        ]);
    }
}
