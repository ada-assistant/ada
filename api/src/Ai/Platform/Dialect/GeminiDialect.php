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
use Symfony\AI\Platform\Bridge\Gemini\Factory;
use Symfony\AI\Platform\Bridge\Gemini\Gemini;
use Symfony\AI\Platform\Bridge\Gemini\ModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gemini's own API: every option lands in its "generationConfig", which refuses a field it does not know.
 */
final class GeminiDialect implements ProviderDialect
{
    // the generations that do not think; every later one does, inside its output cap
    private const string PLAIN_MODELS = '/^(gemini-(1\.|2\.0)|gemma)/';

    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface
    {
        return Factory::createPlatform($platform['api_key'], $httpClient, new PermissiveModelCatalog($this->catalog(), Gemini::class), eventDispatcher: $eventDispatcher, baseUrl: $platform['base_url']);
    }

    public function adaptOptions(string $model, array $options): array
    {
        if (isset($options['max_tokens'])) {
            $thinks = 1 !== preg_match(self::PLAIN_MODELS, $model);
            $options[PlatformOptions::MAX_OUTPUT_TOKENS] ??= $thinks && \is_int($options['max_tokens']) ? max($options['max_tokens'], self::THINKING_ROOM) : $options['max_tokens'];
        }
        // not a field of "generationConfig": the bridge sends "tool_config" beside it
        if (Round::NO_TOOL_CALL === ($options['tool_choice'] ?? null)) {
            $options['tool_config'] = ['function_calling_config' => ['mode' => 'NONE']];
        }
        unset($options['max_tokens'], $options['stream_options'], $options['prompt_cache_key'], $options['tool_choice']);

        return $options;
    }

    public function modelsRequest(string $baseUrl, #[\SensitiveParameter] string $apiKey): array
    {
        return ['url' => rtrim($baseUrl, '/').'/v1beta/models?pageSize=1000', 'headers' => ['x-goog-api-key' => $apiKey], 'list' => 'models'];
    }

    public function catalog(): ModelCatalogInterface
    {
        return new ModelCatalog();
    }

    public function toolDisclosure(): ?string
    {
        return null;
    }

    public function reasoningPresets(string $model): array
    {
        // the 2.5 series counts its thinking in tokens, the later ones take a level
        if (str_starts_with($model, 'gemini-2.5')) {
            return [
                'light' => ['label' => 'Light', 'options' => ['thinkingConfig' => ['thinkingBudget' => 1024, 'includeThoughts' => true]], 'internal' => true],
                'dynamic' => ['label' => 'Dynamic', 'options' => ['thinkingConfig' => ['thinkingBudget' => -1, 'includeThoughts' => true], 'max_tokens' => 16000], 'default' => true],
            ];
        }

        $mode = static fn (string $label, string $level, array $cap = []): array => ['label' => $label, 'options' => ['thinkingConfig' => ['thinkingLevel' => $level, 'includeThoughts' => true]] + $cap];

        return [
            'light' => $mode('Light', 'low') + ['internal' => true],
            'balanced' => $mode('Balanced', 'medium', ['max_tokens' => 16000]) + ['default' => true],
            'deep' => $mode('Deep', 'high', ['max_tokens' => 32000]),
        ];
    }
}
