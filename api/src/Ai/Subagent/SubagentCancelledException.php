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

namespace App\Ai\Subagent;

/**
 * Thrown out of SubagentToolFilterRoundProcessor when the user hit Stop while a delegated
 * sub-task was running — the parent's own cancellation poll is dead for the whole duration of
 * the blocking tool call, so the sub-agent's iteration boundary is the only checkpoint left.
 */
final class SubagentCancelledException extends \RuntimeException
{
}
