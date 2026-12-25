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

namespace App\Tests\Ai\Platform;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Platform\Usage\InclusiveUsageListener;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Each native bridge down to the HTTP request, with the options every caller of the application sends:
 * what leaves must be what that provider accepts, and what comes back must count like everywhere else.
 */
final class NativeProvidersTest extends TestCase
{
    // what AssistantStreamer, OneShotLlm and the memory tasks send, whoever answers
    private const array OPTIONS = ['max_tokens' => 512, 'prompt_cache_key' => 'ada-key', 'stream_options' => ['include_usage' => true], 'temperature' => 0.1];

    /**
     * @param list<array<string, mixed>> $events
     * @param array<string, string>      $headers
     * @param array<string, mixed>       $body
     * @param array<string, int>         $usage
     */
    #[DataProvider('provideProviders')]
    public function testAStreamedTurnSpeaksTheProvidersOwnApi(string $type, string $model, array $events, string $url, array $headers, array $body, string $thinking, array $usage): void
    {
        $request = [];
        $platform = $this->platforms($type, $request, self::sse($events))->get('p');

        $result = $platform->invoke($model, new MessageBag(Message::forSystem('Be brief.'), Message::ofUser('Hello')), ['stream' => true] + self::OPTIONS);

        $text = $reasoning = '';
        foreach ($result->asStream() as $delta) {
            $text .= $delta instanceof TextDelta ? $delta->getText() : '';
            $reasoning .= $delta instanceof ThinkingDelta ? $delta->getThinking() : '';
        }

        self::assertSame($url, $request['url']);
        foreach ($headers as $name => $value) {
            self::assertContains($name.': '.$value, $request['headers']);
        }
        foreach ($body as $key => $value) {
            self::assertSame($value, $request['body'][$key] ?? $request['body']['generationConfig'][$key] ?? null, $key);
        }
        foreach (['max_tokens', 'prompt_cache_key', 'stream_options', 'temperature'] as $key) {
            if (!\array_key_exists($key, $body)) {
                self::assertArrayNotHasKey($key, $request['body'] + ($request['body']['generationConfig'] ?? []), $key);
            }
        }

        self::assertSame('Hello there.', $text);
        self::assertSame($thinking, $reasoning);

        $counted = $result->getResult()->getMetadata()->get('token_usage');
        self::assertInstanceOf(TokenUsageInterface::class, $counted);
        self::assertSame($usage, ['input' => $counted->getPromptTokens(), 'cached' => $counted->getCachedTokens(), 'output' => $counted->getCompletionTokens()]);
        // the context gauge reads the last usage of a turn: it has to be a whole request
        $last = $counted instanceof TokenUsageAggregation ? $counted->getTokenUsages()[array_key_last($counted->getTokenUsages())] : $counted;
        self::assertSame($usage['input'] + $usage['output'], $last->getPromptTokens() + $last->getCompletionTokens());
    }

    /**
     * @return iterable<string, array{string, string, list<array<string, mixed>>, string, array<string, string>, array<string, mixed>, string, array<string, int>}>
     */
    public static function provideProviders(): iterable
    {
        yield 'anthropic' => [
            'anthropic',
            // newer than the bridge's catalogue: a name is never refused
            'claude-opus-9',
            [
                // 20 new, 300 read from the cache, 80 written to it: 400 tokens of prompt
                ['type' => 'message_start', 'message' => ['model' => 'claude-opus-9', 'usage' => ['input_tokens' => 20, 'cache_read_input_tokens' => 300, 'cache_creation_input_tokens' => 80, 'output_tokens' => 1]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Greeting.']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Hello there.']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 12]],
                ['type' => 'message_stop'],
            ],
            'https://api.anthropic.com/v1/messages',
            ['x-api-key' => 'sk-secret', 'anthropic-version' => '2023-06-01', 'anthropic-beta' => 'thinking-binding-controls-2026-08-01'],
            // a model that thinks unasked: said so, to have outdated reasoning dropped rather than refused,
            // and its cap leaves room for the thinking billed inside it
            ['model' => 'claude-opus-9', 'max_tokens' => 2048, 'stream' => true, 'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']]],
            'Greeting.',
            ['input' => 400, 'cached' => 300, 'output' => 12],
        ];

        yield 'openai' => [
            'openai',
            'gpt-9',
            [
                ['type' => 'response.created', 'response' => ['id' => 'r1']],
                ['type' => 'response.reasoning_summary_text.delta', 'delta' => 'Greeting.'],
                ['type' => 'response.reasoning_summary_text.done'],
                ['type' => 'response.output_text.delta', 'delta' => 'Hello there.'],
                ['type' => 'response.completed', 'response' => ['id' => 'r1', 'model' => 'gpt-9', 'output' => [], 'usage' => ['input_tokens' => 400, 'input_tokens_details' => ['cached_tokens' => 300], 'output_tokens' => 12, 'total_tokens' => 412]]],
            ],
            'https://api.openai.com/v1/responses',
            ['Authorization' => 'Bearer sk-secret'],
            // nothing is kept by OpenAI: the reasoning comes back encrypted, to be replayed from here
            ['model' => 'gpt-9', 'max_output_tokens' => 2048, 'prompt_cache_key' => 'ada-key', 'stream' => true, 'store' => false, 'include' => ['reasoning.encrypted_content']],
            'Greeting.',
            ['input' => 400, 'cached' => 300, 'output' => 12],
        ];

        yield 'gemini' => [
            'gemini',
            'gemini-9-pro',
            [
                ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Greeting.', 'thought' => true]]]]]],
                ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Hello there.']]], 'finishReason' => 'STOP']], 'modelVersion' => 'gemini-9-pro',
                    // the thinking is billed as output, apart from the answer
                    'usageMetadata' => ['promptTokenCount' => 400, 'cachedContentTokenCount' => 300, 'candidatesTokenCount' => 5, 'thoughtsTokenCount' => 7, 'totalTokenCount' => 412]],
            ],
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-9-pro:streamGenerateContent?alt=sse',
            ['x-goog-api-key' => 'sk-secret'],
            ['maxOutputTokens' => 2048, 'temperature' => 0.1],
            'Greeting.',
            ['input' => 400, 'cached' => 300, 'output' => 12],
        ];

        yield 'mistral' => [
            'mistral',
            'mistral-large-9',
            [
                ['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'Greeting.']]]]]]]],
                ['choices' => [['index' => 0, 'delta' => ['content' => [['type' => 'text', 'text' => 'Hello there.']]]]]],
                ['choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']], 'model' => 'mistral-large-9', 'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 12, 'total_tokens' => 412, 'prompt_tokens_details' => ['cached_tokens' => 300]]],
            ],
            'https://api.mistral.ai/v1/chat/completions',
            ['Authorization' => 'Bearer sk-secret'],
            ['model' => 'mistral-large-9', 'max_tokens' => 512, 'prompt_cache_key' => 'ada-key', 'stream_options' => ['include_usage' => true], 'temperature' => 0.1, 'stream' => true],
            'Greeting.',
            ['input' => 400, 'cached' => 300, 'output' => 12],
        ];
    }

    public function testAPlainAnthropicAnswerCountsItsCacheInItsInput(): void
    {
        $request = [];
        $platform = $this->platforms('anthropic', $request, new MockResponse(json_encode([
            'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => 'A title']],
            'usage' => ['input_tokens' => 20, 'cache_read_input_tokens' => 300, 'cache_creation_input_tokens' => 80, 'output_tokens' => 4],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]))->get('p');

        $result = $platform->invoke('claude-haiku-4-5', new MessageBag(Message::ofUser('Name it')), self::OPTIONS);

        self::assertSame('A title', $result->asText());
        // it does not think unless told to: the cap is the caller's
        self::assertSame(512, $request['body']['max_tokens']);
        // an earlier model still samples: its temperature is the administrator's
        self::assertSame(0.1, $request['body']['temperature']);
        // nor does it think unless told to
        self::assertArrayNotHasKey('thinking', $request['body']);
        $usage = $result->getResult()->getMetadata()->get('token_usage');
        self::assertInstanceOf(TokenUsageInterface::class, $usage);
        self::assertSame([400, 300, 4], [$usage->getPromptTokens(), $usage->getCachedTokens(), $usage->getCompletionTokens()]);
    }

    public function testAnAnthropicCallWithoutACapIsNotLeftToTheBridgesThousandTokens(): void
    {
        $request = [];
        $platform = $this->platforms('anthropic', $request, new MockResponse(json_encode([
            'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => 'A title']],
            'usage' => ['input_tokens' => 20, 'output_tokens' => 4],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]))->get('p');

        $platform->invoke('claude-haiku-4-5', new MessageBag(Message::ofUser('Name it')))->asText();

        self::assertSame(4096, $request['body']['max_tokens']);
        self::assertArrayNotHasKey('max_output_tokens', $request['body']);
    }

    public function testAnAnswerCutAtItsCapIsAnExceptionOnANativeBridge(): void
    {
        $request = [];
        $platform = $this->platforms('anthropic', $request, self::sse([
            ['type' => 'message_start', 'message' => ['model' => 'claude-opus-9', 'usage' => ['input_tokens' => 20, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Half of']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 2048]],
            ['type' => 'message_stop'],
        ]))->get('p');

        $text = '';
        try {
            foreach ($platform->invoke('claude-opus-9', new MessageBag(Message::ofUser('Hello')), ['stream' => true] + self::OPTIONS)->asStream() as $delta) {
                $text .= $delta instanceof TextDelta ? $delta->getText() : '';
            }
            self::fail('The bridge reports the cap as an exception: AssistantStreamer keeps what was streamed.');
        } catch (MaxOutputTokensException) {
            self::assertSame('Half of', $text);
        }
    }

    public function testAnthropicKeepsItsCacheForAnHourWhenAskedTo(): void
    {
        $answer = static fn (): MockResponse => new MockResponse(json_encode([
            'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => 'Hi']], 'usage' => ['input_tokens' => 20, 'output_tokens' => 4],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        $bag = new MessageBag(Message::forSystem('Be brief.'), Message::ofUser('Hello'));

        $request = [];
        $this->platforms('anthropic', $request, $answer())->get('p')->invoke('claude-haiku-4-5', $bag, self::OPTIONS)->asText();
        self::assertSame(['type' => 'ephemeral'], $request['body']['system'][0]['cache_control']);

        $this->platforms('anthropic', $request, $answer(), ['cache_retention' => 'long'])->get('p')->invoke('claude-haiku-4-5', $bag, self::OPTIONS)->asText();
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $request['body']['system'][0]['cache_control']);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $request['body']['messages'][0]['content'][0]['cache_control']);

        $this->platforms('anthropic', $request, $answer(), ['cache_retention' => 'none'])->get('p')->invoke('claude-haiku-4-5', $bag, self::OPTIONS)->asText();
        self::assertStringNotContainsString('cache_control', json_encode($request['body'], \JSON_THROW_ON_ERROR));
    }

    public function testOpenAiIsCalledInTheRegionOfTheProvider(): void
    {
        $request = [];
        $platform = $this->platforms('openai', $request, new MockResponse(json_encode([
            'id' => 'r1', 'model' => 'gpt-4.1', 'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hi']]]],
            'usage' => ['input_tokens' => 3, 'output_tokens' => 2, 'total_tokens' => 5],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]), ['region' => 'EU'])->get('p');

        self::assertSame('Hi', $platform->invoke('gpt-4.1', new MessageBag(Message::ofUser('Hello')), self::OPTIONS)->asText());
        self::assertSame('https://eu.api.openai.com/v1/responses', $request['url']);
    }

    public function testAGenericProviderIsLeftAsItWas(): void
    {
        $request = [];
        $platform = $this->platforms('generic', $request, new MockResponse(json_encode([
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hi'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2],
        ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]), ['base_url' => 'https://llm.example'])->get('p');

        self::assertSame('Hi', $platform->invoke('anything-1', new MessageBag(Message::ofUser('Hello')), self::OPTIONS)->asText());
        self::assertSame('https://llm.example/v1/chat/completions', $request['url']);
        self::assertSame(self::OPTIONS, array_intersect_key($request['body'], self::OPTIONS));
    }

    /**
     * @param array<string, mixed> $request filled with the url, headers and decoded body of the call
     * @param array<string, mixed> $entry
     */
    private function platforms(string $type, array &$request, MockResponse $response, array $entry = []): ConfiguredPlatforms
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$request, $response): MockResponse {
            $request = ['url' => $url, 'headers' => $options['headers'], 'body' => json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR)];

            return $response;
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ResultEvent::class, new InclusiveUsageListener());

        return new ConfiguredPlatforms(new StaticConfigStore(['platforms' => ['p' => ['type' => $type, 'api_key' => 'sk-secret'] + $entry]]), $client, $client, $dispatcher);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private static function sse(array $events): MockResponse
    {
        $body = implode('', array_map(static fn (array $event): string => 'data: '.json_encode($event, \JSON_THROW_ON_ERROR)."\n\n", $events));

        return new MockResponse($body, ['response_headers' => ['content-type' => 'text/event-stream']]);
    }
}
