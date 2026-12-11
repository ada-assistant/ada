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

namespace App\Tests\Ai\Round;

use App\Ai\Round\RoundProcessorInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * src/Ai/Round/ is excluded from the App\ resource, so a processor exists only if services.yaml
 * declares it. One that was never declared (SurfaceToolRoundProcessor, for a while) compiles, passes
 * its own unit test, and silently never runs.
 */
final class RoundProcessorsRegisteredTest extends KernelTestCase
{
    public function testEveryRoundProcessorIsARegisteredService(): void
    {
        $container = self::getContainer();
        $found = 0;

        foreach (glob(\dirname(__DIR__, 3).'/src/Ai/Round/*.php') ?: [] as $file) {
            $class = 'App\\Ai\\Round\\'.basename($file, '.php');
            if (!is_subclass_of($class, RoundProcessorInterface::class)) {
                continue;
            }

            ++$found;
            self::assertTrue($container->has($class), \sprintf('%s implements RoundProcessorInterface but is not declared in config/services.yaml, so it never runs.', $class));
        }

        self::assertGreaterThanOrEqual(6, $found);
    }
}
