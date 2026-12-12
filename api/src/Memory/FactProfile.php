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

namespace App\Memory;

/**
 * A text prepared once for FactMatcher, so comparing a fact with hundreds of others does not
 * tokenize it each time.
 */
final readonly class FactProfile
{
    /**
     * @param list<string> $stems   the content words, lightly stemmed
     * @param list<string> $numbers the digits among them, sorted
     */
    public function __construct(
        public string $normalized,
        public array $stems,
        public array $numbers,
        public bool $negated,
        public ?string $properNouns,
    ) {
    }
}
