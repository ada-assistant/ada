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

namespace App\Tests\Memory;

use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Memory\MemoryPin;
use App\Memory\WithheldPrivateFacts;
use App\Repository\MemoryFactRepository;
use PHPUnit\Framework\TestCase;

final class WithheldPrivateFactsTest extends TestCase
{
    public function testAPrivateTierWithholdsNothingAndRunsNoQuery(): void
    {
        $repository = $this->createMock(MemoryFactRepository::class);
        $repository->expects(self::never())->method('countByOwner');

        $count = (new WithheldPrivateFacts($repository, new MemoryPin()))->count($this->tier(PrivacyLevel::PRIVATE), new User(), null);

        self::assertSame(0, $count);
    }

    public function testNoTierWithholdsNothing(): void
    {
        $repository = $this->createMock(MemoryFactRepository::class);
        $repository->expects(self::never())->method('countByOwner');

        self::assertSame(0, (new WithheldPrivateFacts($repository, new MemoryPin()))->count(null, new User(), null));
    }

    public function testAPublicTierCountsPrivateFactsAtTheConversationFreezeCutoff(): void
    {
        $user = new User();
        $conversation = new Conversation();
        $cutoff = $conversation->getCreatedAt();

        $repository = $this->createMock(MemoryFactRepository::class);
        $repository->expects(self::once())->method('countByOwner')->with($user, [PrivacyLevel::PRIVATE], $cutoff)->willReturn(4);

        self::assertSame(4, (new WithheldPrivateFacts($repository, new MemoryPin()))->count($this->tier(PrivacyLevel::PUBLIC), $user, $conversation));
    }

    private function tier(PrivacyLevel $privacy): Tier
    {
        return new Tier('t', 'T', '', 'p', 'm', [], 1.0, true, null, $privacy);
    }
}
