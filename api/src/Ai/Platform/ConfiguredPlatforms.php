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

namespace App\Ai\Platform;

use App\Config\InstanceConfigStore;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The providers of the configuration ("platforms"), each as a generic OpenAI-compatible platform
 * built on first use: a key never reaches the compiled container. Forgotten between two worker
 * messages, like the configuration they are read from.
 */
class ConfiguredPlatforms implements ResetInterface
{
    /** @var array<string, PlatformInterface> */
    private array $platforms = [];

    public function __construct(
        private readonly InstanceConfigStore $config,
        #[Autowire(service: 'app.ai.http_client')]
        private readonly HttpClientInterface $httpClient,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function has(string $name): bool
    {
        return isset($this->config->current()->platforms()[$name]);
    }

    public function get(string $name): PlatformInterface
    {
        if (isset($this->platforms[$name])) {
            return $this->platforms[$name];
        }

        $platform = $this->config->current()->platforms()[$name]
            ?? throw new \RuntimeException(\sprintf('No provider "%s" is configured. Add it in the administration, under Providers.', $name));

        return $this->platforms[$name] = Factory::createPlatform($platform['base_url'], $platform['api_key'], $this->httpClient, eventDispatcher: $this->eventDispatcher);
    }

    public function reset(): void
    {
        $this->platforms = [];
    }
}
