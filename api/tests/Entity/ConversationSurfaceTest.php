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
use App\Enum\ConversationSurface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConversationSurfaceTest extends TestCase
{
    #[TestWith([ConversationSurface::WEB, false])]
    #[TestWith([ConversationSurface::CLI, true])]
    #[TestWith([ConversationSurface::DIRECT, true])]
    #[TestWith([ConversationSurface::SHARED, true])]
    public function testTheWebOnlyWritesInItsOwnConversations(ConversationSurface $surface, bool $readOnly): void
    {
        self::assertSame($readOnly, (new Conversation())->setSurface($surface)->isReadOnly());
    }

    public function testOnlyASharedThreadIsShared(): void
    {
        self::assertTrue((new Conversation())->setSurface(ConversationSurface::SHARED)->isShared());
        self::assertFalse((new Conversation())->setSurface(ConversationSurface::DIRECT)->isShared());
        self::assertFalse((new Conversation())->isShared());
    }
}
