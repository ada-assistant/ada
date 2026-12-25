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
use Symfony\AI\Platform\Bridge\Mistral\Factory;
use Symfony\AI\Platform\Bridge\Mistral\Mistral;
use Symfony\AI\Platform\Bridge\Mistral\ModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Mistral's chat completions take the application's options as they are; its bridge reads the typed
 * content parts (thinking, documents) the generic one has to have flattened.
 */
final class MistralDialect implements ProviderDialect
{
    public function platform(#[\SensitiveParameter] array $platform, HttpClientInterface $httpClient, EventDispatcherInterface $eventDispatcher): PlatformInterface
    {
        return Factory::createPlatform($platform['api_key'], $httpClient, new PermissiveModelCatalog($this->catalog(), Mistral::class), eventDispatcher: $eventDispatcher, baseUrl: $platform['base_url']);
    }

    public function adaptOptions(string $model, array $options): array
    {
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
        return [
            'off' => ['label' => 'Off', 'options' => ['reasoning_effort' => 'none'], 'default' => true, 'internal' => true],
            'deep' => ['label' => 'Deep', 'options' => ['reasoning_effort' => 'high']],
        ];
    }
}
