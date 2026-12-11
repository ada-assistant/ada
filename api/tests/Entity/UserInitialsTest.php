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

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserInitialsTest extends TestCase
{
    /** @return list<array{0: string|null, 1: string|null, 2: string|null, 3: string}> */
    public static function initialsProvider(): array
    {
        return [
            // firstName, lastName, email, expected
            ['John', 'Doe', null, 'JD'],
            ['Alice', null, null, 'A'],
            [null, 'Smith', null, 'S'],
            [null, null, 'hello@example.com', 'H'],
            ['', '', 'fallback@example.com', 'F'],
            ['Élodie', 'Ñoño', null, 'ÉÑ'],
            ['Jean', 'Baptiste Dupont', null, 'JB'],
        ];
    }

    #[DataProvider('initialsProvider')]
    public function testGetInitials(?string $firstName, ?string $lastName, ?string $email, string $expected): void
    {
        $user = new User();
        $user->setFirstName($firstName);
        $user->setLastName($lastName);
        if (null !== $email) {
            $user->setEmail($email);
        }

        self::assertSame($expected, $user->getInitials());
    }
}
