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

use App\Enum\AttachmentKind;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * An upload that passed every check, ready to be stored.
 */
final readonly class PreparedAttachment
{
    public function __construct(
        public UploadedFile $file,
        public string $filename,
        public string $mime,
        public AttachmentKind $kind,
        public int $size,
        public ?string $text,
        public bool $truncated,
    ) {
    }
}
