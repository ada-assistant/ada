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

namespace App\Tests\Config;

use App\Config\IncrementEnvVarProcessor;
use PHPUnit\Framework\TestCase;

final class IncrementEnvVarProcessorTest extends TestCase
{
    public function testItAddsOneToWhatTheRestOfTheChainResolved(): void
    {
        self::assertSame(11, (new IncrementEnvVarProcessor())->getEnv('increment', 'ada:ADA_MAX_TOOL_CALLS', static fn (string $name): string => '10'));
    }
}
