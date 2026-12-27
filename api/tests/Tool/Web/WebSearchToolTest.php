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

namespace App\Tests\Tool\Web;

use App\Ai\Citation\CitationRegistry;
use App\Tool\Web\WebSearchTool;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WebSearchToolTest extends TestCase
{
    private function makeTool(
        ?HttpClientInterface $client = null,
        string $apiKey = 'test-api-key',
    ): WebSearchTool {
        return new WebSearchTool(
            $client ?? $this->createStub(HttpClientInterface::class),
            $apiKey,
            new CitationRegistry(),
        );
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private function stubResponse(array $results = []): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('toArray')->willReturn(['results' => $results]);

        return $response;
    }

    // --- Setup gating ---

    public function testIsSetUpReflectsApiKeyPresence(): void
    {
        self::assertTrue($this->makeTool(apiKey: 'a-key')->isSetUp());
        self::assertFalse($this->makeTool(apiKey: '')->isSetUp());
    }

    public function testSetupKeyMatchesSkillId(): void
    {
        self::assertSame('web-search', $this->makeTool()->setupKey());
    }

    // --- Guard: missing API key ---

    public function testThrowsWhenApiKeyIsEmpty(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tavily API key not configured');

        $this->makeTool(apiKey: '')(query: 'anything');
    }

    // --- A request Tavily refuses ---

    public function testARefusedQueryGivesTheModelTavilysReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The search was refused: Query is too long. Max query length is 400 characters.');

        $this->makeTool($this->refusing('{"detail":{"error":"Query is too long. Max query length is 400 characters."}}'))(query: str_repeat('a', 500));
    }

    public function testARefusalWithoutAReasonStillTellsTheModelWhatToDo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('try a shorter, simpler query');

        $this->makeTool($this->refusing('<html>Bad Request</html>'))(query: 'anything');
    }

    private function refusing(string $body): HttpClientInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(400);
        $response->method('getContent')->willReturn($body);
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($response);

        return $client;
    }

    // --- Happy path ---

    public function testCallsTavilyEndpointWithPayload(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://api.tavily.com/search',
                $this->callback(static fn (array $opts): bool => 'test-api-key' === ($opts['json']['api_key'] ?? null)
                    && 'symfony ai' === ($opts['json']['query'] ?? null)
                    && 3 === ($opts['json']['max_results'] ?? null)
                    && 'basic' === ($opts['json']['search_depth'] ?? null)
                )
            )
            ->willReturn($this->stubResponse());

        $this->makeTool($client)(query: 'symfony ai', limit: 3);
    }

    public function testReturnsResults(): void
    {
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($this->stubResponse([
            [
                'title' => 'Symfony AI',
                'url' => 'https://symfony.com/ai',
                'content' => 'The AI component of Symfony.',
                'published_date' => '2026-06-01',
            ],
        ]));

        $result = $this->makeTool($client)(query: 'symfony ai');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        self::assertSame('tavily', $data['provider']);
        self::assertSame(1, $data['total']);
        self::assertCount(1, $data['results']);

        $hit = $data['results'][0];
        self::assertSame('Symfony AI', $hit['title']);
        self::assertSame('https://symfony.com/ai', $hit['url']);
        self::assertSame('The AI component of Symfony.', $hit['snippet']);
        self::assertSame('2026-06-01', $hit['published_at']);
    }

    public function testExposesResultsAsSources(): void
    {
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($this->stubResponse([
            ['title' => 'A', 'url' => 'https://a.example/1', 'content' => 'first'],
            ['title' => 'B', 'url' => 'https://b.example/2', 'content' => 'second'],
        ]));

        $tool = $this->makeTool($client);
        $tool(query: 'anything');

        self::assertCount(2, $tool->getSourceCollection());
    }

    public function testResultsCarryTheirCitationNumber(): void
    {
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($this->stubResponse([
            ['title' => 'A', 'url' => 'https://a.example/1', 'content' => 'first'],
            ['title' => 'No link', 'content' => 'x'],
            ['title' => 'B', 'url' => 'https://b.example/2', 'content' => 'second'],
        ]));

        $data = json_decode($this->makeTool($client)(query: 'anything'), true);

        self::assertSame(['[1]', null, '[2]'], array_column($data['results'], 'ref'));
    }

    public function testSkipsSourceWhenUrlIsMissing(): void
    {
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($this->stubResponse([
            ['title' => 'No URL', 'content' => 'orphan'],
        ]));

        $tool = $this->makeTool($client);
        $result = $tool(query: 'anything');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        self::assertCount(1, $data['results']);
        self::assertSame('', $data['results'][0]['url']);
        self::assertCount(0, $tool->getSourceCollection());
    }
}
