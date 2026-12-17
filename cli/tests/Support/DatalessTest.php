<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\Dataless;
use PHPUnit\Framework\TestCase;

final class DatalessTest extends TestCase
{
    public function testAFileWithASizeButNoBlockIsNotMaterialized(): void
    {
        self::assertTrue(Dataless::hasNoLocalContent(92_882, 0));
    }

    public function testAnEmptyFileHasNothingToDownload(): void
    {
        self::assertFalse(Dataless::hasNoLocalContent(0, 0));
    }

    public function testAFileWithBlocksIsLocal(): void
    {
        self::assertFalse(Dataless::hasNoLocalContent(92_882, 184));
    }

    public function testARegularFileOnDiskIsNotAPlaceholder(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ada-dataless-');
        file_put_contents($file, str_repeat('x', 8192));

        try {
            self::assertFalse(Dataless::isPlaceholder($file));
            self::assertFalse(Dataless::isPlaceholder($file.'-missing'));
        } finally {
            unlink($file);
        }
    }
}
