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

namespace App\Tests\Ai\Debug;

use App\Ai\Debug\PromptFingerprint;
use App\Ai\Debug\PromptFingerprintStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class PromptFingerprintStoreTest extends TestCase
{
    public function testTheFirstTurnOfAConversationReportsNothing(): void
    {
        $store = new PromptFingerprintStore(new ArrayAdapter());

        self::assertSame([], $store->compareAndRemember(1, self::fingerprint('a')));
    }

    public function testTheNextTurnIsComparedToTheRememberedOne(): void
    {
        $store = new PromptFingerprintStore(new ArrayAdapter());
        $store->compareAndRemember(1, self::fingerprint('a'));

        self::assertSame(['Memory'], $store->compareAndRemember(1, self::fingerprint('b')));
        // and the newest one is what the turn after compares against
        self::assertSame([], $store->compareAndRemember(1, self::fingerprint('b')));
    }

    public function testConversationsDoNotShareAnEntry(): void
    {
        $store = new PromptFingerprintStore(new ArrayAdapter());
        $store->compareAndRemember(1, self::fingerprint('a'));

        self::assertSame([], $store->compareAndRemember(2, self::fingerprint('b')));
    }

    private static function fingerprint(string $memoryHash): PromptFingerprint
    {
        return new PromptFingerprint(['System' => 'x', 'Memory' => $memoryHash], 't', [], 'h');
    }
}
