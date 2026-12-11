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

namespace App\Tests\Ai;

use App\Ai\AgentFactory;
use App\Ai\Tier\Tier;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\AgentInterface;

final class AgentFactoryTest extends TestCase
{
    private static function tier(string $name): Tier
    {
        return new Tier(
            name: $name,
            label: ucfirst($name),
            description: '',
            platform: 'p',
            model: 'm',
            options: [],
            quotaMultiplier: 1.0,
            isDefault: true,
        );
    }

    public function testAgentForReturnsTheAgentRegisteredUnderTheTierName(): void
    {
        $agent = $this->createStub(AgentInterface::class);

        $locator = $this->createStub(ContainerInterface::class);
        $locator->method('has')->willReturnCallback(static fn (string $id): bool => 'raisonnement' === $id);
        $locator->method('get')->willReturnCallback(static fn (string $id) => 'raisonnement' === $id ? $agent : throw new \LogicException());

        $factory = new AgentFactory($locator);

        self::assertSame($agent, $factory->agentFor(self::tier('raisonnement')));
    }

    public function testAgentForThrowsWhenTheTierIsNotWiredIntoTheContainer(): void
    {
        $locator = $this->createStub(ContainerInterface::class);
        $locator->method('has')->willReturn(false);

        $factory = new AgentFactory($locator);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cache:clear');

        $factory->agentFor(self::tier('gone'));
    }
}
