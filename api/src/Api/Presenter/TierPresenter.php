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

namespace App\Api\Presenter;

use App\Ai\Tier\ReasoningMode;
use App\Ai\Tier\Tier;
use App\Api\Resource\ReasoningModeResource;
use App\Api\Resource\TierResource;
use App\Entity\User;
use App\Memory\WithheldPrivateFacts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class TierPresenter
{
    public function __construct(
        private WithheldPrivateFacts $withheldPrivateFacts,
        #[Autowire('%env(int:ada:ADA_CONTEXT_BUDGET_TOKENS)%')]
        private int $contextBudgetTokens = 0,
    ) {
    }

    // $isDefault is the default of the surface the list is for, which the tier alone cannot know
    public function present(Tier $tier, User $viewer, bool $isDefault): TierResource
    {
        // same precedence as ContextBudgetRoundProcessor: the model's own budget, else the installation's
        $contextBudget = $tier->contextBudgetTokens ?? $this->contextBudgetTokens;

        return new TierResource(
            $tier->name,
            $tier->label,
            $tier->description,
            $isDefault,
            $tier->privacy->value,
            $tier->reasoning?->isSelectable() ?? false
                ? array_map(static fn (ReasoningMode $mode): ReasoningModeResource => new ReasoningModeResource($mode->name, $mode->label, $mode->description, $mode->isDefault), $tier->reasoning->all())
                : null,
            $tier->vision,
            $this->withheldPrivateFacts->count($tier, $viewer, null),
            $contextBudget > 0 ? $contextBudget : null,
        );
    }
}
