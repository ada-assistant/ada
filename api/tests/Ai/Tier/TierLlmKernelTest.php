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

namespace App\Tests\Ai\Tier;

use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\TierLlm;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TierLlm gets its platforms from a locator AdaTierPlatformPass fills in at compile time: a tier whose
 * platform is not in it would fail only when a private conversation is first drafted into a task.
 */
final class TierLlmKernelTest extends KernelTestCase
{
    public function testEveryConfiguredTiersPlatformIsReachable(): void
    {
        $container = self::getContainer();
        $tiers = $container->get(ConfiguredTiers::class)->all();
        self::assertNotEmpty($tiers);

        $locator = (new \ReflectionProperty(TierLlm::class, 'platforms'))->getValue($container->get(TierLlm::class));
        foreach ($tiers as $tier) {
            self::assertTrue($locator->has($tier->platform), \sprintf('The platform "%s" of the tier "%s" is not in the locator.', $tier->platform, $tier->name));
        }
    }
}
