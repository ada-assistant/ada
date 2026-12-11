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
use App\Tool\Support\SetupAwareToolRegistry;
use Symfony\AI\Platform\Tool\Tool;

// priority -60: RoundAwarePlatform only calls this chain once $options['tools'] already holds
// resolved Tool instances (see its docblock) — no "wait for the toolbox to resolve" concern here
#[AsRoundProcessor(priority: -60)]
final readonly class ToolGatingRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private SetupAwareToolRegistry $registry,
    ) {
    }

    public function process(Round $round): void
    {
        $options = $round->getOptions();

        if (!isset($options['tools']) || [] === $options['tools']) {
            return;
        }

        $options['tools'] = array_values(array_filter(
            $options['tools'],
            fn (Tool $tool) => $this->registry->isClassAllowed($tool->getReference()->getClass()),
        ));

        $round->setOptions($options);
    }
}
