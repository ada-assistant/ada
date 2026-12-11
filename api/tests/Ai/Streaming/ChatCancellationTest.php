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

namespace App\Tests\Ai\Streaming;

use App\Ai\Streaming\ChatCancellation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ChatCancellationTest extends TestCase
{
    private function cancellation(): ChatCancellation
    {
        return new ChatCancellation(new ArrayAdapter());
    }

    public function testIsRequestedIsFalseByDefault(): void
    {
        self::assertFalse($this->cancellation()->isRequested(42));
    }

    public function testRequestMarksTheFlag(): void
    {
        $cancellation = $this->cancellation();
        $cancellation->request(42);

        self::assertTrue($cancellation->isRequested(42));
    }

    public function testRequestIsScopedToItsConversation(): void
    {
        $cancellation = $this->cancellation();
        $cancellation->request(42);

        self::assertFalse($cancellation->isRequested(43));
    }

    public function testClearRemovesTheFlag(): void
    {
        $cancellation = $this->cancellation();
        $cancellation->request(42);
        $cancellation->clear(42);

        self::assertFalse($cancellation->isRequested(42));
    }
}
