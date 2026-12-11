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

namespace App\Tool\Policy;

use App\Enum\PolicyDecision;
use App\Tool\Support\ToolMetadata;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Resolves — rather than defines — whether a tool call needs the user. The policy itself is
 * declared by each tool, in the ToolMetadata its #[AsTool] carries. What is left here is the one
 * decision metadata cannot express, because it depends on the call's arguments and not on the tool.
 *
 * It used to be three lists: the tools needing approval, the ones whose approval sticks, and a set
 * of "mutating" verbs matched against tool names. The last was a guess that missed every side effect whose name carries no verb (memory_save,
 * notify_user), which is why the sub-agent filter had to keep a fourth list of its own.
 */
final class ToolPolicy
{
    /**
     * $definition is required, not nullable: passing null would quietly reach ToolMetadata's
     * closed fallback with nothing to say so. Every caller has one — the vendor tool-call events
     * expose it as getDefinition().
     */
    public function decide(ToolCall $toolCall, Tool $definition): PolicyDecision
    {
        $decision = ToolMetadata::fromTool($definition)->approval;

        // web_fetch is read-only as a GET and a side effect as anything else, which no per-tool
        // field can say. Escalation only: a tool declaring ASK_USER is never downgraded here.
        if (PolicyDecision::ALLOW === $decision && 'web_fetch' === $toolCall->getName()) {
            $method = strtoupper((string) ($toolCall->getArguments()['method'] ?? 'GET'));

            return 'GET' === $method ? PolicyDecision::ALLOW : PolicyDecision::ASK_USER;
        }

        return $decision;
    }
}
