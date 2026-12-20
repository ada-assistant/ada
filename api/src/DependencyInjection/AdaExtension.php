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

namespace App\DependencyInjection;

use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Config\AdaConfig;
use App\Enum\PrivacyLevel;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

/**
 * Translates config.json agent tiers into ai-bundle config at compile time (a named generic
 * OpenAI-compatible platform per provider, one agent per chat tier). Resolved once at compile
 * time, so reconfiguring config.json requires `bin/console cache:clear`.
 *
 * @phpstan-import-type AgentTier from AdaConfig
 */
final class AdaExtension extends Extension implements PrependExtensionInterface
{
    public function getAlias(): string
    {
        return 'ada';
    }

    public function prepend(ContainerBuilder $container): void
    {
        $config = $this->loadConfig($container);
        // validates the whole "agents" section: an error surfaces here, at cache:clear
        $tiers = $config->agentTiers();
        $utility = $config->utilityModel();
        // validated here too, so a misdeclared image, audio or video model fails at cache:clear
        $config->mediaModel(AdaConfig::OUTPUT_IMAGE);

        // the utility model may sit on a platform no tier references (a second, small inference
        // server), and AdaUtilityModelPass references it — so it must be declared here too
        $referencedPlatforms = array_column($tiers, 'platform');
        if (null !== $utility) {
            $referencedPlatforms[] = $utility['platform'];
        }
        // and so may the memory model, which has a platform of its own when one is configured
        $memory = $config->memoryModel();
        if (null !== $memory) {
            $referencedPlatforms[] = $memory['platform'];
        }

        $container->prependExtensionConfig('ai', [
            'platform' => $this->platformConfig(array_values(array_unique($referencedPlatforms))),
            // no ai.agent.* for the utility model: OneShotLlm invokes the platform directly
            'agent' => $this->agentConfig($tiers, $config->maxToolCalls()),
        ]);
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        // mirrors how ai-bundle registers #[AsInputProcessor] for 'ai.agent.input_processor' —
        // see App\Ai\Round\RoundAwarePlatform for what this tag feeds
        $container->registerAttributeForAutoconfiguration(
            AsRoundProcessor::class,
            static function (ChildDefinition $definition, AsRoundProcessor $attribute): void {
                $definition->addTag('app.ai.round_processor', ['priority' => $attribute->priority]);
            },
        );

        $container->setParameter(
            'ada.bundled_skills_path',
            $container->getParameter('ada.root_dir').'/skills'
        );

        // AdaJsonEnvVarLoader can't resolve this itself: env-var loaders run before most parameters
        $container->setParameter('ada.config_file', $this->resolveConfigPath($container));

        $config = $this->loadConfig($container);

        // read here only to refuse a malformed section at cache:clear; the values stay out of the container
        $config->ssoProviders();
        $config->channels();

        $tiers = $config->agentTiers();

        // labels/descriptions are free text: a lone "%" would otherwise be read as a %parameter% placeholder
        $container->setParameter('ada.chat_tiers', self::escapeParameterValue($tiers));

        // null only when neither an "advanced.utility" model nor any agent tier is configured; OneShotLlm
        // then throws at runtime rather than failing the build
        $utilityModel = $config->utilityModel();
        $container->setParameter('ada.utility_model', self::escapeParameterValue($utilityModel));

        // read directly by App\Privacy\PrivacyPolicy — no utility model configured is the
        // fail-closed default (PUBLIC), same as an absent "privacy" key on a model
        $container->setParameter('ada.utility_model_privacy', $utilityModel['privacy'] ?? PrivacyLevel::PUBLIC->value);

        // the memory pipeline's own model, the utility one unless "advanced.memory.model" names another
        $memoryModel = $config->memoryModel();
        $container->setParameter('ada.memory_model', self::escapeParameterValue($memoryModel));
        $container->setParameter('ada.memory_model_privacy', $memoryModel['privacy'] ?? PrivacyLevel::PUBLIC->value);

        // null runs delegated sub-tasks on the default tier; App\Tool\Delegate\DelegateTaskTool resolves it
        $container->setParameter('ada.subagent_tier', $config->subagentTier() ?? '');

        // an output with no model is null: its tool is then gated out
        $mediaModels = [];
        foreach ([AdaConfig::OUTPUT_IMAGE, AdaConfig::OUTPUT_AUDIO, AdaConfig::OUTPUT_VIDEO] as $output) {
            $mediaModels[$output] = $config->mediaModel($output);
        }
        $container->setParameter('ada.media_models', self::escapeParameterValue($mediaModels));
    }

    /**
     * @param array<string, mixed>|string|int|float|bool|null $value
     *
     * @return array<string, mixed>|string|int|float|bool|null
     */
    private static function escapeParameterValue(array|string|int|float|bool|null $value): array|string|int|float|bool|null
    {
        if (\is_array($value)) {
            return array_map(self::escapeParameterValue(...), $value);
        }

        return \is_string($value) ? str_replace('%', '%%', $value) : $value;
    }

    private function loadConfig(ContainerBuilder $container): AdaConfig
    {
        return AdaConfig::fromFile($this->resolveConfigPath($container));
    }

    private function resolveConfigPath(ContainerBuilder $container): string
    {
        /** @var string $rootDir */
        $rootDir = $container->getParameter('ada.root_dir');
        /** @var string $env */
        $env = $container->getParameter('kernel.environment');

        return AdaConfig::resolvePath($rootDir, $env, AdaConfig::readEnvOverride('ADA_CONFIG_PATH'));
    }

    /**
     * Each referenced provider becomes a named instance of the generic OpenAI-compatible
     * platform (base_url + api_key only — see AdaConfig::platforms()).
     *
     * @param list<string> $platforms
     *
     * @return array<string, mixed>
     */
    private function platformConfig(array $platforms): array
    {
        if ([] === $platforms) {
            return [];
        }

        $generic = [];
        foreach ($platforms as $platform) {
            $generic[$platform] = [
                'base_url' => '%env('.AdaConfig::platformBaseUrlEnvVar($platform).')%',
                'api_key' => '%env('.AdaConfig::platformApiKeyEnvVar($platform).')%',
                'http_client' => 'app.ai.http_client',
            ];
        }

        return ['generic' => $generic];
    }

    /**
     * @param array<string, AgentTier> $chatTiers
     *
     * @return array<string, array<string, mixed>>
     */
    private function agentConfig(array $chatTiers, int $maxToolCalls): array
    {
        $config = [];

        foreach ($chatTiers as $tier => $cfg) {
            $config[$tier] = [
                // the generic platform is a named collection: the bundle registers it as
                // ai.platform.generic.<name>, not ai.platform.<name>
                'platform' => 'ai.platform.generic.'.$cfg['platform'],
                'model' => $cfg['model'],
                'prompt' => [
                    'file' => '%kernel.project_dir%/resources/prompt/'.AdaConfig::promptFile($cfg['compact_prompt'] ?? false),
                    'include_tools' => false,
                ],
                // no 'memory' key on purpose: it would register the vendor MemoryInputProcessor,
                // which prefixes the system message. App\Ai\InputProcessor\UserMemoryInputProcessor
                // appends the same block at the end instead — see its docblock.
                'include_sources' => true,
                // tools are opt-in since ai-bundle 0.10: without this, an agent gets no toolbox at all
                'tools' => true,
                'max_tool_calls' => $maxToolCalls,
                // App\Ai\Toolbox\ExplainingToolbox takes over, reporting the actual failure
                'fault_tolerant_toolbox' => false,
            ];
        }

        return $config;
    }
}
