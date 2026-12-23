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

namespace App\EventListener;

use App\Ai\Subagent\SubagentScope;
use App\Ai\Subagent\SubagentUsageCollector;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Meters a delegated sub-task per completion instead of per turn.
 *
 * ResultConvertedEvent is the one hook that fires once per platform invocation *after*
 * DeferredResult::getResult() has put token_usage in the metadata (Provider::invoke registers it
 * as an onConvert callback), so it sees the intermediate completions of a tool loop that the
 * final result no longer carries.
 *
 * Scoped to an active delegation on purpose: it must not touch the parent turn (whose usage
 * ConversationRunner records from the stream) nor OneShotLlm. Non-streaming only, which is
 * exactly the sub-agent — a streamed result reports its usage through TokenUsageStreamListener
 * while the stream is consumed, i.e. after this event has already fired.
 */
#[AsEventListener]
final readonly class SubagentUsageListener
{
    public function __construct(
        private SubagentScope $scope,
        private SubagentUsageCollector $collector,
    ) {
    }

    public function __invoke(ResultConvertedEvent $event): void
    {
        if (!$this->scope->isActive()) {
            return;
        }

        $usage = $event->getResult()->getMetadata()->get('token_usage');

        if ($usage instanceof TokenUsageInterface) {
            $this->collector->add($usage->getPromptTokens() ?? 0, $usage->getCompletionTokens() ?? 0, $usage->getCachedTokens() ?? 0);
        }
    }
}
