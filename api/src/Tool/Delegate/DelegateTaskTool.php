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

namespace App\Tool\Delegate;

use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentCancelledException;
use App\Ai\Subagent\SubagentRunner;
use App\Ai\Subagent\SubagentScope;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

#[AsTool('delegate_task', description: 'Delegate a read-only research sub-task (e.g. exploring a codebase) to a sub-agent; returns one report.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.delegate_task', 'lucide:workflow', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::UNSHARED, subagent: false)])]
final readonly class DelegateTaskTool
{
    use ToolArgumentGuards;

    private const int MAX_REASON_LENGTH = 300;

    public function __construct(
        private SubagentRunner $runner,
        private SubagentScope $scope,
        private DelegationPolicy $policy,
        private LoggerInterface $logger,
        // each delegation blocks the turn: this and the scope's deadline bound it against the chat transport's redelivery timeout
        #[Autowire('%env(int:ada:ADA_SUBAGENT_MAX_DELEGATIONS)%')]
        private int $maxDelegations = 3,
    ) {
    }

    /**
     * @param string $task a self-contained brief with every fact and the report shape wanted: the sub-task sees none of this conversation, has read-only tools, and runs in parallel with other delegations of the same response. Ask for a report with file paths and line numbers rather than file contents
     */
    public function __invoke(string $task): string
    {
        $this->requireString($task, 'task');

        // belt and braces: SubagentToolFilterRoundProcessor already removes this tool from a
        // sub-agent's toolset, so reaching here means the filter was bypassed somehow
        if ($this->scope->isActive()) {
            return ToolOutput::encode([
                'status' => 'refused',
                'reason' => 'A delegated sub-task cannot delegate further. Do the work with your own read-only tools, or report back what is missing.',
            ]);
        }

        if ($this->scope->delegationsThisTurn() >= $this->maxDelegations) {
            return ToolOutput::encode([
                'status' => 'refused',
                'reason' => \sprintf('Delegation limit reached for this turn (%d). Answer with what you already have and say what you could not cover.', $this->maxDelegations),
            ]);
        }

        // the count is not the binding constraint, the clock is: what has to fit inside the
        // messenger transport's redelivery timeout is the whole turn, however few delegations it took
        if ($this->scope->isTimeExhausted()) {
            return ToolOutput::encode([
                'status' => 'refused',
                'reason' => \sprintf('This turn has already spent %ds on delegated sub-tasks. Answer with what you already have and say what you could not cover.', (int) round($this->scope->elapsedSeconds())),
            ]);
        }

        [$resolved, $note] = $this->policy->subtaskTier();
        $this->scope->registerDelegation();

        try {
            $result = $this->runner->run($task, $resolved);
        } catch (SubagentCancelledException) {
            return ToolOutput::encode([
                'status' => 'cancelled',
                'reason' => 'The user stopped this turn while the sub-task was running. Stop here — do not retry and do not produce further output.',
                'tier' => $resolved->name,
            ]);
        } catch (TransportExceptionInterface $e) {
            // a slow or unreachable model server (idle timeout on a non-streamed completion) is an
            // operating condition, not a fault of ours: no Sentry event
            $this->logger->warning('Delegated sub-task could not reach its model.', [
                'model_tier' => $resolved->name,
                'error_class' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return ToolOutput::encode([
                'status' => 'error',
                'reason' => 'The sub-task timed out or lost its connection to the model. Do not re-delegate the same task as-is: narrow it to fewer sources, or answer with what you already have and tell the user this step failed.',
                'tier' => $resolved->name,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Delegated sub-task failed.', [
                'model_tier' => $resolved->name,
                'error_class' => $e::class,
                'error' => $e->getMessage(),
            ]);

            // caught here rather than left to ExplainingToolbox: the useful instruction is not
            // "fix the arguments" but "stop delegating and answer with what you have"
            return ToolOutput::encode([
                'status' => 'error',
                'reason' => \sprintf('The sub-task failed (%s: %s). Do not re-delegate the same task: answer with what you already have and tell the user this step failed.', $e::class, $this->shorten($e->getMessage())),
                'tier' => $resolved->name,
            ]);
        }

        if ('' === $result->report) {
            $canRetry = $this->scope->delegationsThisTurn() < $this->maxDelegations;

            return ToolOutput::encode([
                'status' => 'empty',
                'reason' => 'The sub-task produced no report (it likely spent its whole output budget). '.($canRetry
                    ? 'Do not re-delegate it as-is: narrow it to fewer sources, or answer with what you already have.'
                    : 'Answer with what you already have and say what you could not cover.'),
                'tier' => $resolved->name,
            ]);
        }

        $this->scope->recordReport($result->report);

        $payload = [
            'status' => 'ok',
            'tier' => $resolved->name,
            'report' => $result->report,
        ];

        if (null !== $note) {
            $payload['note'] = $note;
        }

        return ToolOutput::encode($payload);
    }

    private function shorten(string $message): string
    {
        $message = trim($message);

        return mb_strlen($message) > self::MAX_REASON_LENGTH
            ? mb_substr($message, 0, self::MAX_REASON_LENGTH).'…'
            : $message;
    }
}
