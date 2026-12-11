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

namespace App\Tests\Command;

use App\Command\GenerateVapidKeysCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class GenerateVapidKeysCommandTest extends TestCase
{
    public function testItPrintsAnUnpaddedBase64UrlKeyPairOfTheRightSize(): void
    {
        $output = new BufferedOutput();

        $exitCode = (new GenerateVapidKeysCommand())(new SymfonyStyle(new ArrayInput([]), $output));
        $text = $output->fetch();

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(1, preg_match('/^VAPID_PUBLIC_KEY=([A-Za-z0-9_-]+)$/m', $text, $public));
        self::assertSame(1, preg_match('/^VAPID_PRIVATE_KEY=([A-Za-z0-9_-]+)$/m', $text, $private));

        // an uncompressed P-256 point (0x04 || x || y) and a 32-byte scalar
        $publicBin = base64_decode(strtr($public[1], '-_', '+/'), true);
        self::assertSame(65, \strlen((string) $publicBin));
        self::assertSame("\x04", $publicBin[0]);
        self::assertSame(32, \strlen((string) base64_decode(strtr($private[1], '-_', '+/'), true)));
    }

    public function testEachRunGeneratesANewPair(): void
    {
        $first = new BufferedOutput();
        $second = new BufferedOutput();

        (new GenerateVapidKeysCommand())(new SymfonyStyle(new ArrayInput([]), $first));
        (new GenerateVapidKeysCommand())(new SymfonyStyle(new ArrayInput([]), $second));

        self::assertNotSame($first->fetch(), $second->fetch());
    }
}
