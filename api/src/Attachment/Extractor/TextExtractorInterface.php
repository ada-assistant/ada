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

namespace App\Attachment\Extractor;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Turns an uploaded document into plain text, once, at upload time. Auto-tagged: a new format (docx,
 * xlsx…) is one class implementing this, no wiring.
 */
#[AutoconfigureTag('app.attachment_text_extractor')]
interface TextExtractorInterface
{
    public function supports(string $mime): bool;

    /**
     * @return array{0: string, 1: bool} the text and whether it was cut at $maxChars
     */
    public function extract(string $path, int $maxChars): array;
}
