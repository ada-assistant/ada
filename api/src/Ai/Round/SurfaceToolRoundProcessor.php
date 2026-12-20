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

use App\Ai\ConversationContext;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Enum\ConversationSurface;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Platform\Tool\Tool;

// priority -61: after the setup gating (-60), before the skill disclosure (-62), which then only
// orders what this surface may see, and what the owner has not switched off
#[AsRoundProcessor(priority: -61)]
final readonly class SurfaceToolRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private ConversationContext $conversationContext,
    ) {
    }

    public function process(Round $round): void
    {
        $options = $round->getOptions();

        if (!isset($options['tools']) || [] === $options['tools']) {
            return;
        }

        $conversation = $this->conversationContext->get();
        $surface = $conversation?->getSurface() ?? ConversationSurface::WEB;
        // fixed at creation like the surface, so the block never moves within a conversation
        $temporary = $conversation?->isTemporary() ?? false;
        $owner = $conversation?->getOwner();

        $options['tools'] = array_values(array_filter(
            $options['tools'],
            static function (Tool $tool) use ($surface, $temporary, $owner): bool {
                $metadata = ToolMetadata::fromTool($tool);

                // the owner's own switch (profile → Assistant): it applies at once, one prefix change when flipped mid-conversation
                return $metadata->isOn($surface)
                    && (!$temporary || $metadata->allowsTemporary())
                    && (null === $metadata->capability || null === $owner || $metadata->capability->isEnabledFor($owner));
            },
        ));

        $round->setOptions($options);
    }
}
