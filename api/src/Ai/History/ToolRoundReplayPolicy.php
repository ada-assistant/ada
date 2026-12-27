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

namespace App\Ai\History;

use App\Ai\Tier\ConfiguredTiers;
use App\Config\InstanceConfigStore;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Enum\PrivacyLevel;
use App\Enum\ProviderType;
use App\Privacy\PrivacyPolicy;

/**
 * Whether the tool calls of an earlier turn go back to the model with its answer. When they do
 * not, the turn is replayed as its text alone, which is always safe.
 */
readonly class ToolRoundReplayPolicy
{
    public function __construct(
        private ConfiguredTiers $tiers,
        private InstanceConfigStore $config,
        private PrivacyPolicy $privacy,
    ) {
    }

    public function allows(ChatMessage $row, Conversation $conversation): bool
    {
        // every run of a scheduled channel stands alone, and the channel lives for months
        if ($conversation->isScheduled()) {
            return false;
        }

        $asked = null === $row->getModel() ? null : $this->tiers->get($row->getModel());
        $current = $this->tiers->resolveFor($conversation);

        // call ids, signatures and reasoning bindings belong to the provider that issued them
        if (null === $asked || $asked->platform !== $current->platform) {
            return false;
        }

        // the Responses API ties a function call to the reasoning item it came with, which is not kept
        if (ProviderType::OPENAI === ($this->config->current()->platforms()[$current->platform]['type'] ?? null)) {
            return false;
        }

        // what a private model read (a device's files, private facts) never reaches a public one
        return PrivacyLevel::PRIVATE === $this->privacy->effectiveLevel() || PrivacyLevel::PUBLIC === $asked->privacy;
    }
}
