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

namespace App\Tests\Ai\Platform\Dialect;

use App\Ai\Platform\Dialect\Dialects;
use App\Enum\ProviderType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What each type of provider is told, by family of model: a family is read from a name, and a name
 * read wrong is a 400 on every message of a tier.
 */
final class ProviderDialectTest extends TestCase
{
    private const array NEUTRAL = ['max_tokens' => 512, 'prompt_cache_key' => 'k', 'stream_options' => ['include_usage' => true], 'temperature' => 0.2];

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideCalls')]
    public function testOptionsAreSaidTheProvidersWay(ProviderType $type, string $model, array $options, array $expected): void
    {
        self::assertEquals($expected, Dialects::of($type)->adaptOptions($model, $options));
    }

    /**
     * @return iterable<string, array{ProviderType, string, array<string, mixed>, array<string, mixed>}>
     */
    public static function provideCalls(): iterable
    {
        $binding = ['thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']], 'beta_features' => ['thinking-binding-controls-2026-08-01']];

        yield 'claude before 4.6 samples and thinks only when told' => [ProviderType::ANTHROPIC, 'claude-haiku-4-5-20251001', self::NEUTRAL, ['max_tokens' => 512, 'temperature' => 0.2]];
        yield 'claude 4.6 to 4.8 no longer samples, and still thinks only when told' => [ProviderType::ANTHROPIC, 'claude-opus-4-8', self::NEUTRAL, ['max_tokens' => 512]];
        yield 'claude 4.x told to think has its outdated reasoning dropped' => [
            ProviderType::ANTHROPIC, 'claude-sonnet-4-6', ['thinking' => ['type' => 'adaptive', 'display' => 'summarized']] + self::NEUTRAL,
            ['max_tokens' => 2048, 'thinking' => ['type' => 'adaptive', 'display' => 'summarized', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']], 'beta_features' => $binding['beta_features']],
        ];
        yield 'claude 5 thinks unasked' => [ProviderType::ANTHROPIC, 'claude-sonnet-5-6', self::NEUTRAL, ['max_tokens' => 2048] + $binding];
        yield 'fable thinks unasked' => [ProviderType::ANTHROPIC, 'claude-fable-5-2', self::NEUTRAL, ['max_tokens' => 2048] + $binding];
        yield 'a cap above the room is kept' => [ProviderType::ANTHROPIC, 'claude-opus-5-6', ['max_tokens' => 32000], ['max_tokens' => 32000] + $binding];
        yield 'a choice of the administrator on the binding is kept' => [
            ProviderType::ANTHROPIC, 'claude-opus-5-6', ['max_tokens' => 4096, 'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'error']], 'beta_features' => ['other-beta']],
            ['max_tokens' => 4096, 'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'error']], 'beta_features' => ['other-beta', 'thinking-binding-controls-2026-08-01']],
        ];
        yield 'claude without a cap gets one' => [ProviderType::ANTHROPIC, 'claude-3-5-haiku-latest', [], ['max_tokens' => 4096]];

        yield 'a gpt that samples stores nothing' => [ProviderType::OPENAI, 'gpt-4.1-mini', self::NEUTRAL, ['max_output_tokens' => 512, 'prompt_cache_key' => 'k', 'temperature' => 0.2, 'store' => false]];
        yield 'a chat alias samples too' => [ProviderType::OPENAI, 'gpt-5.3-chat-latest', self::NEUTRAL, ['max_output_tokens' => 512, 'prompt_cache_key' => 'k', 'temperature' => 0.2, 'store' => false]];
        yield 'a gpt that reasons hands its reasoning back encrypted' => [ProviderType::OPENAI, 'gpt-5.5', self::NEUTRAL, ['max_output_tokens' => 2048, 'prompt_cache_key' => 'k', 'store' => false, 'include' => ['reasoning.encrypted_content']]];
        yield 'an o-series model reasons' => [ProviderType::OPENAI, 'o4-mini', self::NEUTRAL, ['max_output_tokens' => 2048, 'prompt_cache_key' => 'k', 'store' => false, 'include' => ['reasoning.encrypted_content']]];
        yield 'an administrator who wants responses stored replays them by id' => [ProviderType::OPENAI, 'gpt-5.5', ['store' => true] + self::NEUTRAL, ['max_output_tokens' => 2048, 'prompt_cache_key' => 'k', 'store' => true]];

        yield 'a gemini that thinks' => [ProviderType::GEMINI, 'gemini-3.5-flash', self::NEUTRAL, ['max_output_tokens' => 2048, 'temperature' => 0.2]];
        yield 'a gemini that does not' => [ProviderType::GEMINI, 'gemini-2.0-flash', self::NEUTRAL, ['max_output_tokens' => 512, 'temperature' => 0.2]];

        yield 'claude is forbidden a tool call its own way' => [ProviderType::ANTHROPIC, 'claude-opus-4-8', ['tool_choice' => 'none'] + self::NEUTRAL, ['max_tokens' => 512, 'tool_choice' => ['type' => 'none']]];
        yield 'gemini is forbidden a tool call beside its generation config' => [ProviderType::GEMINI, 'gemini-2.0-flash', ['tool_choice' => 'none'] + self::NEUTRAL, ['max_output_tokens' => 512, 'temperature' => 0.2, 'tool_config' => ['function_calling_config' => ['mode' => 'NONE']]]];
        yield 'openai is forbidden a tool call in the shared words' => [ProviderType::OPENAI, 'gpt-4.1-mini', ['tool_choice' => 'none'] + self::NEUTRAL, ['max_output_tokens' => 512, 'prompt_cache_key' => 'k', 'temperature' => 0.2, 'store' => false, 'tool_choice' => 'none']];

        yield 'mistral speaks the language of the application' => [ProviderType::MISTRAL, 'mistral-large-latest', self::NEUTRAL, self::NEUTRAL];
        yield 'so does any compatible server' => [ProviderType::GENERIC, 'anything', self::NEUTRAL, self::NEUTRAL];
    }

    #[DataProvider('providePresets')]
    public function testReasoningPresetsFitTheFamily(ProviderType $type, string $model, int $modes): void
    {
        $presets = Dialects::of($type)->reasoningPresets($model);

        self::assertCount($modes, $presets);
        if (0 === $modes) {
            return;
        }

        self::assertCount(1, array_filter($presets, static fn (array $mode): bool => true === ($mode['default'] ?? false)));
        self::assertCount(1, array_filter($presets, static fn (array $mode): bool => true === ($mode['internal'] ?? false)));
        // an internal task runs on a cap of its own: its mode carries none
        self::assertArrayNotHasKey('max_tokens', array_values(array_filter($presets, static fn (array $mode): bool => true === ($mode['internal'] ?? false)))[0]['options']);
    }

    /**
     * @return iterable<string, array{ProviderType, string, int}>
     */
    public static function providePresets(): iterable
    {
        yield 'a budget in tokens is the administrator\'s to fit' => [ProviderType::ANTHROPIC, 'claude-haiku-4-5', 0];
        yield 'adaptive thinking' => [ProviderType::ANTHROPIC, 'claude-opus-5-6', 3];
        yield 'reasoning effort' => [ProviderType::OPENAI, 'gpt-5.5', 3];
        yield 'a thinking budget' => [ProviderType::GEMINI, 'gemini-2.5-pro', 2];
        yield 'a thinking level' => [ProviderType::GEMINI, 'gemini-3.5-flash', 3];
        yield 'on or off' => [ProviderType::MISTRAL, 'magistral-medium-latest', 2];
        yield 'nothing known' => [ProviderType::GENERIC, 'anything', 0];
    }
}
