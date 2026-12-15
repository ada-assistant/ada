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
 * An adapter whose platform lets a bot read the files people join to their messages.
 */
interface ChannelAttachmentSourceInterface
{
    /**
     * @return string the path of a temporary file holding the attachment, which the caller removes
     *
     * @throws ChannelRateLimited
     * @throws \RuntimeException  when the file cannot be read or is larger than $maxBytes
     */
    public function downloadAttachment(InboundAttachment $attachment, int $maxBytes): string;
}
