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

namespace App\Tests\Mcp;

use App\Entity\UserDevice;
use App\Mcp\McpToolNaming;
use PHPUnit\Framework\TestCase;

final class McpToolNamingTest extends TestCase
{
    private function server(string $slug): UserDevice
    {
        return (new UserDevice())->setName('Device')->setSlug($slug);
    }

    public function testToolNamePrefixesTheSlugAndNormalizesItsHyphens(): void
    {
        self::assertSame('device_dev_digest_search', McpToolNaming::toolName($this->server('dev-digest'), 'search'));
    }

    public function testSkillIdKeepsTheSlugsOwnHyphens(): void
    {
        self::assertSame('device-dev-digest', McpToolNaming::skillId($this->server('dev-digest')));
    }

    public function testIsValidRejectsAnOverlongName(): void
    {
        $tooLong = 'device_'.str_repeat('a', 64);

        self::assertFalse(McpToolNaming::isValid($tooLong));
    }

    public function testIsValidRejectsForbiddenCharacters(): void
    {
        self::assertFalse(McpToolNaming::isValid('device_laptop_search query'));
        self::assertFalse(McpToolNaming::isValid('device_laptop_search.tool'));
    }

    public function testIsValidAcceptsAnOrdinaryName(): void
    {
        self::assertTrue(McpToolNaming::isValid('device_laptop_search'));
    }
}
