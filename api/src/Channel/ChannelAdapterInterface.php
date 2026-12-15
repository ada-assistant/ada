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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What Ada says in a messaging app, in that app's own words: the one thing every platform brings.
 * Implementations never decide anything about a conversation; they post, edit and read.
 *
 * Every call may throw ChannelRateLimited: the caller puts the delivery back in the queue.
 */
#[AutoconfigureTag('app.channel_adapter')]
interface ChannelAdapterInterface
{
    // the key of the platform in the "channels" section of config.json
    public function name(): string;

    public function capabilities(): ChannelCapabilities;

    /**
     * Shows that an answer is coming and returns an opaque handle to it (a post to edit, a draft id),
     * or null when the platform has nothing to show before the answer itself.
     */
    public function startReply(ThreadRef $thread): ?string;

    public function updateReply(ThreadRef $thread, string $handle, string $text): void;

    // replaces what the handle points at with the first chunk, and posts the others after it
    public function finishReply(ThreadRef $thread, ?string $handle, RenderedReply $reply): void;

    public function indicateWorking(ThreadRef $thread): void;

    // always in private: the link carries a secret nobody else may read
    public function sendLinkPrompt(ExternalUser $user, string $url, string $text): void;

    // a line without any secret, where the person wrote from, when that place is not private
    public function sendLinkNotice(ThreadRef $thread, string $text): void;

    /**
     * @return string|null the platform's reference to the question, to withdraw its buttons later
     */
    public function askApproval(ThreadRef $thread, ApprovalView $approval): ?string;

    public function resolveApproval(ThreadRef $thread, string $messageRef, ApprovalView $approval): void;

    /**
     * What was written in the thread after $sinceRef (the whole thread when null); only called
     * when capabilities()->canFetchHistory.
     *
     * @return list<ExternalPost>
     */
    public function fetchContext(ThreadRef $thread, ?string $sinceRef): array;
}
