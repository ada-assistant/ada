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

use App\Entity\Conversation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversationTitleTest extends TestCase
{
    /** @return list<array{0: string|null, 1: string|null}> */
    public static function titleProvider(): array
    {
        return [
            // input, expected persisted value
            ['Cooking rice', 'Cooking rice'],
            ['  Padded title  ', 'Padded title'],
            ['', null],
            ['   ', null],
            [null, null],
        ];
    }

    #[DataProvider('titleProvider')]
    public function testSetTitleNormalizesBlankToNull(?string $input, ?string $expected): void
    {
        $conversation = new Conversation();
        $conversation->setTitle($input);

        self::assertSame($expected, $conversation->getTitle());
    }
}
