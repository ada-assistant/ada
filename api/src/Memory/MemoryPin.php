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

use App\Entity\Conversation;

/**
 * The set a conversation reads memory through is frozen at the moment it was created: a souvenir
 * saved later, or a theme born on a later night, only shows up in the *next* conversation.
 *
 * The `# Memory` section sits in the system message, ahead of everything else the model receives,
 * so a souvenir landing mid-conversation would invalidate the whole cached prompt prefix on the
 * next turn — and memory_save is something the system prompt actively encourages. Nothing is lost
 * in the meantime: the fact is still in the turn's own history, and the working-memory fold
 * carries it into the summary. Scheduled channels are exempt: they re-run against the same
 * long-lived conversation with no history to preserve, so freezing would pin them to whatever was
 * known the day the channel was created.
 *
 * Extracted out of UserMemoryProvider so a second consumer — the "N private facts withheld" count
 * on the chat composer — applies the exact same cutoff that produced
 * the rendered turn; two independent implementations of this rule would drift, and the count would
 * stop matching what was actually withheld.
 */
final class MemoryPin
{
    public function at(?Conversation $conversation): ?\DateTimeImmutable
    {
        if (null === $conversation || $conversation->isScheduled()) {
            return null;
        }

        return $conversation->getCreatedAt();
    }
}
