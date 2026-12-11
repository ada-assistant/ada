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

namespace App\Tool\Rss;

use App\Ai\Citation\CitationRegistry;
use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Entity\Feed;
use App\Entity\User;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Feed\FeedReader;
use App\Repository\FeedRepository;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

#[AsTool('rss_list_entries', description: 'List recent entries from the user\'s subscribed RSS/Atom feeds.', method: 'listEntries',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.rss_check', 'lucide:rss', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, bulkRead: true)])]
final class RssTool implements HasSourcesInterface, SetupAwareToolInterface
{
    use HasSourcesTrait;

    public function __construct(
        private readonly ConversationContext $conversationContext,
        private readonly FeedRepository $repository,
        private readonly FeedReader $reader,
        private readonly CitationRegistry $citations,
        private readonly TurnStepCollector $steps,
    ) {
    }

    public function setupKey(): string
    {
        return 'rss';
    }

    public function isSetUp(): bool
    {
        $user = $this->conversationContext->get()?->getOwner();

        return $user instanceof User && $this->repository->countByOwner($user) > 0;
    }

    /**
     * @param string $feed  Label; empty aggregates every feed
     * @param string $since YYYY-MM-DD, "today" or "yesterday"; empty for no date filter
     */
    public function listEntries(
        string $feed = '',
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 20,
        string $since = '',
    ): string {
        $limit = clamp($limit, 1, 50);
        $sinceDt = $this->resolveSince($since);

        $subscribed = $this->feeds();

        $entries = [];
        foreach ($this->targets($subscribed, $feed) as $target) {
            if (null !== $target->getId()) {
                $this->steps->attachSource('feed', $target->getId());
            }

            foreach ($this->reader->read($target, $sinceDt, $limit) as $entry) {
                $entry['feed'] = $target->getLabel();
                $entries[] = $entry;

                $link = (string) $entry['link'];
                if ('' !== $link) {
                    $this->addSource(new Source((string) ($entry['title'] ?: $link), $link, (string) $entry['summary']));
                }
            }
        }

        $this->sortByPublishedDesc($entries);
        $entries = \array_slice($entries, 0, $limit);

        // only what the model is handed gets a number: the entries cut above are cited last, if ever
        foreach ($entries as &$entry) {
            $link = (string) $entry['link'];
            $entry['ref'] = '' !== $link ? $this->citations->ref($link) : null;
        }
        unset($entry);

        // first, so the list of labels survives the cap on a long result (it is cut from the end)
        // and a call with no feed doubles as the inventory of what can be asked for
        return ToolOutput::encode([
            'feeds' => array_map(static fn (Feed $f): ?string => $f->getLabel(), $subscribed),
            'since' => $sinceDt?->format('Y-m-d'),
            'entries' => $entries,
            'total' => \count($entries),
        ]);
    }

    /**
     * @param list<Feed> $feeds
     *
     * @return list<Feed>
     */
    private function targets(array $feeds, string $label): array
    {
        if ([] === $feeds) {
            throw new \RuntimeException('No feed subscribed. Add an RSS/Atom feed link in the feed settings.');
        }

        if ('' === $label) {
            return $feeds;
        }

        foreach ($feeds as $feed) {
            if (strtolower((string) $feed->getLabel()) === strtolower($label)) {
                return [$feed];
            }
        }

        throw new \InvalidArgumentException(\sprintf('No subscribed feed named "%s". Available: %s.', $label, $this->labels($feeds)));
    }

    /**
     * @return list<Feed>
     */
    private function feeds(): array
    {
        $user = $this->conversationContext->requireOwner();

        return $this->repository->findByOwner($user);
    }

    /**
     * @param list<Feed> $feeds
     */
    private function labels(array $feeds): string
    {
        return implode(', ', array_map(static fn (Feed $f): string => \sprintf('"%s"', $f->getLabel()), $feeds));
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function sortByPublishedDesc(array &$entries): void
    {
        usort($entries, static fn (array $a, array $b): int => strcmp((string) ($b['published'] ?? ''), (string) ($a['published'] ?? '')));
    }

    private function resolveSince(string $since): ?\DateTimeImmutable
    {
        if ('' === $since) {
            return null;
        }

        if ('today' === $since) {
            return new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        }

        if ('yesterday' === $since) {
            return new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC'));
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
            throw new \InvalidArgumentException(\sprintf('Invalid date format "%s". Expected YYYY-MM-DD, "today" or "yesterday".', $since));
        }

        return new \DateTimeImmutable($since.' 00:00:00', new \DateTimeZone('UTC'));
    }
}
