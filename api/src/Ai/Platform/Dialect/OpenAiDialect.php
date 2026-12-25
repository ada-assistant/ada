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
use Symfony\AI\Platform\Bridge\OpenAi\Factory;
use Symfony\AI\Platform\Bridge\OpenAi\Gpt;
use Symfony\AI\Platform\Bridge\OpenAi\ModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OpenAI through its Responses API: another name for the output cap, usage always reported in the
 * stream, and no sampling knob on a model that reasons. That API keeps every response for thirty days
 * unless told not to: nothing is stored, and a model that reasons hands its reasoning back encrypted,
 * which is what the next round of a turn replays in place of a stored item.
 */
final class OpenAiDialect implements ProviderDialect
{
    // the families that still sample; every other one reasons and refuses "temperature"
    private const string SAMPLING_MODELS = '/^(gpt-3\.5|gpt-4|chatgpt-|gpt-[\d.]+-chat)/';
    private const string ENCRYPTED_REASONING = 'reasoning.encrypted_content';

    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface
    {
        return Factory::createPlatform($platform['api_key'], $httpClient, new PermissiveModelCatalog($this->catalog(), Gpt::class), region: $platform['region'], eventDispatcher: $eventDispatcher);
    }

    public function adaptOptions(string $model, array $options): array
    {
        $reasons = 1 !== preg_match(self::SAMPLING_MODELS, $model);

        if (isset($options['max_tokens'])) {
            $options[PlatformOptions::MAX_OUTPUT_TOKENS] ??= $reasons && \is_int($options['max_tokens']) ? max($options['max_tokens'], self::THINKING_ROOM) : $options['max_tokens'];
        }
        unset($options['max_tokens'], $options['stream_options']);

        $options['store'] ??= false;

        if ($reasons) {
            unset($options['temperature'], $options['top_p']);
            if (false === $options['store']) {
                $options['include'] = array_values(array_unique([...(array) ($options['include'] ?? []), self::ENCRYPTED_REASONING]));
            }
        }

        return $options;
    }

    public function modelsRequest(string $baseUrl, #[\SensitiveParameter] string $apiKey): array
    {
        return ['url' => rtrim($baseUrl, '/').'/v1/models', 'headers' => ['Authorization' => 'Bearer '.$apiKey], 'list' => 'data'];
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
        $mode = static fn (string $label, string $effort, array $cap = []): array => ['label' => $label, 'options' => ['reasoning' => ['effort' => $effort, 'summary' => 'auto']] + $cap];

        // the reasoning is billed inside the output cap: the more of it is asked for, the more room it gets
        return [
            'light' => $mode('Light', 'low') + ['internal' => true],
            'balanced' => $mode('Balanced', 'medium', ['max_tokens' => 16000]) + ['default' => true],
            'deep' => $mode('Deep', 'high', ['max_tokens' => 32000]),
        ];
    }
}
