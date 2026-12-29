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

use App\Ai\AgentFactory;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Toolbox\DelegationInterleavingExecutor;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

/**
 * Declares the one agent of the ai-bundle. Nothing of the instance's configuration is compiled:
 * the agent's platform (RoutingPlatform) picks the provider of the tier at call time, so providers,
 * models and tiers are edited while the instance runs (App\Config\InstanceConfigStore).
 */
final class AdaExtension extends Extension implements PrependExtensionInterface
{
    public function getAlias(): string
    {
        return 'ada';
    }

    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('ai', [
            'agent' => [
                AgentFactory::AGENT => [
                    'platform' => RoutingPlatform::class,
                    // a placeholder: App\Ai\InputProcessor\TierInputProcessor sets the tier's model on every call
                    'model' => 'tier',
                    // no 'prompt' key: App\Ai\InputProcessor\TierSystemPromptInputProcessor writes the tier's own.
                    // no 'memory' key on purpose: it would register the vendor MemoryInputProcessor,
                    // which prefixes the system message. App\Ai\InputProcessor\UserMemoryInputProcessor
                    // appends the same block at the end instead — see its docblock.
                    'include_sources' => true,
                    // tools are opt-in since ai-bundle 0.10: without this, an agent gets no toolbox at all.
                    // Its calls run one after the other, except several delegate_task of one round
                    'tools' => ['enabled' => true, 'execution_strategy' => DelegationInterleavingExecutor::class],
                    // "advanced.max_tool_calls" plus one, read when the agent is built: the spare round is
                    // where App\Ai\Round\FinalRoundRoundProcessor takes the tools from a model that was
                    // asked for its answer and called one anyway
                    'max_tool_calls' => '%env(increment:ada:ADA_RUNNER_MAX_TOOL_CALLS)%',
                    // App\Ai\Toolbox\ExplainingToolbox takes over, reporting the actual failure
                    'fault_tolerant_toolbox' => false,
                ],
            ],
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
    }
}
