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
 * What FactMatcher says about a new text compared with an existing fact. SAME, COVERED and COVERS are
 * settled without a model; CLOSE only names a candidate, it never decides anything.
 */
enum MatchVerdict: string
{
    /** the same fact, worded differently */
    case SAME = 'same';
    /** the new text adds nothing: the existing fact says it all */
    case COVERED = 'covered';
    /** the new text says everything the existing fact does, and more */
    case COVERS = 'covers';
    /** probably the same subject: a candidate for the model, never a decision */
    case CLOSE = 'close';
    case DISTINCT = 'distinct';

    /** whether the two texts are one fact for the machine: nothing is lost by keeping a single one */
    public function isKnown(): bool
    {
        return self::SAME === $this || self::COVERED === $this;
    }

    /** whether the two texts are about the same thing, however they differ */
    public function isRelated(): bool
    {
        return self::DISTINCT !== $this;
    }
}
