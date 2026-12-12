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

use App\Ai\Tier\UtilityLlm;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires UtilityLlm's platform + model from the ada.utility_model param, and the memory pipeline's
 * own copy (app.memory_llm) from ada.memory_model; an unconfigured model throws at runtime rather
 * than failing the build.
 *
 * Must run at TYPE_BEFORE_OPTIMIZATION with named args: a Reference to ai.platform.*
 * created later is missed by ResolveReferencesToAliasesPass and left dangling once the
 * debug decorator's private alias is removed (compile fails, debug only).
 */
final class AdaUtilityModelPass implements CompilerPassInterface
{
    /** the services that run on a configured model, and the parameter naming it */
    private const array USERS = [
        UtilityLlm::class => 'ada.utility_model',
        'app.memory_llm' => 'ada.memory_model',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::USERS as $service => $parameter) {
            if (!$container->hasDefinition($service)) {
                continue;
            }

            // not an array: nothing configured, or a stale parameter — the service throws at runtime
            $model = $container->hasParameter($parameter) ? $container->getParameter($parameter) : null;
            if (!\is_array($model)) {
                continue;
            }

            $options = array_merge($model['options'], self::internalReasoningOptions($model['reasoning'] ?? null));

            // the generic platform is a named collection: the bundle registers it as
            // ai.platform.generic.<name>, not ai.platform.<name>
            $container->getDefinition($service)
                ->setArgument('$platform', new Reference('ai.platform.generic.'.$model['platform']))
                ->setArgument('$model', $model['model'])
                ->setArgument('$options', $options);
        }
    }

    /**
     * The payload of the mode marked "internal": true, or of the default (first declared) one.
     * Titles and memory folds run on a token budget a thinking trace would swallow whole, so the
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
