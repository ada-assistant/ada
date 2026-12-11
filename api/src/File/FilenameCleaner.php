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

namespace App\File;

/**
 * A file name from outside (the model, an upload) made safe to store and show: no directory, only
 * letters, digits and . _ - and spaces, 120 characters at most.
 */
final readonly class FilenameCleaner
{
    private const int MAX_LENGTH = 120;

    /**
     * @param string|null $fallback what an empty result becomes; null makes it an error
     */
    public function clean(string $filename, ?string $fallback = null): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = (string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $name);
        $name = mb_substr(trim($name, ". \t"), 0, self::MAX_LENGTH);

        if ('' !== $name) {
            return $name;
        }

        return $fallback ?? throw new \InvalidArgumentException('Parameter "filename" is required.');
    }
}
