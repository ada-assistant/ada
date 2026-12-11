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

namespace App\Service;

/**
 * RFC 8628 §6.1 user_code: 20-letter alphabet with vowels and visually ambiguous letters removed
 * (BCDFGHJKLMNPQRSTVWXZ), 8 characters, no digits — kept normalized (uppercase, no dash) in
 * storage; formatted "XXXX-XXXX" only for display.
 */
final class UserCodeGenerator
{
    private const string ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';
    private const int LENGTH = 8;

    public function generate(): string
    {
        return new \Random\Randomizer()->getBytesFromString(self::ALPHABET, self::LENGTH);
    }

    public function format(string $normalizedCode): string
    {
        return wordwrap($normalizedCode, 4, '-', true);
    }

    // RFC 8628 §6.1: "the server should strip dashes and other punctuation [...] the user's
    // input should be uppercased before a comparison"
    public function normalize(string $input): string
    {
        return mb_strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $input) ?? '');
    }
}
