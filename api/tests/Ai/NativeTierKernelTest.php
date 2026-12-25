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

namespace App\Tests\Ai;

use App\Ai\AgentFactory;
use App\Ai\ConversationContext;
use App\Ai\Tier\ConfiguredTiers;
use App\Config\InstanceConfigStore;
use App\Entity\Conversation;
use App\Tests\Double\StaticConfigStore;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The compiled agent on a tier whose provider has a bridge of its own: the prompt, the tools and a
 * whole tool round go through that provider's own API, the reasoning it signs included.
 */
final class NativeTierKernelTest extends KernelTestCase
{
    public function testAToolRoundOnAnAnthropicTierReplaysItsSignedReasoning(): void
    {
        $answers = [
            [
                ['type' => 'thinking', 'thinking' => 'I should read the skill.', 'signature' => 'sig-1'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'skill_read', 'input' => ['skill_id' => 'no-such-skill']],
            ],
            [['type' => 'text', 'text' => 'Done.']],
        ];
        [$result, $requests] = $this->turn(
            ['type' => 'anthropic', 'api_key' => 'k'],
            ['model' => 'claude-opus-5-5', 'reasoning' => [
                'balanced' => ['label' => 'Balanced', 'options' => ['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => 'medium']]],
            ]],
            array_map(static fn (array $content): array => [
                'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => $content,
                'stop_reason' => 'tool_use' === ($content[1]['type'] ?? null) ? 'tool_use' : 'end_turn',
                'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 90, 'output_tokens' => 5],
            ], $answers),
        );

        self::assertSame('Done.', $result->getContent());
        self::assertCount(2, $requests);

        [$first, $second] = $requests;
        self::assertSame('https://api.anthropic.com/v1/messages', $first['url']);
        self::assertSame('claude-opus-5-5', $first['body']['model']);
        self::assertSame(2048, $first['body']['max_tokens']);
        // the tools of a turn move (a skill read, the last round): reasoning that no longer matches is dropped, not refused
        self::assertSame(['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']], $first['body']['thinking']);
        self::assertContains('anthropic-beta: thinking-binding-controls-2026-08-01', $first['headers']);
        self::assertSame(['effort' => 'medium'], $first['body']['output_config']);
        // ours, or refused by this model: never sent
        self::assertSame([], array_intersect_key($first['body'], array_flip(['ada_tier', 'prompt_cache_key', 'stream_options', 'temperature'])));
        self::assertNotSame('', trim(json_encode($first['body']['system'], \JSON_THROW_ON_ERROR), '"[]'));
        self::assertContains('skill_read', array_column($first['body']['tools'], 'name'));
        self::assertArrayHasKey('input_schema', $first['body']['tools'][0]);

        // the reasoning goes back with its signature, ahead of the call it led to, then the result
        $replayed = $second['body']['messages'];
        self::assertSame(['user', 'assistant', 'user'], array_column($replayed, 'role'));
        self::assertSame(['type' => 'thinking', 'thinking' => 'I should read the skill.', 'signature' => 'sig-1'], $replayed[1]['content'][0]);
        self::assertSame(['tool_use', 'toolu_1'], [$replayed[1]['content'][1]['type'], $replayed[1]['content'][1]['id']]);
        self::assertSame(['tool_result', 'toolu_1'], [$replayed[2]['content'][0]['type'], $replayed[2]['content'][0]['tool_use_id']]);

        // each request read 90 of its 100 prompt tokens from the cache
        $usage = $result->getMetadata()->get('token_usage');
        self::assertSame([200, 180, 10], [$usage->getPromptTokens(), $usage->getCachedTokens(), $usage->getCompletionTokens()]);
    }

    public function testAToolRoundOnAnOpenAiTierStoresNothingAndReplaysItsEncryptedReasoning(): void
    {
        $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [['type' => 'summary_text', 'text' => 'I should read the skill.']], 'encrypted_content' => 'enc-1'];
        $usage = ['input_tokens' => 100, 'input_tokens_details' => ['cached_tokens' => 90], 'output_tokens' => 5, 'total_tokens' => 105];

        [$result, $requests] = $this->turn(
            ['type' => 'openai', 'api_key' => 'sk-k'],
            ['model' => 'gpt-5.5', 'reasoning' => [
                'balanced' => ['label' => 'Balanced', 'options' => ['reasoning' => ['effort' => 'medium', 'summary' => 'auto']]],
            ]],
            [
                ['id' => 'r1', 'model' => 'gpt-5.5', 'status' => 'completed', 'usage' => $usage, 'output' => [
                    $reasoning,
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'skill_read', 'arguments' => '{"skill_id":"no-such-skill"}', 'status' => 'completed'],
                ]],
                ['id' => 'r2', 'model' => 'gpt-5.5', 'status' => 'completed', 'usage' => $usage, 'output' => [
                    ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.']]],
                ]],
            ],
        );

        self::assertSame('Done.', $result->getContent());
        self::assertCount(2, $requests);

        [$first, $second] = $requests;
        self::assertSame('https://api.openai.com/v1/responses', $first['url']);
        // the Responses API would keep the conversation thirty days, and replay reasoning from what it kept
        self::assertFalse($first['body']['store']);
        self::assertSame(['reasoning.encrypted_content'], $first['body']['include']);
        self::assertSame(2048, $first['body']['max_output_tokens']);
        self::assertSame('ada-k', $first['body']['prompt_cache_key']);
        self::assertSame([], array_intersect_key($first['body'], array_flip(['ada_tier', 'max_tokens', 'stream_options', 'temperature'])));
        self::assertContains('skill_read', array_column($first['body']['tools'], 'name'));

        // the reasoning goes back whole, encrypted content included, ahead of the call it led to
        $types = array_column($second['body']['input'], 'type');
        self::assertSame(['reasoning', 'function_call', 'function_call_output'], \array_slice($types, -3));
        self::assertContains($reasoning, $second['body']['input']);

        $counted = $result->getMetadata()->get('token_usage');
        self::assertSame([200, 180, 10], [$counted->getPromptTokens(), $counted->getCachedTokens(), $counted->getCompletionTokens()]);
    }

    public function testAToolRoundOnAGeminiTierReplaysItsThoughtSignature(): void
    {
        $usage = ['promptTokenCount' => 100, 'cachedContentTokenCount' => 90, 'candidatesTokenCount' => 3, 'thoughtsTokenCount' => 2, 'totalTokenCount' => 105];

        [$result, $requests] = $this->turn(
            ['type' => 'gemini', 'api_key' => 'k'],
            ['model' => 'gemini-3.5-flash', 'reasoning' => [
                'balanced' => ['label' => 'Balanced', 'options' => ['thinkingConfig' => ['thinkingLevel' => 'medium', 'includeThoughts' => true]]],
            ]],
            [
                ['modelVersion' => 'gemini-3.5-flash', 'usageMetadata' => $usage, 'candidates' => [['finishReason' => 'STOP', 'content' => ['role' => 'model', 'parts' => [
                    ['text' => 'I should read the skill.', 'thought' => true],
                    ['functionCall' => ['id' => 'call_1', 'name' => 'skill_read', 'args' => ['skill_id' => 'no-such-skill']], 'thoughtSignature' => 'sig-g'],
                ]]]]],
                ['modelVersion' => 'gemini-3.5-flash', 'usageMetadata' => $usage, 'candidates' => [['finishReason' => 'STOP', 'content' => ['role' => 'model', 'parts' => [['text' => 'Done.']]]]]],
            ],
        );

        self::assertSame('Done.', $result->getContent());
        self::assertCount(2, $requests);

        [$first, $second] = $requests;
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent', $first['url']);
        self::assertSame(['thinkingLevel' => 'medium', 'includeThoughts' => true], $first['body']['generationConfig']['thinkingConfig']);
        self::assertSame(2048, $first['body']['generationConfig']['maxOutputTokens']);
        self::assertSame([], array_intersect_key($first['body']['generationConfig'], array_flip(['ada_tier', 'max_tokens', 'prompt_cache_key', 'stream_options'])));
        self::assertContains('skill_read', array_column($first['body']['tools'][0]['functionDeclarations'], 'name'));

        // the call goes back with the signature Gemini put on it: without it the next round is refused
        $parts = array_merge(...array_column($second['body']['contents'], 'parts'));
        $call = array_values(array_filter($parts, static fn (array $part): bool => isset($part['functionCall'])))[0];
        self::assertSame('sig-g', $call['thoughtSignature']);
        self::assertSame('skill_read', $call['functionCall']['name']);

        // the thinking is output: 3 tokens of answer and 2 of thought, twice
        $counted = $result->getMetadata()->get('token_usage');
        self::assertSame([200, 180, 10], [$counted->getPromptTokens(), $counted->getCachedTokens(), $counted->getCompletionTokens()]);
    }

    /**
     * One turn of the compiled agent on a tier of the given provider, answered in order by $answers.
     *
     * @param array<string, mixed>       $platform
     * @param array<string, mixed>       $model
     * @param list<array<string, mixed>> $answers
     *
     * @return array{ResultInterface, list<array{url: string, headers: list<string>, body: array<string, mixed>}>}
     */
    private function turn(array $platform, array $model, array $answers): array
    {
        self::bootKernel();
        self::getContainer()->set(InstanceConfigStore::class, new StaticConfigStore([
            'platforms' => ['native' => $platform],
            'models' => ['m' => ['platform' => 'native'] + $model],
            'agents' => ['smart' => ['model' => 'm', 'label' => 'Smart', 'default' => true]],
        ]));

        $requests = [];
        self::getContainer()->set('app.ai.http_client.configured', new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$answers): MockResponse {
            $requests[] = ['url' => $url, 'headers' => $options['headers'], 'body' => json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR)];

            return new MockResponse(json_encode(array_shift($answers), \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $tier = self::getContainer()->get(ConfiguredTiers::class)->get('smart');
        self::assertNotNull($tier);
        self::getContainer()->get(ConversationContext::class)->set((new Conversation())->setModel('smart'));

        $result = (new AgentFactory(self::getContainer()->get('ai.agent.'.AgentFactory::AGENT)))
            ->agentFor($tier)
            ->call(new MessageBag(Message::ofUser('Hello')), $tier->callOptions(['max_tokens' => 2048, 'prompt_cache_key' => 'ada-k', 'temperature' => 0.2]))
            ->getResult();

        return [$result, $requests];
    }
}
