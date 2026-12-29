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

use App\Ai\Round\ModelToolFilterRoundProcessor;
use App\Ai\Round\SurfaceToolRoundProcessor;
use App\Ai\Round\ToolGatingRoundProcessor;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The round processors only decide which tools a request offers: the toolbox would still run any
 * registered tool a model names. A backend that reads tool calls out of the text lets whoever
 * writes in the conversation name one, so what the surface, a temporary conversation, the owner's
 * switches, a missing setup or the model's own exclusions withhold is refused here as well.
 *
 * Before the approval listener: nobody is asked to approve a tool the conversation does not have.
 */
#[AsEventListener(priority: 100)]
final readonly class WithheldToolListener
{
    public function __construct(
        private SurfaceToolRoundProcessor $surface,
        private ToolGatingRoundProcessor $setup,
        private ModelToolFilterRoundProcessor $model,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ToolCallRequested $event): void
    {
        $tool = $event->getDefinition();
        if ($this->surface->keeps($tool) && $this->setup->keeps($tool) && $this->model->keeps($tool)) {
            return;
        }

        $this->logger->warning('A tool withheld from this conversation was called by name.', ['tool' => $tool->getName()]);
        $event->deny('This tool is not available in this conversation.');
    }
}
