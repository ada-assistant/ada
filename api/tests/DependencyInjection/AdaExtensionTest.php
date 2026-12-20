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

namespace App\Tests\DependencyInjection;

use App\DependencyInjection\AdaExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Unit tests for AdaExtension's compile-time translation of config.json agent tiers into
 * ai-bundle configuration: which named generic platforms/agents to declare.
 *
 * These exercise the private platformConfig()/agentConfig() helpers directly via reflection —
 * no container boot needed, no network calls made.
 */
final class AdaExtensionTest extends TestCase
{
    /**
     * @param list<string> $platforms
     *
     * @return array<string, mixed>
     */
    private function callPlatformConfig(array $platforms): array
    {
        $extension = new AdaExtension();
        $method = new \ReflectionMethod($extension, 'platformConfig');

        return $method->invoke($extension, $platforms);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: array<string, array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool}
     */
    private function tierRow(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'mistral',
            'model' => 'mistral-small-latest',
            'options' => [],
            'reasoning' => null,
            'label' => 'Fast',
            'description' => '',
            'quota_multiplier' => 1.0,
            'is_default' => false,
        ], $overrides);
    }

    /**
     * @param array<string, array<string, mixed>> $chatTiers
     *
     * @return array<string, mixed>
     */
    private function callAgentConfig(array $chatTiers, int $maxToolCalls = 10): array
    {
        $extension = new AdaExtension();
        $method = new \ReflectionMethod($extension, 'agentConfig');

        return $method->invoke($extension, $chatTiers, $maxToolCalls);
    }

    // ──────────────────────────────────────────────────────────────
    //  platformConfig
    // ──────────────────────────────────────────────────────────────

    public function testPlatformConfigDeclaresReferencedProvidersAsNamedGenericInstances(): void
    {
        $config = $this->callPlatformConfig(['scaleway']);

        $this->assertSame([
            'base_url' => '%env(ADA_PLATFORM_SCALEWAY_BASE_URL)%',
            'api_key' => '%env(ADA_PLATFORM_SCALEWAY_API_KEY)%',
            'http_client' => 'app.ai.http_client',
        ], $config['generic']['scaleway']);
    }

    public function testPlatformConfigNormalizesHyphenatedProviderNamesForTheEnvVar(): void
    {
        $config = $this->callPlatformConfig(['my-endpoint']);

        $this->assertSame([
            'base_url' => '%env(ADA_PLATFORM_MY_ENDPOINT_BASE_URL)%',
            'api_key' => '%env(ADA_PLATFORM_MY_ENDPOINT_API_KEY)%',
            'http_client' => 'app.ai.http_client',
        ], $config['generic']['my-endpoint']);
    }

    public function testPlatformConfigOnlyIncludesReferencedPlatforms(): void
    {
        $config = $this->callPlatformConfig(['scaleway']);

        $this->assertArrayNotHasKey('mistral', $config['generic']);
        $this->assertCount(1, $config['generic']);
    }

    public function testPlatformConfigIsEmptyWhenNoPlatformReferenced(): void
    {
        $this->assertSame([], $this->callPlatformConfig([]));
    }

    // ──────────────────────────────────────────────────────────────
    //  agentConfig
    // ──────────────────────────────────────────────────────────────

    public function testAgentConfigDeclaresOneAgentPerChatTier(): void
    {
        // non-canonical names on purpose: agentConfig() must not assume fast/medium/expert
        $config = $this->callAgentConfig([
            'rapide' => $this->tierRow(['platform' => 'mistral', 'model' => 'mistral-small-latest']),
            'raisonnement' => $this->tierRow(['platform' => 'scaleway', 'model' => 'qwen3.6-35b-a3b', 'options' => ['temperature' => 0.3]]),
        ]);

        $this->assertSame('ai.platform.generic.mistral', $config['rapide']['platform']);
        $this->assertSame('mistral-small-latest', $config['rapide']['model']);
        $this->assertSame('ai.platform.generic.scaleway', $config['raisonnement']['platform']);
        // model stays a plain string: options are applied at call time, not through the
        // bundle's native model?query=string channel (see AssistantStreamer::callOptions())
        $this->assertSame('qwen3.6-35b-a3b', $config['raisonnement']['model']);

        foreach (['rapide', 'raisonnement'] as $tier) {
            // no 'memory' key: registering the vendor MemoryInputProcessor would prefix the
            // system message, which UserMemoryInputProcessor exists to avoid
            $this->assertArrayNotHasKey('memory', $config[$tier]);
            $this->assertTrue($config[$tier]['include_sources']);
            $this->assertFalse($config[$tier]['prompt']['include_tools']);
            $this->assertTrue($config[$tier]['tools']);
            $this->assertSame(10, $config[$tier]['max_tool_calls']);
        }
    }

    public function testATierAsksForTheCompactPromptOnlyWhenItsModelDoes(): void
    {
        $config = $this->callAgentConfig([
            'plain' => $this->tierRow(['platform' => 'mistral', 'model' => 'a']),
            'slow' => $this->tierRow(['platform' => 'home', 'model' => 'b', 'compact_prompt' => true]),
        ]);

        $this->assertStringEndsWith('/resources/prompt/assistant.md', $config['plain']['prompt']['file']);
        $this->assertStringEndsWith('/resources/prompt/assistant.compact.md', $config['slow']['prompt']['file']);
    }

    public function testAgentConfigIsEmptyWhenNoChatTierConfigured(): void
    {
        $this->assertSame([], $this->callAgentConfig([]));
    }

    // ──────────────────────────────────────────────────────────────
    //  prepend / load — arbitrary tier names, default/internal wiring
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{0: ContainerBuilder, 1: string} the built+compiled container and the temp dir to clean up
     */
    private function buildContainer(string $configJson): array
    {
        $dir = sys_get_temp_dir().'/ada_prepend_'.uniqid();
        mkdir($dir, 0o777, true);
        file_put_contents($dir.'/config.test.json', $configJson);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $dir.'/api');
        $container->setParameter('ada.root_dir', $dir);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.cache_dir', $dir.'/cache');
        $container->setParameter('kernel.build_dir', $dir.'/cache');

        $extension = new AdaExtension();
        $extension->prepend($container);
        $extension->load([], $container);

        return [$container, $dir];
    }

    public function testSharedPathsResolveOnTheRepositoryRoot(): void
    {
        [$container, $dir] = $this->buildContainer('{}');

        self::assertSame($dir.'/config.test.json', $container->getParameter('ada.config_file'));
    }

    public function testPrependThrowsOnTheLegacyStringAgentFormat(): void
    {
        $dir = sys_get_temp_dir().'/ada_prepend_'.uniqid();
        mkdir($dir, 0o777, true);
        file_put_contents($dir.'/config.test.json', '{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"large": {"platform": "mistral", "model": "mistral-large-latest"}}, "agents": {"fast": "large"}}');

        $container = new ContainerBuilder();
        $container->setParameter('ada.root_dir', $dir);
        $container->setParameter('kernel.environment', 'test');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('shorthand is gone');

        try {
            (new AdaExtension())->prepend($container);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    // an unconfigured/missing config.json must not fail compilation (composer install runs before it exists)
    public function testPrependDoesNotThrowWhenNoTiersAreConfiguredAtAll(): void
    {
        $dir = sys_get_temp_dir().'/ada_prepend_'.uniqid();
        mkdir($dir, 0o777, true);

        $container = new ContainerBuilder();
        $container->setParameter('ada.root_dir', $dir);
        $container->setParameter('kernel.environment', 'test');

        try {
            (new AdaExtension())->prepend($container);
            $this->addToAssertionCount(1);
        } finally {
            @rmdir($dir);
        }
    }

    public function testPrependDeclaresAnAgentPerConfiguredTierWhateverItsName(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"large": {"platform": "mistral", "model": "mistral-large-latest"}}, "agents": {"raisonnement": {"model": "large"}}}');

        try {
            $aiConfig = $container->getExtensionConfig('ai');
            $agentKeys = [];
            foreach ($aiConfig as $chunk) {
                if (isset($chunk['agent'])) {
                    $agentKeys = array_merge($agentKeys, array_keys($chunk['agent']));
                }
            }

            self::assertContains('raisonnement', $agentKeys);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadSetsTheMemoryModelParameterFromTheMemoryModel(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"a": {"platform": "mistral", "model": "a-model"}, "b": {"platform": "mistral", "model": "b-model", "privacy": "private"}}, "advanced": {"memory": {"model": "b"}}, "agents": {"rapide": {"model": "a", "default": true}}}');

        try {
            /** @var array{model: string}|null $memory */
            $memory = $container->getParameter('ada.memory_model');
            self::assertNotNull($memory);
            self::assertSame('b-model', $memory['model']);
            self::assertSame('private', $container->getParameter('ada.memory_model_privacy'));
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadFallsBackToTheDefaultTiersModelForTheMemory(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"a": {"platform": "mistral", "model": "a-model"}}, "agents": {"rapide": {"model": "a"}}}');

        try {
            /** @var array{model: string}|null $memory */
            $memory = $container->getParameter('ada.memory_model');
            self::assertNotNull($memory);
            self::assertSame('a-model', $memory['model']);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadSetsTheMemoryModelParameterToNullWhenNothingIsConfigured(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}}');

        try {
            self::assertNull($container->getParameter('ada.memory_model'));
            self::assertSame('public', $container->getParameter('ada.memory_model_privacy'));
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    /**
     * The regression this whole feature hinges on: AdaMemoryModelPass references
     * ai.platform.generic.<memory platform>, so prepend() must declare it even though no tier
     * points at it — the very shape of a second, small inference server.
     */
    public function testPrependDeclaresThePlatformOfAMemoryModelNoTierReferences(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}, "tiny": {"base_url": "http://127.0.0.1:9"}}, "models": {"a": {"platform": "mistral", "model": "a-model"}, "mem": {"platform": "tiny", "model": "qwen3-4b"}}, "advanced": {"memory": {"model": "mem"}}, "agents": {"rapide": {"model": "a"}}}');

        try {
            $platformKeys = [];
            $agentKeys = [];
            foreach ($container->getExtensionConfig('ai') as $chunk) {
                if (isset($chunk['platform']['generic'])) {
                    $platformKeys = array_merge($platformKeys, array_keys($chunk['platform']['generic']));
                }
                if (isset($chunk['agent'])) {
                    $agentKeys = array_merge($agentKeys, array_keys($chunk['agent']));
                }
            }

            self::assertContains('tiny', $platformKeys);
            self::assertContains('mistral', $platformKeys);
            // a model is not a tier: no agent is declared for it
            self::assertSame(['rapide'], $agentKeys);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadCarriesTheModelsReasoningModesIntoTheTierRows(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"a": {"platform": "mistral", "model": "a-model", "reasoning": {"off": {"label": "Off", "options": {"reasoning_effort": "none"}}, "deep": {"label": "Deep", "options": {"reasoning_effort": "high"}}}}}, "agents": {"expert": {"model": "a"}}}');

        try {
            /** @var array<string, array{reasoning: array<string, array{label: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null}> $tiers */
            $tiers = $container->getParameter('ada.chat_tiers');

            self::assertSame(['off', 'deep'], array_keys($tiers['expert']['reasoning'] ?? []));
            self::assertSame(['reasoning_effort' => 'high'], $tiers['expert']['reasoning']['deep']['options']);
            self::assertTrue($tiers['expert']['reasoning']['off']['is_internal']);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadLeavesTheTierReasoningNullWhenTheModelDeclaresNone(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"a": {"platform": "mistral", "model": "a-model"}}, "agents": {"rapide": {"model": "a"}}}');

        try {
            /** @var array<string, array{reasoning: array<string, mixed>|null}> $tiers */
            $tiers = $container->getParameter('ada.chat_tiers');

            self::assertNull($tiers['rapide']['reasoning']);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }

    public function testLoadEscapesPercentSignsInTierLabels(): void
    {
        [$container, $dir] = $this->buildContainer('{"platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1"}}, "models": {"a": {"platform": "mistral", "model": "a-model"}}, "agents": {"rapide": {"model": "a", "label": "100%-200%"}}}');

        try {
            // a lone "%" would otherwise be read as a %parameter% placeholder and throw here
            $container->compile();

            /** @var array<string, array{label: string}> $tiers */
            $tiers = $container->getParameter('ada.chat_tiers');
            self::assertSame('100%-200%', $tiers['rapide']['label']);
        } finally {
            @unlink($dir.'/config.test.json');
            @rmdir($dir);
        }
    }
}
