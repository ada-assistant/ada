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

use App\Ai\AgentFactory;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the call the user just approved, in the turn that goes on from it, and puts its real result
 * where the turn left "waiting for the user". The model used to be told to make the call again,
 * with exactly the same arguments: a small one answered about the waiting instead, or changed an
 * argument and was asked again. It now reads the result and goes on.
 *
 * The call goes through the toolbox like any other: App\EventListener\ToolCallApprovalListener
 * still checks it against the approval (and spends a one-shot one), the steps and the audit see it.
 * What runs is what the approval row holds, which is what the user was shown.
 */
final readonly class ApprovedCallRunner
{
    public function __construct(
        #[Autowire(service: 'ai.toolbox.'.AgentFactory::AGENT)]
        private ToolboxInterface $toolbox,
        private ToolResultConverter $converter = new ToolResultConverter(),
    ) {
    }

    /**
     * @return ?string what the call answered, null when there was none to run
     */
    public function run(ResumedTurn $turn, MessageBag $bag): ?string
    {
        if (null === $turn->approvedCall || null === $turn->waiting) {
            return null;
        }

        $result = $this->converter->convert($this->toolbox->execute($turn->approvedCall)) ?? '';
        $message = Message::ofToolCall($turn->approvedCall, $result);
        ToolRounds::markReplayed($message);
        $bag->replace($turn->waiting->getId(), $message);

        return $result;
    }
}
