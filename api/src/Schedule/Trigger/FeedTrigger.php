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

namespace App\Schedule\Trigger;

use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use App\Feed\FeedReader;
use App\Http\SourceFetchException;
use App\Repository\FeedRepository;
use Psr\Log\LoggerInterface;

/**
 * Fires when a feed of the owner (one, or any) carries articles the previous pass had not seen.
 * The cursor is the ids already seen per feed, not a date: a feed may date nothing.
 */
final readonly class FeedTrigger implements TriggerInterface
{
    private const int READ_LIMIT = 50;
    private const int SEEN_PER_FEED = 200;
    private const int MAX_ARTICLES = 20;

    public function __construct(
        private FeedRepository $feeds,
        private FeedReader $reader,
        private LoggerInterface $logger,
    ) {
    }

    public function type(): TaskTrigger
    {
        return TaskTrigger::FEED;
    }

    public function poll(ScheduledTask $task, \DateTimeImmutable $now): TriggerPoll
    {
        $config = $task->getTriggerConfig();
        $keywords = TriggerKeywords::of($config['keywords'] ?? null);
        $previous = $task->getTriggerCursor()['feeds'] ?? [];
        $previous = \is_array($previous) ? $previous : [];

        $seen = [];
        $articles = [];
        foreach ($this->feedsOf($task) as $feed) {
            $key = 'f'.$feed->getId();
            $known = isset($previous[$key]) && \is_array($previous[$key]) ? array_values(array_filter($previous[$key], is_string(...))) : null;

            try {
                $entries = $this->reader->read($feed, null, self::READ_LIMIT);
            } catch (SourceFetchException $e) {
                $this->logger->warning('A feed trigger could not read its feed.', ['task_id' => $task->getId(), 'feed_id' => $feed->getId(), 'reason' => $e->getReason()]);
                if (null !== $known) {
                    $seen[$key] = $known;
                }

                continue;
            }

            $ids = [];
            foreach ($entries as $entry) {
                $id = $this->idOf($entry);
                if (null === $id || \in_array($id, $ids, true)) {
                    continue;
                }

                $ids[] = $id;

                // a feed met for the first time only sets the baseline: its backlog is not news
                if (null === $known || \in_array($id, $known, true)) {
                    continue;
                }

                if (TriggerKeywords::match($keywords, ($entry['title'] ?? '').' '.($entry['summary'] ?? ''))) {
                    $articles[] = $this->line($feed, $entry);
                }
            }

            $seen[$key] = \array_slice(array_values(array_unique([...$ids, ...($known ?? [])])), 0, self::SEEN_PER_FEED);
        }

        $cursor = ['feeds' => $seen];
        if ([] === $articles) {
            return new TriggerPoll($cursor);
        }

        $shown = \array_slice($articles, 0, self::MAX_ARTICLES);
        $payload = \sprintf("New articles (%d):\n\n%s", \count($articles), implode("\n\n", $shown));
        if (\count($articles) > \count($shown)) {
            $payload .= \sprintf("\n\n…and %d more.", \count($articles) - \count($shown));
        }

        return new TriggerPoll($cursor, $payload);
    }

    /**
     * @return list<Feed>
     */
    private function feedsOf(ScheduledTask $task): array
    {
        $owner = $task->getOwner();
        $feeds = null === $owner ? [] : $this->feeds->findByOwner($owner);

        $feedId = $task->getTriggerConfig()['feed_id'] ?? null;
        if (null === $feedId) {
            return $feeds;
        }

        $feeds = array_values(array_filter($feeds, static fn (Feed $feed): bool => $feed->getId() === $feedId));
        if ([] === $feeds) {
            throw new TriggerSourceMissingException('The feed this task watches no longer exists.');
        }

        return $feeds;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function idOf(array $entry): ?string
    {
        foreach (['id', 'link'] as $key) {
            if (\is_string($entry[$key] ?? null) && '' !== $entry[$key]) {
                // a guid can be a whole URL with a query string: the cursor only needs to tell two entries apart
                return hash('xxh128', $entry[$key]);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function line(Feed $feed, array $entry): string
    {
        $line = \sprintf('- [%s] %s', $feed->getLabel(), '' !== ($entry['title'] ?? '') ? $entry['title'] : '(untitled)');
        if (\is_string($entry['published'] ?? null)) {
            $line .= ' ('.$entry['published'].')';
        }

        foreach (['link', 'summary'] as $key) {
            if (\is_string($entry[$key] ?? null) && '' !== $entry[$key]) {
                $line .= "\n  ".$entry[$key];
            }
        }

        return $line;
    }
}
