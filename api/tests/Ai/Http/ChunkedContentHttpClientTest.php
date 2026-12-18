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

namespace App\Tests\Ai\Http;

use App\Ai\Http\ChunkedContentHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChunkedContentHttpClientTest extends TestCase
{
    private const URL = 'https://api.example.test/v1/chat/completions';

    /**
     * @param list<string> $body
     *
     * @return list<array<string, mixed>> the decoded `data:` payloads the caller reads
     */
    private function stream(array $body, string $type = 'text/event-stream', int $status = 200): array
    {
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => $type]])));
        $response = $client->request('POST', self::URL, ['json' => ['stream' => true]]);

        $content = '';
        foreach ($client->stream($response) as $chunk) {
            $content .= $chunk->getContent();
        }

        $events = [];
        foreach (explode("\n", $content) as $line) {
            if (str_starts_with($line, 'data: ') && '[DONE]' !== substr($line, 6)) {
                $events[] = json_decode(substr($line, 6), true, flags: \JSON_THROW_ON_ERROR);
            }
        }

        return $events;
    }

    public function testThinkingPartsMoveToReasoningContentAndTextStaysTheAnswer(): void
    {
        $thinking = json_encode(['choices' => [['index' => 0, 'delta' => ['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'step é']]]]]]]]);
        $answer = json_encode(['choices' => [['index' => 0, 'delta' => ['content' => [['type' => 'text', 'text' => 'Hello']]]]]]);

        $events = $this->stream(["data: $thinking\n\n", "data: $answer\n\n", "data: [DONE]\n\n"]);

        self::assertSame('step é', $events[0]['choices'][0]['delta']['reasoning_content']);
        self::assertArrayNotHasKey('content', $events[0]['choices'][0]['delta']);
        self::assertSame('Hello', $events[1]['choices'][0]['delta']['content']);
    }

    public function testAnEventSplitAcrossNetworkChunksIsStillRewritten(): void
    {
        $event = 'data: '.json_encode(['choices' => [['delta' => ['content' => [['type' => 'thinking', 'thinking' => 'abc']]]]]])."\n\n";
        $cut = (int) (\strlen($event) / 2);

        $events = $this->stream([substr($event, 0, $cut), substr($event, $cut)]);

        self::assertCount(1, $events);
        self::assertSame('abc', $events[0]['choices'][0]['delta']['reasoning_content']);
    }

    public function testAStringContentPassesThroughByteForByte(): void
    {
        $line = 'data: {"choices":[{"delta":{"content":"Hi \u00e9"}}],"usage":null}';
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse(["$line\n\n", "data: [DONE]\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']])));

        $content = '';
        foreach ($client->stream($client->request('POST', self::URL)) as $chunk) {
            $content .= $chunk->getContent();
        }

        self::assertSame("$line\n\ndata: [DONE]\n\n", $content);
    }

    public function testANonStreamedCompletionIsFlattened(): void
    {
        $body = json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => [
            ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'hmm']]],
            ['type' => 'text', 'text' => 'Answer'],
        ]]]]]);
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']])));

        $data = $client->request('POST', self::URL)->toArray();

        self::assertSame('Answer', $data['choices'][0]['message']['content']);
        self::assertSame('hmm', $data['choices'][0]['message']['reasoning_content']);
    }

    public function testAnErrorResponseIsLeftAlone(): void
    {
        $body = '{"error":{"message":"content: [bad]"}}';
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse($body, ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']])));

        self::assertSame($body, $client->request('POST', self::URL)->getContent(false));
    }

    public function testOtherEndpointsAreNotTouched(): void
    {
        $body = '{"data":[{"content":[{"type":"text","text":"x"}]}]}';
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']])));

        self::assertSame($body, $client->request('POST', 'https://api.example.test/v1/embeddings')->getContent());
    }
}
