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

namespace App\Tool\Web;

use App\Ai\Citation\CitationRegistry;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTool('web_search', description: 'Search the web for recent, uncertain or checkable facts. Results carry refs to cite.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.web_search', 'lucide:globe', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE, bulkRead: true, capability: UserCapability::WEB_ACCESS)])]
final class WebSearchTool implements HasSourcesInterface, SetupAwareToolInterface
{
    use HasSourcesTrait;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[\SensitiveParameter]
        #[Autowire('%env(ada:ADA_WEB_SEARCH_API_KEY)%')]
        private string $apiKey,
        private CitationRegistry $citations,
    ) {
    }

    public function setupKey(): string
    {
        return 'web-search';
    }

    public function isSetUp(): bool
    {
        return '' !== $this->apiKey;
    }

    public function __invoke(
        string $query,
        #[Schema(minimum: 1, maximum: 10)]
        int $limit = 5,
    ): string {
        if ('' === $this->apiKey) {
            throw new \RuntimeException('Tavily API key not configured. Set it in the administration, under Web search.');
        }

        $response = $this->httpClient->request('POST', 'https://api.tavily.com/search', [
            'json' => [
                'api_key' => $this->apiKey,
                'query' => $query,
                'max_results' => $limit,
                'search_depth' => 'basic',
            ],
        ]);

        if (400 === $response->getStatusCode()) {
            // the request itself is what Tavily refuses (a query too long, mostly): its reason is for the model to act on
            $reason = json_decode($response->getContent(false), true)['detail']['error'] ?? null;

            throw new \InvalidArgumentException(\is_string($reason) && '' !== $reason ? 'The search was refused: '.$reason : 'The search was refused as invalid; try a shorter, simpler query.');
        }

        $data = $response->toArray();
        $results = [];

        foreach ($data['results'] ?? [] as $item) {
            $title = $item['title'] ?? '';
            $url = $item['url'] ?? '';
            $snippet = $item['content'] ?? '';
            $results[] = [
                'ref' => '' !== $url ? $this->citations->ref($url) : null,
                'title' => $title,
                'url' => $url,
                'snippet' => $snippet,
                'published_at' => $item['published_date'] ?? null,
            ];
            if ('' !== $url) {
                $this->addSource(new Source($title ?: $url, $url, $snippet));
            }
        }

        return ToolOutput::encode([
            'results' => $results,
            'total' => \count($results),
            'provider' => 'tavily',
        ]);
    }
}
