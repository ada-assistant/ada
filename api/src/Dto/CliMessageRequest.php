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

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/cli/conversations/{uuid}/messages`.
 */
final readonly class CliMessageRequest
{
    // no cap exists on the web chat composer either — this bounds worst case (a leaked device
    // token driving unbounded LLM spend and DB writes) without constraining an ordinary message,
    // which this generously exceeds by orders of magnitude
    public const int MAX_MESSAGE_LENGTH = 100_000;

    public function __construct(
        // may be empty when files are attached: AttachmentRequestHandler::content() enforces "text or a file"
        #[Assert\Length(max: self::MAX_MESSAGE_LENGTH)]
        public string $message = '',
        public ?string $tier = null,
        // matches App\Entity\Conversation::$reasoning's own column width (an implicit VARCHAR(255)
        // string column) — an unrecognised mode name within that length is already tolerated and
        // clamped by App\Ai\Tier\ReasoningModes::resolve() at read time; this only guards against
        // a value the column itself cannot store, which would otherwise surface as a 500.
        #[Assert\Length(max: 255)]
        public ?string $reasoning = null,
    ) {
    }
}
