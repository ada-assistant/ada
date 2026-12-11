<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\ConversationHandle;
use PHPUnit\Framework\TestCase;

final class ConversationHandleTest extends TestCase
{
    public function testRequireReturnsWhatWasSet(): void
    {
        $handle = new ConversationHandle();
        $handle->set('conv-1');

        self::assertSame('conv-1', $handle->require());
    }

    public function testRequireThrowsBeforeAConversationIsOpen(): void
    {
        $this->expectException(\LogicException::class);

        (new ConversationHandle())->require();
    }

    public function testIsPublicDefaultsToFalse(): void
    {
        $handle = new ConversationHandle();
        $handle->set('conv-1');

        self::assertFalse($handle->isPublic());
    }

    public function testIsPublicReflectsWhatWasSet(): void
    {
        $handle = new ConversationHandle();
        $handle->set('conv-1', isPublic: true);

        self::assertTrue($handle->isPublic());
    }
}
