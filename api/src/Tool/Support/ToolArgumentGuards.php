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

namespace App\Tool\Support;

trait ToolArgumentGuards
{
    /**
     * @throws \InvalidArgumentException when $value is an empty string
     */
    private function requireString(string $value, string $name): string
    {
        if ('' === $value) {
            throw new \InvalidArgumentException(\sprintf('Parameter "%s" is required.', $name));
        }

        return $value;
    }

    /**
     * @throws \InvalidArgumentException when $value is not a positive integer
     */
    private function requirePositiveInt(int $value, string $name): int
    {
        if ($value <= 0) {
            throw new \InvalidArgumentException(\sprintf('Parameter "%s" must be a positive integer.', $name));
        }

        return $value;
    }
}
