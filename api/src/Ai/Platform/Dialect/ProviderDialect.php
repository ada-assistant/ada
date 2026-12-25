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

use App\Enum\ProviderType;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What one type of provider needs said its own way. The rest of the application speaks one language
 * ("max_tokens", "prompt_cache_key", "stream_options"), and a native API refuses a field it does not know.
 */
interface ProviderDialect
{
    // a cap is written for the answer, and these providers bill the thinking inside it: a short internal
    // task on a model that thinks would otherwise spend its whole cap before writing a word
    public const int THINKING_ROOM = 2048;

    /**
     * @param array{type: ProviderType, base_url: string, api_key: string, region: string|null, cache_retention: string|null} $platform an entry of AdaConfig::platforms()
     */
    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface;

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function adaptOptions(string $model, array $options): array;

    /**
     * The request that lists the provider's models, and the key of the answer that holds them.
     *
     * @return array{url: string, headers: array<string, string>, list: string}
     */
    public function modelsRequest(string $baseUrl, #[\SensitiveParameter] string $apiKey): array;

    // null for a provider nothing is known of in advance
    public function catalog(): ?ModelCatalogInterface;

    /**
     * How a model of this provider is best shown its tools ("tool_disclosure"), null for the application's
     * own default.
     */
    public function toolDisclosure(): ?string;

    /**
     * The reasoning modes proposed for a model that thinks, as the "reasoning" key of a "models" entry.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reasoningPresets(string $model): array;
}
