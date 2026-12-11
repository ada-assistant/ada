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

use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ScheduledTask>
 */
final class ScheduledTaskFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return ScheduledTask::class;
    }

    protected function defaults(): array
    {
        return [
            'owner' => UserFactory::new(),
            'title' => self::faker()->sentence(3),
            'description' => self::faker()->sentence(),
            'prompt' => self::faker()->paragraph(),
            'runAt' => new \DateTimeImmutable('+1 day'),
            'timezone' => date_default_timezone_get(),
            'active' => true,
            'model' => null,
        ];
    }

    protected function initialize(): static
    {
        return $this;
    }

    public function daily(string $time = '09:00'): static
    {
        [$h, $m] = array_map('intval', explode(':', $time, 2));

        return $this->with([
            'cronExpression' => \sprintf('%d %d * * *', $m, $h),
            'runAt' => null,
        ]);
    }

    public function weekly(int $weekday = 1, string $time = '09:00'): static
    {
        [$h, $m] = array_map('intval', explode(':', $time, 2));

        return $this->with([
            'cronExpression' => \sprintf('%d %d * * %d', $m, $h, $weekday),
            'runAt' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function triggeredBy(TaskTrigger $trigger, array $config = []): static
    {
        return $this->with([
            'triggerType' => $trigger,
            'triggerConfig' => $config,
            'cronExpression' => null,
            'runAt' => null,
            'nextRunAt' => null,
        ]);
    }
}
