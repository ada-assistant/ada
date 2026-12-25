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

namespace App\Ai\Platform\Dialect;

use App\Ai\Platform\PermissiveModelCatalog;
use App\Ai\Round\Round;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\Factory;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Anthropic's Messages API: usage comes with the stream, the cache is the bridge's own "cache_control"
 * marks, and the models since 4.6 think on their own ("adaptive") and refuse a sampling knob.
 */
final class AnthropicDialect implements ProviderDialect
{
    // Claude 3.x and 4.0 to 4.5: a thinking budget in tokens, and "temperature" still accepted
    private const string EARLIER_MODELS = '/^claude-(3-|(opus|sonnet|haiku)-4(-[0-5])?(-\d{8})?$)/';

    // the generations that think without being asked to: leaving "thinking" out is "adaptive" there
    private const string THINKING_MODELS = '/^claude-((fable|mythos)-|(opus|sonnet|haiku)-([5-9]|\d{2,})(-|$))/';
    private const string BINDING_CONTROLS = 'thinking-binding-controls-2026-08-01';

    // the API requires a cap, and the bridge's own default for a call that gives none is 1000 tokens
    private const int DEFAULT_OUTPUT = 4096;

    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface
    {
        return Factory::createPlatform($platform['api_key'], $httpClient, new PermissiveModelCatalog($this->catalog(), Claude::class), eventDispatcher: $eventDispatcher, cacheRetention: $platform['cache_retention'] ?? 'short', baseUrl: $platform['base_url']);
    }

    public function adaptOptions(string $model, array $options): array
    {
        unset($options['stream_options'], $options['prompt_cache_key']);

        if (!self::isEarlier($model)) {
            unset($options['temperature'], $options['top_p'], $options['top_k']);
        }

        // these models bind their reasoning to the system prompt, the tools and the messages it was
        // produced on, and answer 400 once any of them moved. A turn here does move its tools (a skill
        // read unlocks some, the last round takes them all away): the reasoning that no longer matches
        // is dropped by the provider instead, the turn goes on with what it thought since.
        $thinking = $options['thinking'] ?? (1 === preg_match(self::THINKING_MODELS, $model) ? ['type' => 'adaptive'] : null);
        $adaptive = \is_array($thinking) && 'adaptive' === ($thinking['type'] ?? null);
        if ($adaptive) {
            $thinking['block_binding']['prefix_mismatch_behavior'] ??= 'drop_block';
            $options['thinking'] = $thinking;
            $options['beta_features'] = array_values(array_unique([...(array) ($options['beta_features'] ?? []), self::BINDING_CONTROLS]));
        }

        if (Round::NO_TOOL_CALL === ($options['tool_choice'] ?? null)) {
            $options['tool_choice'] = ['type' => 'none'];
        }

        $cap = $options['max_tokens'] ?? $options[PlatformOptions::MAX_OUTPUT_TOKENS] ?? self::DEFAULT_OUTPUT;
        unset($options[PlatformOptions::MAX_OUTPUT_TOKENS]);
        $options['max_tokens'] = $adaptive && \is_int($cap) ? max($cap, self::THINKING_ROOM) : $cap;

        return $options;
    }

    public function modelsRequest(string $baseUrl, #[\SensitiveParameter] string $apiKey): array
    {
        return ['url' => rtrim($baseUrl, '/').'/v1/models?limit=1000', 'headers' => ['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'], 'list' => 'data'];
    }

    public function catalog(): ModelCatalogInterface
    {
        return new ModelCatalog();
    }

    // Anthropic caches "tools, system, messages" in that order and binds a reasoning to all three: tools
    // that grow as skills are read would empty the cache and outdate the reasoning on every unlock
    public function toolDisclosure(): string
    {
        return 'static';
    }

    public function reasoningPresets(string $model): array
    {
        // an earlier model needs a budget fitted to the output cap: left to the administrator
        if (self::isEarlier($model)) {
            return [];
        }

        // "summarized": the default returns empty thinking, and the chat would show no sign of it
        $mode = static fn (string $label, string $effort, array $cap = []): array => ['label' => $label, 'options' => ['thinking' => ['type' => 'adaptive', 'display' => 'summarized'], 'output_config' => ['effort' => $effort]] + $cap];

        // the thinking is billed inside the output cap: the more of it is asked for, the more room it gets
        return [
            'light' => $mode('Light', 'low') + ['internal' => true],
            'balanced' => $mode('Balanced', 'medium', ['max_tokens' => 16000]) + ['default' => true],
            'deep' => $mode('Deep', 'high', ['max_tokens' => 32000]),
        ];
    }

    private static function isEarlier(string $model): bool
    {
        return 1 === preg_match(self::EARLIER_MODELS, $model);
    }
}
