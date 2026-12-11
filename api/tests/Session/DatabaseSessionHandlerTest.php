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

namespace App\Tests\Session;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The suite's requests run on a mock session storage: this is what proves the handler production
 * uses is wired to the database and that its table is part of the schema.
 */
#[ResetDatabase]
final class DatabaseSessionHandlerTest extends KernelTestCase
{
    public function testASessionIsWrittenToTheDatabaseAndReadBack(): void
    {
        $handler = self::getContainer()->get(PdoSessionHandler::class);
        $id = bin2hex(random_bytes(16));

        $handler->open('', 'PHPSESSID');
        $handler->read($id);
        $handler->write($id, 'payload');
        $handler->close();

        $handler->open('', 'PHPSESSID');
        self::assertSame('payload', $handler->read($id));
        $handler->destroy($id);
        $handler->close();

        $handler->open('', 'PHPSESSID');
        self::assertSame('', $handler->read($id));
        $handler->close();
    }
}
