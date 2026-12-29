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

use App\Ai\Http\DelegationAwareHttpClient;
use App\Ai\Platform\Dialect\Dialects;
use App\Ai\Subagent\DelegationSlot;
use App\Config\InstanceConfigStore;
use App\Enum\ProviderType;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The providers of the configuration ("platforms"), each built on first use by the bridge of its type
 * (the generic OpenAI-compatible one unless it names another): a key never reaches the compiled
 * container. Forgotten between two worker messages, like the configuration they are read from.
 */
class ConfiguredPlatforms implements ResetInterface
{
    /** @var array<string, PlatformInterface> */
    private array $platforms = [];

    public function __construct(
        private readonly InstanceConfigStore $config,
        #[Autowire(service: 'app.ai.http_client')]
        private readonly HttpClientInterface $httpClient,
        // without the rewriting of typed content parts, which a native bridge reads by itself
        #[Autowire(service: 'app.ai.http_client.configured')]
        private readonly HttpClientInterface $nativeHttpClient,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?DelegationSlot $delegationSlot = null,
        #[Autowire('%env(float:ada:ADA_HTTP_TIMEOUT)%')]
        private readonly float $httpTimeout = 120.0,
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

        $dialect = Dialects::of($platform['type']);
        $httpClient = ProviderType::GENERIC === $platform['type'] ? $this->httpClient : $this->nativeHttpClient;
        if (null !== $this->delegationSlot) {
            // sub-tasks of one round wait for their completions together
            $httpClient = new DelegationAwareHttpClient($httpClient, $this->delegationSlot, $this->httpTimeout);
        }

        return $this->platforms[$name] = new DialectPlatform($dialect->platform($platform, $httpClient, $this->eventDispatcher), $dialect);
    }

    public function reset(): void
    {
        $this->platforms = [];
    }
}
