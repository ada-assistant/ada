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

use App\Config\InstanceConfigEnvVarProcessor;
use App\Config\InstanceConfigStore;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;

final class InstanceConfigEnvVarProcessorTest extends TestCase
{
    public function testASettingComesFromTheConfigurationWithItsDefault(): void
    {
        $processor = new InstanceConfigEnvVarProcessor(new StaticConfigStore(['advanced' => ['max_tool_calls' => 25]]));

        self::assertSame('25', $processor->getEnv('ada', 'ADA_MAX_TOOL_CALLS', $this->absent()));
        self::assertSame('90', $processor->getEnv('ada', 'ADA_HTTP_TIMEOUT', $this->absent()));
    }

    public function testTheRealEnvironmentWins(): void
    {
        $processor = new InstanceConfigEnvVarProcessor(new StaticConfigStore(['advanced' => ['max_tool_calls' => 25]]));

        self::assertSame('3', $processor->getEnv('ada', 'ADA_MAX_TOOL_CALLS', static fn (): string => '3'));
    }

    public function testAnUnknownSettingIsNotFound(): void
    {
        $this->expectException(EnvNotFoundException::class);

        (new InstanceConfigEnvVarProcessor(new StaticConfigStore()))->getEnv('ada', 'ADA_NOPE', $this->absent());
    }

    public function testAStoreThatCannotBeReadFallsBackToTheDefaults(): void
    {
        $store = $this->createStub(InstanceConfigStore::class);
        $store->method('current')->willThrowException(new \RuntimeException('no database'));

        self::assertSame('10', (new InstanceConfigEnvVarProcessor($store))->getEnv('ada', 'ADA_MAX_TOOL_CALLS', $this->absent()));
    }

    private function absent(): \Closure
    {
        return static fn (string $name): never => throw new EnvNotFoundException($name);
    }
}
