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

namespace App\Schedule;

use App\Ai\Tier\ConfiguredTiers;
use App\Entity\ScheduledTask;
use App\Enum\PrivacyLevel;
use App\Enum\TaskTrigger;
use App\Enum\TierSurface;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\Trigger\TriggerPromptComposer;

/**
 * The user message of a scheduled run: the task's prompt, then what it remembers, then what set it off.
 * Everything that varies between two runs is here, never in the system prompt, so the prefix of the
 * task's channel stays the same; the system section declares each block as data.
 */
final readonly class TaskPromptComposer
{
    public const int MAX_PREVIOUS_CHARS = 6000;

    public function __construct(
        private ScheduledTaskRunRepository $runs,
        private ConfiguredTiers $tiers,
    ) {
    }

    public function compose(ScheduledTask $task, ?TaskTrigger $trigger, ?string $payload): string
    {
        $prompt = $task->getPrompt() ?? '';

        if ($task->isRemember()) {
            $level = $this->tiers->resolve($task->getModel(), TierSurface::WEB)->privacy;
            $prompt .= $this->previousResult($task, $level).$this->note($task, $level);
        }

        return TriggerPromptComposer::compose($prompt, $trigger, $payload);
    }

    private function previousResult(ScheduledTask $task, PrivacyLevel $level): string
    {
        $previous = $this->runs->findLastSuccessful($task);
        $output = $previous?->getOutput();
        if (null === $previous || null === $output || '' === trim($output)) {
            return '';
        }

        // a result written under a more private model is not handed to a less private one
        if (!$level->canRead($previous->getPrivacy() ?? PrivacyLevel::PRIVATE)) {
            return '';
        }

        return \sprintf("\n\n<previous_result date=\"%s\">\n%s\n</previous_result>", $previous->getStartedAt()->format(\DATE_ATOM), self::block($output, 'previous_result', self::MAX_PREVIOUS_CHARS));
    }

    private function note(ScheduledTask $task, PrivacyLevel $level): string
    {
        $note = $task->getNote();
        if (null === $note || '' === trim($note)) {
            return '';
        }

        // the notebook may hold what only a private model was allowed to read: it goes, it is not passed on
        if (!$level->canRead($task->getNotePrivacy() ?? PrivacyLevel::PRIVATE)) {
            $task->clearNote();

            return '';
        }

        return \sprintf("\n\n<task_note updated=\"%s\">\n%s\n</task_note>", $task->getNoteUpdatedAt()?->format(\DATE_ATOM) ?? '', self::block($note, 'task_note', ScheduledRunScope::MAX_NOTE));
    }

    // the content cannot close the block it sits in, nor open another of the same name
    private static function block(string $text, string $tag, int $max): string
    {
        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max)."\n[truncated]";
        }

        return preg_replace('#<(\s*/?\s*)'.preg_quote($tag, '#').'#i', '<$1'.str_replace('_', '-', $tag), $text) ?? '';
    }
}
