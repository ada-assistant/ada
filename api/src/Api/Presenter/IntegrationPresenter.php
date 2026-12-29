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

namespace App\Api\Presenter;

use App\Api\Resource\CalendarResource;
use App\Api\Resource\FeedResource;
use App\Api\Resource\McpConnectorDetailResource;
use App\Api\Resource\McpConnectorResource;
use App\Api\Resource\McpConnectorToolResource;
use App\Api\Resource\SourceSyncResource;
use App\Api\Resource\UsedByResource;
use App\Entity\Calendar;
use App\Entity\Feed;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Integration\SourceUsageIndex;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleLabelFormatter;

/**
 * Presents the settings resources. None of them ever carries a secret (the calendar URL).
 */
final readonly class IntegrationPresenter
{
    public function __construct(
        private SourceUsageIndex $usage,
        private ScheduledTaskRepository $tasks,
        private ScheduleLabelFormatter $scheduleLabels,
    ) {
    }

    public function calendar(Calendar $calendar): CalendarResource
    {
        return new CalendarResource($calendar->getId(), (string) $calendar->getLabel(), $calendar->getUrlHost(), $this->sync($calendar), $this->createdAt($calendar));
    }

    public function feed(Feed $feed): FeedResource
    {
        return new FeedResource($feed->getId(), (string) $feed->getLabel(), (string) $feed->getUrl(), $this->sync($feed), $this->createdAt($feed));
    }

    public function mcpConnector(McpConnector $connector): McpConnectorResource
    {
        $mode = $connector->getAuthMode();

        return new McpConnectorResource(
            $connector->getId(),
            (string) $connector->getLabel(),
            (string) $connector->getSlug(),
            $connector->getUrlHost(),
            $mode->value,
            $connector->getPrivacy()->value,
            $connector->isAllowTerminal(),
            !$mode->usesOAuth() ? 'none' : ($connector->isConnected() ? 'connected' : 'disconnected'),
            array_keys($connector->getHeaders()),
            $connector->getOauthClientMode()?->value,
            $connector->getOauthClientId(),
            $this->sync($connector),
            $this->createdAt($connector),
        );
    }

    public function mcpConnectorDetail(McpConnector $connector): McpConnectorDetailResource
    {
        $tools = array_map(
            static fn (array $tool): McpConnectorToolResource => new McpConnectorToolResource(
                $tool['name'],
                $tool['title'],
                $tool['description'],
                $connector->isReadOnly($tool),
                $connector->permissionFor($tool)->value,
            ),
            $connector->getToolsSnapshot() ?? [],
        );

        return new McpConnectorDetailResource(
            $this->mcpConnector($connector),
            $connector->getInstructions(),
            $tools,
            $connector->getReadOnlyDefault()->value,
            $connector->getWriteDefault()->value,
        );
    }

    /**
     * @param 'calendar'|'feed' $type
     *
     * @return list<UsedByResource>
     */
    public function usedBy(User $owner, string $type, int $id): array
    {
        $resources = [];
        foreach ($this->usage->tasksUsing($owner, $type, $id) as $row) {
            $task = $this->tasks->findOneByIdAndOwner($row['id'], $owner);
            $resources[] = new UsedByResource($row['id'], $row['title'], null === $task ? '' : $this->scheduleLabels->format($task, $owner->getLocale()));
        }

        return $resources;
    }

    public function sync(Calendar|Feed|McpConnector $source): SourceSyncResource
    {
        $checkedAt = $source->getLastCheckedAt();
        $error = $source->getLastError();

        return new SourceSyncResource(
            null === $checkedAt ? 'unknown' : (null === $error ? 'ok' : 'error'),
            $checkedAt?->format(\DATE_ATOM),
            $error,
            $source->getItemCount(),
        );
    }

    private function createdAt(Calendar|Feed|McpConnector $source): string
    {
        return ($source->getCreatedAt() ?? new \DateTimeImmutable())->format(\DATE_ATOM);
    }
}
