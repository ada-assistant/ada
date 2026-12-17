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

namespace App\Tool\News;

use App\Ai\Citation\CitationRegistry;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

#[AsTool('news_headlines', description: "Ranked news headlines: a country's front page, a town's local news or a topic. Keep the feed's order.", method: 'headlines',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.news_check', 'lucide:newspaper', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::ASSISTANT, bulkRead: true)])]
#[AsTool('news_search', description: 'Search news articles by keyword or phrase, optionally restricted to a recent time window.', method: 'search',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.news_check', 'lucide:newspaper', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::ASSISTANT, bulkRead: true)])]
final class GoogleNewsTool implements HasSourcesInterface
{
    use HasSourcesTrait;
    use ToolArgumentGuards;

    private const string BASE_URL = 'https://news.google.com/rss';

    /** @var list<string> */
    private const array TOPICS = ['world', 'nation', 'business', 'technology', 'entertainment', 'sports', 'science', 'health'];

    // a plain char cap on the assembled JSON, well under ExplainingToolbox's global 20_000 net —
    // this one fires first and can say exactly which items it dropped
    private const int MAX_RESULT_CHARS = 12_000;

    public function __construct(
        private GoogleNewsFeedParser $parser,
        private CitationRegistry $citations,
    ) {
    }

    /**
     * @param string       $country  Lowercase ISO 3166-1 alpha-2, e.g. "fr"
     * @param string       $lang     ISO-639-1; defaults to $country's own code
     * @param string       $location A town or city — switches to that town's local news, taking precedence over $topic
     * @param list<string> $exclude  Keywords or outlet names to drop from the results (case/accent-insensitive)
     */
    public function headlines(
        string $country = 'fr',
        string $lang = '',
        string $location = '',
        #[Schema(enum: self::TOPICS)]
        string $topic = '',
        array $exclude = [],
        #[Schema(minimum: 1, maximum: 40)]
        int $max = 15,
    ): string {
        [$country, $lang] = $this->resolveLocale($country, $lang);

        if ('' !== $location) {
            $url = \sprintf('%s/headlines/section/geo/%s?%s', self::BASE_URL, rawurlencode($location), $this->query($country, $lang));
            $scope = 'local';
            $label = \sprintf('Local news: %s', $location);
            $hint = \sprintf('No local news feed for "%s". Check the spelling, or try the nearest larger town.', $location);
        } elseif ('' !== $topic) {
            if (!\in_array($topic, self::TOPICS, true)) {
                throw new \InvalidArgumentException(\sprintf('Parameter "topic" must be one of: %s.', implode(', ', self::TOPICS)));
            }
            $url = \sprintf('%s/headlines/section/topic/%s?%s', self::BASE_URL, strtoupper($topic), $this->query($country, $lang));
            $scope = 'topic';
            $label = \sprintf('Topic: %s', $topic);
            $hint = \sprintf('No "%s" topic feed for country "%s".', $topic, $country);
        } else {
            $url = \sprintf('%s?%s', self::BASE_URL, $this->query($country, $lang));
            $scope = 'top';
            $label = \sprintf('Top stories: %s', strtoupper($country));
            $hint = \sprintf('No news feed for country "%s".', $country);
        }

        return $this->respond($scope, $label, $country, $lang, $this->parser->fetch($url, $hint), $exclude, $max);
    }

    /**
     * @param string       $country Lowercase ISO 3166-1 alpha-2, e.g. "fr"
     * @param string       $lang    ISO-639-1; defaults to $country's own code
     * @param list<string> $exclude Keywords or outlet names to drop from the results (case/accent-insensitive)
     */
    public function search(
        string $q,
        string $country = 'fr',
        string $lang = '',
        #[Schema(enum: ['', '1d', '7d', '30d'])]
        string $when = '',
        array $exclude = [],
        #[Schema(minimum: 1, maximum: 40)]
        int $max = 15,
    ): string {
        $q = $this->requireString($q, 'q');
        [$country, $lang] = $this->resolveLocale($country, $lang);

        $query = '' !== $when ? \sprintf('%s when:%s', $q, $when) : $q;
        $url = \sprintf('%s/search?%s', self::BASE_URL, $this->query($country, $lang, $query));

        $items = $this->parser->fetch($url, \sprintf('No results for "%s".', $q));

        return $this->respond('search', \sprintf('Search: %s', $q), $country, $lang, $items, $exclude, $max);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveLocale(string $country, string $lang): array
    {
        $country = mb_strtolower($country);
        if (1 !== preg_match('/^[a-z]{2}$/', $country)) {
            throw new \InvalidArgumentException(\sprintf('Parameter "country" must be a 2-letter ISO 3166-1 code, got "%s".', $country));
        }

        $lang = '' !== $lang ? mb_strtolower($lang) : $country;
        if (1 !== preg_match('/^[a-z]{2}$/', $lang)) {
            throw new \InvalidArgumentException(\sprintf('Parameter "lang" must be a 2-letter ISO 639-1 code, got "%s".', $lang));
        }

        return [$country, $lang];
    }

    private function query(string $country, string $lang, ?string $q = null): string
    {
        $params = null !== $q ? ['q' => $q] : [];
        $params += ['hl' => $lang, 'gl' => strtoupper($country), 'ceid' => \sprintf('%s:%s', strtoupper($country), $lang)];

        return http_build_query($params);
    }

    /**
     * @param list<array{title: string, source: string, link: string, published_at: ?string, sources_count: int, related_sources: list<string>}> $items
     * @param list<string>                                                                                                                       $exclude
     */
    private function respond(string $scope, string $label, string $country, string $lang, array $items, array $exclude, int $max): string
    {
        $max = clamp($max, 1, 40);
        $needles = array_map($this->normalize(...), array_filter($exclude, static fn (string $term): bool => '' !== $term));

        $items = array_values(array_filter(
            $items,
            fn (array $item) => !$this->matchesAny($item['title'], $item['source'], $needles),
        ));

        $total = \count($items);
        $items = \array_slice($items, 0, $max);
        $clustered = null !== array_find($items, static fn (array $item): bool => $item['sources_count'] > 1);

        $articles = [];
        $truncated = false;
        foreach ($items as $item) {
            if ('' !== $item['link']) {
                $this->addSource(new Source($item['title'] ?: $item['link'], $item['link'], ''));
            }

            $articles[] = [
                'ref' => '' !== $item['link'] ? $this->citations->ref($item['link']) : null,
                'title' => $item['title'],
                'source' => $item['source'],
                'published_at' => $item['published_at'],
                'sources_count' => $item['sources_count'],
                'related_sources' => $item['related_sources'],
            ];

            // guard the JSON handed to the model, not the sources — the link still reaches the UI above
            if (\strlen(ToolOutput::encode($articles)) > self::MAX_RESULT_CHARS) {
                array_pop($articles);
                $truncated = true;
                break;
            }
        }

        return ToolOutput::encode([
            'scope' => $scope,
            'label' => $label,
            'country' => $country,
            'lang' => $lang,
            'clustered' => $clustered,
            'articles' => $articles,
            'total' => $total,
            'truncated' => $truncated,
            'note' => $truncated ? 'Result truncated to fit the response budget — do not repeat this call with the same parameters.' : null,
        ]);
    }

    /**
     * @param list<string> $needles
     */
    private function matchesAny(string $title, string $source, array $needles): bool
    {
        if ([] === $needles) {
            return false;
        }

        $haystack = $this->normalize($title.' '.$source);

        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $value): string
    {
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT', $value);

        return mb_strtolower(false !== $transliterated ? $transliterated : $value);
    }
}
