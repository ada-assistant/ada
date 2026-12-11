<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * The questions the model asked through `ask_user` and the user has not answered yet. They live
 * here, not on the server: the tool returns at once and the answer is the next user message, so a
 * dropped connection loses nothing the CLI cannot re-show. Keyed on the conversation they belong
 * to, since another conversation must never inherit them.
 *
 * `$fresh` is consumed once by the session, which turns it into a `cli.question` event.
 *
 * @phpstan-type Question array{question: string, options: list<string>, allow_other: bool}
 */
final class PendingQuestion
{
    /** @var list<Question>|null */
    private ?array $questions = null;
    private ?string $conversation = null;
    private bool $fresh = false;

    /**
     * @param list<Question> $questions
     */
    public function ask(string $conversation, array $questions): void
    {
        $this->questions = $questions;
        $this->conversation = $conversation;
        $this->fresh = true;
    }

    /**
     * @return list<Question>|null
     */
    public function questions(?string $conversation): ?array
    {
        return null !== $conversation && $conversation === $this->conversation ? $this->questions : null;
    }

    /**
     * @return list<Question>|null the questions asked since the last call, once
     */
    public function takeFresh(): ?array
    {
        if (!$this->fresh) {
            return null;
        }
        $this->fresh = false;

        return $this->questions;
    }

    public function clear(): void
    {
        $this->questions = null;
        $this->conversation = null;
        $this->fresh = false;
    }
}
