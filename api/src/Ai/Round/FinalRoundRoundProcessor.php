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
use App\Ai\History\ToolRounds;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Subagent\SubagentScope;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Once the turn has spent advanced.max_tool_calls rounds, it is asked for its answer from what it
 * has gathered: the tools stay in the request, which is what keeps the provider's cache of
 * everything read so far, and calling one is forbidden (Round::forbidToolCalls()). A server that
 * ignores that gets one more round, the spare one the Runner is built with
 * (App\Config\IncrementEnvVarProcessor), where the tools are really gone; without it the Runner
 * would throw MaxIterationsExceededException and the turn would end as an error with nothing
 * delivered. A sub-task has its own budget.
 *
 * Priority -66: after every other tool filter, so it always has the last word; before the context
 * budget (-70) counts the request.
 */
#[AsRoundProcessor(priority: -66)]
final readonly class FinalRoundRoundProcessor implements RoundProcessorInterface
{
    public const string FINAL_ANSWER_REQUEST = 'You have used all the tool calls this turn allows. Do not call any more tools: write the final answer now from what you have gathered. Say what is done, where you stopped and what is left, so the user can ask you to continue.';

    public function __construct(
        private SubagentScope $scope,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_MAX_TOOL_CALLS)%')]
        private int $maxToolCalls,
        // a terminal turn has its own, larger budget (advanced.device.max_tool_calls)
        #[Autowire('%env(int:ada:ADA_DEVICE_MAX_TOOL_CALLS)%')]
        private ?int $deviceMaxToolCalls = null,
        private ?ConversationContext $conversationContext = null,
    ) {
    }

    public function process(Round $round): void
    {
        if ($this->scope->isActive()) {
            return;
        }

        $bag = $round->getMessageBag();
        $rounds = 0;
        foreach ($bag->getMessages() as $message) {
            // the rounds of this turn: an earlier turn's, replayed with its answer, spent its own budget
            if ($message instanceof AssistantMessage && $message->hasToolCalls() && !ToolRounds::isReplayed($message)) {
                ++$rounds;
            }
        }

        $max = true === $this->conversationContext?->get()?->isCli() ? $this->deviceMaxToolCalls ?? $this->maxToolCalls : $this->maxToolCalls;
        if ($rounds < $max) {
            return;
        }

        $this->logger->warning('Tool-call budget spent; asking for the final answer without tools.', [
            'rounds' => $rounds,
            'max_tool_calls' => $max,
        ]);

        self::askForFinalAnswer($round, withdraw: $rounds > $max);
    }

    /**
     * Shared with every guard that leaves the model nothing to call; the request is not repeated
     * when the previous guard already made it on this round.
     */
    public static function askForFinalAnswer(Round $round, bool $withdraw = false): void
    {
        $withdraw ? $round->withoutTools() : $round->forbidToolCalls();

        $bag = $round->getMessageBag();
        $messages = $bag->getMessages();
        $last = end($messages);
        if ($last instanceof UserMessage && self::FINAL_ANSWER_REQUEST === $last->asText()) {
            return;
        }

        $bag->add(Message::ofUser(self::FINAL_ANSWER_REQUEST));
    }
}
