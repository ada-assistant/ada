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

namespace App\Ai\Round;

use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Tier\ActiveTierResolver;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Drops the tools a model's `exclude_tools` names, so a small model is not sent schemas it will never
 * use (image or video generation on a text-only deployment).
 *
 * The tier is the active one, a delegated sub-task's own while it runs. What is excluded is fixed by
 * the configuration, so the block stays byte-identical from one turn to the next.
 *
 * Priority -59: first of the chain, so the later processors never see an excluded tool. It only
 * filters what is announced, like the other gates: the toolbox itself holds no allow-list.
 */
#[AsRoundProcessor(priority: -59)]
final readonly class ModelToolFilterRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private ActiveTierResolver $activeTier,
    ) {
    }

    public function process(Round $round): void
    {
        $excluded = $this->activeTier->resolve()->excludedTools ?? [];
        $options = $round->getOptions();

        if ([] === $excluded || !isset($options['tools']) || !\is_array($options['tools'])) {
            return;
        }

        $excluded = array_flip($excluded);
        $options['tools'] = array_values(array_filter(
            $options['tools'],
            static fn (Tool $tool): bool => !isset($excluded[$tool->getName()]),
        ));

        $round->setOptions($options);
    }
}
