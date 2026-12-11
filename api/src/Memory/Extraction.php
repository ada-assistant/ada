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
 * What one extraction call produced: the facts kept, and what PHP threw away from the model's
 * answer. A conversation whose every fact was dropped looks exactly like "nothing worth keeping"
 * from the outside, so the drops and the raw answer travel with the result.
 */
final readonly class Extraction
{
    public const string UNGROUNDED_NUMBER = 'ungrounded_number';
    public const string TRANSIENT = 'transient';

    /**
     * @param list<LabelledFact>                              $facts   kept
     * @param list<array{fact: LabelledFact, reason: string}> $dropped filtered out, with the reason
     * @param string                                          $raw     the model's answer, thinking removed
     * @param bool                                            $none    the model listed no fact
     * @param string|null                                     $reason  why it kept nothing, in its own words (only with no fact)
     */
    public function __construct(
        public array $facts,
        public array $dropped = [],
        public string $raw = '',
        public bool $none = false,
        public ?string $reason = null,
    ) {
    }

    /**
     * @param list<LabelledFact> $facts
     */
    public static function of(array $facts): self
    {
        return new self($facts);
    }
}
