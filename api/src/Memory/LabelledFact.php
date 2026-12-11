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
 * A fact the extraction found, with the short subject it was filed under. The topic is null when
 * the model gave none: the filer then asks for one separately.
 */
final readonly class LabelledFact
{
    public function __construct(
        public string $content,
        public ?string $topic = null,
    ) {
    }
}
