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

namespace App\Tests\Ai;

use App\Ai\PromptCacheKey;
use PHPUnit\Framework\TestCase;

final class PromptCacheKeyTest extends TestCase
{
    public function testTheKeyIsStableAndHidesTheConversationId(): void
    {
        $key = PromptCacheKey::for('secret', 42);

        self::assertSame($key, PromptCacheKey::for('secret', 42));
        self::assertMatchesRegularExpression('/^ada-[A-Za-z0-9_-]{32}$/', $key);
        self::assertStringNotContainsString('42', $key);
    }

    public function testTheKeyDependsOnTheConversationTheScopeAndTheSecret(): void
    {
        $keys = [
            PromptCacheKey::for('secret', 1),
            PromptCacheKey::for('secret', 2),
            PromptCacheKey::for('secret', 1, 'subtask'),
            PromptCacheKey::for('other', 1),
        ];

        self::assertCount(4, array_unique($keys));
    }
}
