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

use App\Entity\Calendar;
use App\Entity\Feed;
use App\Entity\McpConnector;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use Psr\Clock\ClockInterface;

/**
 * Stamps the outcome of a read on the calendar or feed that was read, success or failure.
 */
final readonly class SourceSyncRecorder
{
    public function __construct(
        private CalendarRepository $calendars,
        private FeedRepository $feeds,
        private McpConnectorRepository $connectors,
        private ClockInterface $clock,
    ) {
    }

    public function succeeded(Calendar|Feed|McpConnector $source, int $itemCount): void
    {
        $this->record($source, null, $itemCount);
    }

    public function failed(Calendar|Feed|McpConnector $source, string $reason): void
    {
        $this->record($source, mb_substr($reason, 0, 255), null);
    }

    private function record(Calendar|Feed|McpConnector $source, ?string $error, ?int $itemCount): void
    {
        $at = $this->clock->now();
        $id = $source->getId();

        // a source being created has no row yet: it carries the state into its own INSERT
        if (null === $id) {
            $source->recordSync($at, $error, $itemCount);

            return;
        }

        $repository = match (true) {
            $source instanceof Calendar => $this->calendars,
            $source instanceof Feed => $this->feeds,
            default => $this->connectors,
        };
        $repository->persistSyncState($id, $at, $error, $itemCount);
    }
}
