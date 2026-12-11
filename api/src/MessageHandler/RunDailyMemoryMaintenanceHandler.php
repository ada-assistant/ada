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

namespace App\MessageHandler;

use App\Memory\MemoryMaintenanceRunner;
use App\Message\RunDailyMemoryMaintenance;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunDailyMemoryMaintenanceHandler
{
    public function __construct(
        private MemoryMaintenanceRunner $runner,
    ) {
    }

    public function __invoke(RunDailyMemoryMaintenance $message): void
    {
        $this->runner->run();
    }
}
