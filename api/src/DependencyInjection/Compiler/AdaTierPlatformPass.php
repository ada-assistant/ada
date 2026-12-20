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

use App\Ai\Tier\TierLlm;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Hands TierLlm a locator of the generic platforms the tiers run on, by platform name. Like
 * AdaUtilityModelPass it must run before the optimisation passes: the references are to the
 * ai.platform.generic.<name> services the bundle registers.
 */
final class AdaTierPlatformPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TierLlm::class) || !$container->hasParameter('ada.chat_tiers')) {
            return;
        }

        $tiers = $container->getParameter('ada.chat_tiers');
        if (!\is_array($tiers)) {
            return;
        }

        $references = [];
        foreach ($tiers as $tier) {
            if (\is_array($tier) && \is_string($tier['platform'] ?? null)) {
                $references[$tier['platform']] = new Reference('ai.platform.generic.'.$tier['platform']);
            }
        }

        $container->getDefinition(TierLlm::class)->setArgument('$platforms', ServiceLocatorTagPass::register($container, $references));
    }
}
