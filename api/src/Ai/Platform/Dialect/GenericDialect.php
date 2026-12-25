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

use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Any OpenAI-compatible server: the language the application speaks, so nothing is translated, and a
 * model name is taken as it is written.
 */
final class GenericDialect implements ProviderDialect
{
    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface
    {
        return Factory::createPlatform($platform['base_url'], $platform['api_key'], $httpClient, eventDispatcher: $eventDispatcher);
    }

    public function adaptOptions(string $model, array $options): array
    {
        return $options;
    }

    public function modelsRequest(string $baseUrl, #[\SensitiveParameter] string $apiKey): array
    {
        return [
            'url' => rtrim($baseUrl, '/').'/v1/models',
            'headers' => '' !== $apiKey ? ['Authorization' => 'Bearer '.$apiKey] : [],
            'list' => 'data',
        ];
    }

    public function catalog(): ?ModelCatalogInterface
    {
        return null;
    }

    public function toolDisclosure(): ?string
    {
        return null;
    }

    public function reasoningPresets(string $model): array
    {
        return [];
    }
}
