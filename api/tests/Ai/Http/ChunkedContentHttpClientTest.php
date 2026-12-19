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

    private function sentBody(string $url, string $body): string
    {
        $sent = '';
        $client = new ChunkedContentHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = $options['body'];

            return new MockResponse('{}', ['response_headers' => ['content-type' => 'application/json']]);
        }));
        $client->request('POST', $url, ['body' => $body])->getContent();

        return $sent;
    }

    public function testAToolWithoutArgumentsGetsAnEmptyParametersObject(): void
    {
        $body = '{"tools":[{"type":"function","function":{"name":"a","description":"d"}},{"type":"function","function":{"name":"b","parameters":{"type":"object","properties":{"x":{"type":"string"}}}}}]}';

        $sent = $this->sentBody('https://api.example.test/v1/chat/completions', $body);

        self::assertStringContainsString('"name":"a","description":"d","parameters":{"type":"object","properties":{}}', $sent);
        self::assertStringContainsString('"properties":{"x":{"type":"string"}}', $sent);
    }

    public function testMistralGetsTheReplayedReasoningAsThinkingParts(): void
    {
        $body = json_encode(['messages' => [
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'assistant', 'content' => null, 'reasoning_content' => 'plan', 'tool_calls' => [['id' => '1']]],
            ['role' => 'assistant', 'content' => 'Answer', 'reasoning_content' => 'more'],
        ]]);

        $messages = json_decode($this->sentBody('https://api.mistral.ai/v1/chat/completions', $body), true)['messages'];

        self::assertSame('hi', $messages[0]['content']);
        self::assertSame([['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'plan']]]], $messages[1]['content']);
        self::assertSame([['id' => '1']], $messages[1]['tool_calls']);
        self::assertSame([
            ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'more']]],
            ['type' => 'text', 'text' => 'Answer'],
        ], $messages[2]['content']);
        self::assertArrayNotHasKey('reasoning_content', $messages[1]);
        self::assertArrayNotHasKey('reasoning_content', $messages[2]);
    }

    public function testAnotherHostKeepsReasoningContent(): void
    {
        $body = '{"messages":[{"role":"assistant","content":"a","reasoning_content":"r"}]}';

        self::assertSame($body, $this->sentBody('https://llm.example.test/v1/chat/completions', $body));
    }

    public function testARequestNeedingNoRewriteIsSentByteForByte(): void
    {
        $body = '{"messages":[{"role":"user","content":"hi"}],"tools":[{"type":"function","function":{"name":"a","parameters":{"type":"object","properties":{}}}}]}';

        self::assertSame($body, $this->sentBody('https://api.mistral.ai/v1/chat/completions', $body));
    }

    public function testOtherEndpointsAreNotTouched(): void
    {
        $body = '{"data":[{"content":[{"type":"text","text":"x"}]}]}';
        $client = new ChunkedContentHttpClient(new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']])));

        self::assertSame($body, $client->request('POST', 'https://api.example.test/v1/embeddings')->getContent());
    }
}
