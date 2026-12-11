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

namespace App\Tests\Service;

use App\Service\UserCodeGenerator;
use PHPUnit\Framework\TestCase;

final class UserCodeGeneratorTest extends TestCase
{
    public function testGenerateUsesOnlyTheRfc8628Alphabet(): void
    {
        $generator = new UserCodeGenerator();

        for ($i = 0; $i < 50; ++$i) {
            $code = $generator->generate();

            self::assertSame(8, \strlen($code));
            self::assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{8}$/', $code);
        }
    }

    public function testFormatInsertsADashInTheMiddle(): void
    {
        $generator = new UserCodeGenerator();

        self::assertSame('WDJB-MJHT', $generator->format('WDJBMJHT'));
    }

    public function testNormalizeStripsDashesAndUppercases(): void
    {
        $generator = new UserCodeGenerator();

        self::assertSame('WDJBMJHT', $generator->normalize('wdjb-mjht'));
        self::assertSame('WDJBMJHT', $generator->normalize(' WDJB MJHT '));
        self::assertSame('WDJBMJHT', $generator->normalize('WDJB-MJHT'));
    }

    public function testNormalizeStripsOtherPunctuation(): void
    {
        $generator = new UserCodeGenerator();

        self::assertSame('WDJBMJHT', $generator->normalize('WDJB_MJHT!'));
    }
}
