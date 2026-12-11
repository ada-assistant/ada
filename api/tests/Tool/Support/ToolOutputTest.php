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

use App\Tool\Support\ToolOutput;
use PHPUnit\Framework\TestCase;

final class ToolOutputTest extends TestCase
{
    public function testEncodeReturnsValidJson(): void
    {
        $result = ToolOutput::encode(['key' => 'value', 'count' => 3]);

        self::assertSame('{"key":"value","count":3}', $result);
    }

    public function testEncodePreservesUnicodeWithoutEscaping(): void
    {
        $result = ToolOutput::encode(['text' => 'café résumé']);

        self::assertStringContainsString('café résumé', $result);
    }

    public function testEncodeThrowsOnUnencodableValue(): void
    {
        $this->expectException(\JsonException::class);

        ToolOutput::encode(fopen('php://memory', 'r'));
    }
}
