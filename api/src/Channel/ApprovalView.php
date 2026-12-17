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

namespace App\Channel;

/**
 * A tool call waiting for its owner, as a platform shows it. Texts are already translated; the
 * two data strings are what the buttons send back (see ApprovalButtonToken).
 */
final readonly class ApprovalView
{
    public function __construct(
        public string $question,
        public string $summary,
        public string $allowLabel,
        public string $denyLabel,
        public string $allowData,
        public string $denyData,
        // null while pending; then the sentence that replaces the buttons
        public ?string $outcome = null,
    ) {
    }
}
