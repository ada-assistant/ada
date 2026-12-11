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

namespace App\Attachment;

/**
 * An upload that cannot be accepted: the key is a validators-domain message, the status the HTTP code
 * that fits (413, 415, 422).
 */
final class AttachmentException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(
        public readonly string $messageKey,
        public readonly int $status = 422,
        public readonly array $parameters = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($messageKey, previous: $previous);
    }
}
