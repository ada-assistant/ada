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

use App\Config\AdaConfig;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Wires the app.media_endpoint.<output> services from the ada.media_models param. The base URL and
 * the key stay %env()% placeholders, resolved at runtime, so the secret never lands in var/cache;
 * an output with no model leaves its endpoint inert (isConfigured() is false).
 */
final class AdaMediaModelPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $models = $container->getParameter('ada.media_models');
        if (!\is_array($models)) {
            return;
        }

        foreach ($models as $output => $model) {
            $id = 'app.media_endpoint.'.$output;
            if (!\is_array($model) || !$container->hasDefinition($id)) {
                continue;
            }

            $container->getDefinition($id)
                ->setArgument('$baseUrl', \sprintf('%%env(%s)%%', AdaConfig::platformBaseUrlEnvVar($model['platform'])))
                ->setArgument('$apiKey', \sprintf('%%env(%s)%%', AdaConfig::platformApiKeyEnvVar($model['platform'])))
                ->setArgument('$model', $model['model'])
                ->setArgument('$options', $model['options'])
                ->setArgument('$path', $model['path'])
                ->setArgument('$quotaCost', $model['quota_cost'])
                ->setArgument('$quotaMultiplier', $model['quota_multiplier']);
        }
    }
}
