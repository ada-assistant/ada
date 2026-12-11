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

namespace App\Tests\Tool\Support;

use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\SetupAwareToolRegistry;
use PHPUnit\Framework\TestCase;

final class SetupAwareToolRegistryTest extends TestCase
{
    public function testClassNotManagedIsAlwaysAllowed(): void
    {
        $registry = new SetupAwareToolRegistry([]);

        self::assertTrue($registry->isClassAllowed(\stdClass::class));
    }

    public function testManagedClassNotSetUpIsNotAllowed(): void
    {
        $tool = new FakeSetupAwareTool('news', isSetUp: false);
        $registry = new SetupAwareToolRegistry([$tool]);

        self::assertFalse($registry->isClassAllowed($tool::class));
    }

    public function testManagedClassSetUpIsAllowed(): void
    {
        $tool = new FakeSetupAwareTool('news', isSetUp: true);
        $registry = new SetupAwareToolRegistry([$tool]);

        self::assertTrue($registry->isClassAllowed($tool::class));
    }

    public function testSkillWithNoMatchingToolIsNotSetUp(): void
    {
        $registry = new SetupAwareToolRegistry([]);

        self::assertFalse($registry->isSkillSetUp('github'));
    }

    public function testSkillSetUpMatchesToolBySetupKey(): void
    {
        $notSetUp = new FakeSetupAwareTool('github', isSetUp: false);
        $setUp = new FakeSetupAwareTool('news', isSetUp: true);
        $registry = new SetupAwareToolRegistry([$notSetUp, $setUp]);

        self::assertFalse($registry->isSkillSetUp('github'));
        self::assertTrue($registry->isSkillSetUp('news'));
    }

    public function testIsSetUpIsMemoizedPerInstanceUntilReset(): void
    {
        $tool = new CountingSetupAwareTool('news');
        $registry = new SetupAwareToolRegistry([$tool]);

        $registry->isClassAllowed($tool::class);
        $registry->isSkillSetUp('news');
        self::assertSame(1, $tool->calls);

        $registry->reset();
        $registry->isClassAllowed($tool::class);
        self::assertSame(2, $tool->calls);
    }
}

final class FakeSetupAwareTool implements SetupAwareToolInterface
{
    public function __construct(
        private readonly string $key,
        private readonly bool $isSetUp,
    ) {
    }

    public function setupKey(): string
    {
        return $this->key;
    }

    public function isSetUp(): bool
    {
        return $this->isSetUp;
    }
}

final class CountingSetupAwareTool implements SetupAwareToolInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly string $key,
    ) {
    }

    public function setupKey(): string
    {
        return $this->key;
    }

    public function isSetUp(): bool
    {
        ++$this->calls;

        return true;
    }
}
