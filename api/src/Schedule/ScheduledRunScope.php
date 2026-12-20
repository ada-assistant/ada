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

use App\Entity\ScheduledTask;
use App\Enum\TaskNotifyMode;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the scheduled run in progress is allowed to do and has asked for. The tools of a run write
 * here and the handler decides afterwards, so nothing the model says changes anything by itself.
 *
 * A worker runs one task after another: RunScheduledTaskHandler begins a scope for each, and the
 * services resetter clears it between messages.
 */
final class ScheduledRunScope implements ResetInterface
{
    public const int MAX_REASON = 200;
    public const int MAX_NOTE = 4000;

    private bool $active = false;
    private bool $silenceAllowed = false;
    private bool $rememberAllowed = false;
    private ?string $silentReason = null;
    private ?string $note = null;

    public function begin(ScheduledTask $task): void
    {
        $this->reset();
        $this->active = true;
        $this->silenceAllowed = TaskNotifyMode::WHEN_RELEVANT === $task->getNotifyMode();
        $this->rememberAllowed = $task->isRemember();
    }

    public function reset(): void
    {
        $this->active = false;
        $this->silenceAllowed = false;
        $this->rememberAllowed = false;
        $this->silentReason = null;
        $this->note = null;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function allowsSilence(): bool
    {
        return $this->active && $this->silenceAllowed;
    }

    public function allowsNote(): bool
    {
        return $this->active && $this->rememberAllowed;
    }

    /**
     * One line of plain text: it is what the person reads in the history, so no Markdown and no line break.
     */
    public function staySilent(string $reason): void
    {
        $line = trim(preg_replace('/[\s`*_~>#|\[\]]+/u', ' ', $reason) ?? '');
        $this->silentReason = '' === $line ? '—' : mb_substr($line, 0, self::MAX_REASON);
    }

    public function silentReason(): ?string
    {
        return $this->silentReason;
    }

    public function saveNote(string $note): void
    {
        $this->note = mb_substr(trim($note), 0, self::MAX_NOTE);
    }

    // null: the run did not touch the notebook; '' empties it
    public function note(): ?string
    {
        return $this->note;
    }
}
