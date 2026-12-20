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

namespace App\Schedule\Draft;

/**
 * What a sentence or an exchange became: the fields of the task form, each only when it was understood
 * and valid. Nothing here is saved; the person reads it in the form and saves it themselves.
 */
final readonly class TaskDraft
{
    /**
     * @param array<string, mixed> $fields     the form's fields by name (a field that was not understood is absent)
     * @param list<string>         $understood the fields the model deduced, as opposed to the text taken as it came
     */
    public function __construct(
        public array $fields,
        public array $understood,
    ) {
    }

    // the text itself as the instructions: what a draft falls back to when nothing could be deduced
    public static function promptOnly(string $prompt): self
    {
        return new self(['prompt' => $prompt], []);
    }
}
