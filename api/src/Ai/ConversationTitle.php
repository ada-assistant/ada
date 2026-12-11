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

namespace App\Ai;

final class ConversationTitle
{
    private const int MAX_LENGTH = 60;

    // below this, backing off to the last space would leave too little of the truncated title
    private const int MIN_BREAK_POSITION = 20;

    private function __construct()
    {
    }

    /**
     * A short, single-line title guess derived from raw user input — used both as the provisional
     * title shown before GenerateConversationTitleHandler runs and as its own fallback when the LLM
     * is unavailable.
     */
    public static function fromMessage(string $content): ?string
    {
        $flattened = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        if ('' === $flattened) {
            return null;
        }

        if (mb_strlen($flattened) <= self::MAX_LENGTH) {
            return $flattened;
        }

        $truncated = mb_substr($flattened, 0, self::MAX_LENGTH);
        $lastSpace = mb_strrpos($truncated, ' ');
        if (false !== $lastSpace && $lastSpace >= self::MIN_BREAK_POSITION) {
            $truncated = mb_substr($truncated, 0, $lastSpace);
        }

        return rtrim($truncated).'…';
    }
}
