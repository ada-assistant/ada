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

namespace App\DependencyInjection\Compiler;

use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Collects the ToolMetadata declared by every registered tool into ToolMetadataRegistry.
 *
 * Reads the #[AsTool] attributes — the same source the vendor ReflectionToolFactory reads, so the
 * two cannot drift — but iterates the ai.tool tags to find the classes, so a tool that never made
 * it into the container is simply absent and falls back at runtime.
 *
 * The container cannot dump an arbitrary object, hence the ToolMetadata::toArray() round-trip;
 * the registry rebuilds through fromArray().
 *
 * Note: metadata reaches Tool only through the attribute. Declaring a toolbox in YAML
 * (ai.agent.<n>.tools.services with name + description) would route it through MemoryToolFactory,
 * which AiBundle calls without metadata — the definition would then win over the attribute and
 * lose it. Ada configures 'tools' => true (AdaExtension::agentConfig()), so that cannot happen.
 */
final class ToolMetadataPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ToolMetadataRegistry::class)) {
            return;
        }

        $metadata = [];

        foreach ($container->findTaggedServiceIds('ai.tool') as $serviceId => $tags) {
            $class = $container->getDefinition($serviceId)->getClass();
            if (null === $class || !class_exists($class)) {
                continue;
            }

            $declared = [];
            foreach ((new \ReflectionClass($class))->getAttributes(AsTool::class) as $attribute) {
                $asTool = $attribute->newInstance();
                $tool = $asTool->metadata[ToolMetadata::KEY] ?? null;
                if ($tool instanceof ToolMetadata) {
                    $declared[$asTool->name] = $tool->toArray();
                }
            }

            foreach ($tags as $tag) {
                $name = $tag['name'] ?? null;
                if (\is_string($name) && isset($declared[$name])) {
                    $metadata[$name] = $declared[$name];
                }
            }
        }

        $container->getDefinition(ToolMetadataRegistry::class)->setArgument('$metadata', $metadata);
    }
}
