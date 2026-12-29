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

namespace App\Ai\History;

use App\Entity\ChatMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * What ApprovalResumption puts back of a turn that waited for an approval.
 */
final readonly class ResumedTurn
{
    /**
     * @param ChatMessage                                                            $row          the answer the turn left while it waited: the one that goes on replaces it
     * @param list<MessageInterface>                                                 $messages     its calls and their results, after the user's message
     * @param list<array{index: int, reference: string, name: string, host: string}> $sources      what its tools numbered, kept with the answer that replaces it
     * @param ?ToolCall                                                              $approvedCall the call the user approved, still to be run (ApprovedCallRunner); null when it was declined
     * @param ?ToolCallMessage                                                       $waiting      the result of `$messages` that stands for it until it has run
     */
    public function __construct(
        public ChatMessage $row,
        public array $messages,
        public array $sources,
        public ?ToolCall $approvedCall = null,
        public ?ToolCallMessage $waiting = null,
    ) {
    }
}
