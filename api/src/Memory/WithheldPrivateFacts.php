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

namespace App\Memory;

use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactRepository;

/**
 * How many private facts a turn's tier cannot read — the honest counterpart to the privacy badge
 * in the tier menu. Zero (and no query at all) unless the tier is PUBLIC: a PRIVATE tier reads
 * everything, so there is nothing to withhold. Filtered by the exact same freeze cutoff (MemoryPin)
 * UserMemoryProvider used to build the turn, or the count would not match what was left out.
 */
final readonly class WithheldPrivateFacts
{
    public function __construct(
        private MemoryFactRepository $memoryFactRepository,
        private MemoryPin $memoryPin,
    ) {
    }

    public function count(?Tier $tier, User $user, ?Conversation $conversation): int
    {
        if (null === $tier || PrivacyLevel::PUBLIC !== $tier->privacy) {
            return 0;
        }

        return $this->memoryFactRepository->countByOwner($user, [PrivacyLevel::PRIVATE], $this->memoryPin->at($conversation));
    }
}
