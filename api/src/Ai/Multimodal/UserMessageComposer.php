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

namespace App\Ai\Multimodal;

use App\Attachment\AttachmentStorage;
use App\Entity\ChatMessage;
use App\Entity\MessageAttachment;
use App\Enum\AttachmentKind;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage as AiUserMessage;

/**
 * What the model reads of a user message and its files. A document always travels as text (extracted once
 * at upload), in the message itself, so it is replayed identically with the history and the prompt prefix
 * stays stable. An image is a content part of the current turn only, and only for a model that can see it:
 * the generic OpenAI-compatible platform has no normalizer for a PDF or any other file part.
 */
final readonly class UserMessageComposer
{
    public function __construct(
        private AttachmentStorage $storage,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param iterable<MessageAttachment> $attachments
     */
    public static function textWithDocuments(string $text, iterable $attachments): string
    {
        $parts = '' === $text ? [] : [$text];
        foreach ($attachments as $attachment) {
            if (AttachmentKind::Document === $attachment->getKind()) {
                $parts[] = self::documentBlock($attachment);
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param iterable<MessageAttachment> $attachments
     */
    public function compose(ChatMessage $message, iterable $attachments, bool $vision): AiUserMessage
    {
        $parts = [self::textWithDocuments($message->getAttributedContent(), $attachments)];

        foreach ($attachments as $attachment) {
            if (AttachmentKind::Image !== $attachment->getKind()) {
                continue;
            }
            if (!$vision) {
                $parts[0] .= \sprintf("\n\n[Image attached but not shown, this model cannot see images: %s]", $attachment->getFilename());
                continue;
            }

            $path = $this->storage->path($attachment);
            if (!is_readable($path)) {
                $this->logger->warning('An attached image is missing on disk; skipping it.', ['attachment' => $attachment->getId()]);
                continue;
            }
            $parts[] = Image::fromFile($path);
        }

        $parts[0] = trim($parts[0]);
        if ('' === $parts[0]) {
            array_shift($parts);
        }

        return Message::ofUser(...$parts);
    }

    private static function documentBlock(MessageAttachment $attachment): string
    {
        $name = $attachment->getFilename();
        $text = $attachment->getExtractedText();
        if (null === $text) {
            return \sprintf('[Attached file %s: no text could be read from it]', $name);
        }

        $suffix = $attachment->isExtractionTruncated() ? ' (truncated)' : '';

        return \sprintf("--- Attached file: %s%s ---\n%s\n--- End of attached file: %s ---", $name, $suffix, $text, $name);
    }
}
