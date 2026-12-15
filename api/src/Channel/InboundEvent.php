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

namespace App\Channel;

/**
 * One thing a platform told Ada, in the framework's words. Built by a gateway or a webhook, then
 * carried through the queue: scalars and value objects only.
 */
final readonly class InboundEvent
{
    // start another conversation where a private chat is one endless thread
    public const string COMMAND_NEW = 'new';
    // the first word a platform makes people say to a bot: a greeting, never a question to answer
    public const string COMMAND_START = 'start';
    // give up the answer being written
    public const string COMMAND_STOP = 'stop';

    /**
     * @param string                  $dedupeKey   the platform's own id of the event: a re-delivery carries the same
     * @param string                  $threadKey   see ThreadRef::$key
     * @param string|null             $messageRef  the platform's id of the message written or clicked
     * @param string|null             $command     a normalized intent the platform spells its own way (COMMAND_*)
     * @param string|null             $actionData  what the clicked button carried
     * @param list<InboundAttachment> $attachments
     */
    private function __construct(
        public string $channel,
        public string $dedupeKey,
        public InboundKind $kind,
        public ExternalUser $user,
        public string $threadKey,
        public bool $direct,
        public string $text = '',
        public ?string $messageRef = null,
        public ?string $command = null,
        public ?string $actionData = null,
        public array $attachments = [],
    ) {
    }

    /**
     * @param list<InboundAttachment> $attachments
     */
    public static function message(string $channel, string $dedupeKey, ExternalUser $user, string $threadKey, bool $direct, string $text, ?string $messageRef = null, ?string $command = null, array $attachments = []): self
    {
        return new self($channel, $dedupeKey, InboundKind::MESSAGE, $user, $threadKey, $direct, $text, $messageRef, $command, attachments: $attachments);
    }

    public static function action(string $channel, string $dedupeKey, ExternalUser $user, string $threadKey, bool $direct, string $actionData, ?string $messageRef = null): self
    {
        return new self($channel, $dedupeKey, InboundKind::ACTION, $user, $threadKey, $direct, messageRef: $messageRef, actionData: $actionData);
    }

    public static function observed(string $channel, string $dedupeKey, ExternalUser $user, string $threadKey, string $text, ?string $messageRef = null): self
    {
        return new self($channel, $dedupeKey, InboundKind::OBSERVED, $user, $threadKey, false, $text, $messageRef);
    }

    // the same event under a key of its own: what was set aside until its author linked their account is handled once more
    public function replayed(): self
    {
        return new self($this->channel, 'replay|'.$this->dedupeKey, $this->kind, $this->user, $this->threadKey, $this->direct, $this->text, $this->messageRef, $this->command, $this->actionData, $this->attachments);
    }

    public function named(string $displayName): self
    {
        return new self($this->channel, $this->dedupeKey, $this->kind, new ExternalUser($this->user->id, $displayName), $this->threadKey, $this->direct, $this->text, $this->messageRef, $this->command, $this->actionData, $this->attachments);
    }

    public function thread(): ThreadRef
    {
        return new ThreadRef($this->channel, $this->threadKey, $this->direct);
    }
}
