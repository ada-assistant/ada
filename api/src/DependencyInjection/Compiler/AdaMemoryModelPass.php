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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires the memory pipeline's LLM (app.memory_llm) from the ada.memory_model param; an unconfigured
 * model throws at runtime rather than failing the build.
 *
 * Must run at TYPE_BEFORE_OPTIMIZATION with named args: a Reference to ai.platform.*
 * created later is missed by ResolveReferencesToAliasesPass and left dangling once the
 * debug decorator's private alias is removed (compile fails, debug only).
 */
final class AdaMemoryModelPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('app.memory_llm')) {
            return;
        }

        // not an array: nothing configured, or a stale parameter — the service throws at runtime
        $model = $container->hasParameter('ada.memory_model') ? $container->getParameter('ada.memory_model') : null;
        if (!\is_array($model)) {
            return;
        }

        $options = array_merge($model['options'], self::internalReasoningOptions($model['reasoning'] ?? null));

        // the generic platform is a named collection: the bundle registers it as
        // ai.platform.generic.<name>, not ai.platform.<name>
        $container->getDefinition('app.memory_llm')
            ->setArgument('$platform', new Reference('ai.platform.generic.'.$model['platform']))
            ->setArgument('$model', $model['model'])
            ->setArgument('$options', $options);
    }

    /**
     * The payload of the mode marked "internal": true, or of the default (first declared) one.
     * Memory calls run on a token budget a thinking trace would swallow whole, so the
     * user's own pick never reaches them.
     *
     * @return array<string, mixed>
     */
    private static function internalReasoningOptions(mixed $reasoning): array
    {
        if (!\is_array($reasoning)) {
            return [];
        }

        $default = $first = null;

        foreach ($reasoning as $mode) {
            if (!\is_array($mode) || !\is_array($options = $mode['options'] ?? null)) {
                continue;
            }

            if (true === ($mode['is_internal'] ?? false)) {
                return $options;
            }

            if (true === ($mode['is_default'] ?? false)) {
                $default = $options;
            }

            // no flagged default: the first declared mode stands in
            $first ??= $options;
        }

        return $default ?? $first ?? [];
    }
}
