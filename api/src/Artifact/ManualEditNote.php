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

namespace App\Artifact;

use App\Entity\Artifact;
use App\Repository\ArtifactRepository;

/**
 * Tells the assistant, once, that the user edited an artifact of the conversation by hand: its own copy of
 * the source is stale, and an artifact_update built on it would fail or undo their work. The note rides
 * with the next user message, for the model only.
 */
final readonly class ManualEditNote
{
    public function __construct(private ArtifactRepository $artifacts)
    {
    }

    /**
     * The note for the next message of this conversation, the edits it names counted as announced. To call
     * before the flush that stores that message.
     */
    public function take(int $conversationId): ?string
    {
        $edited = $this->artifacts->findUserEdited($conversationId);
        if ([] === $edited) {
            return null;
        }

        $lines = array_map(static function (Artifact $artifact): string {
            $artifact->userEditAnnounced();

            // the title is the user's own words: quoted as data, on one line
            return \sprintf('- "%s" (id %s), now at version %d', str_replace('"', "'", $artifact->getTitle()), $artifact->getUuid()->toRfc4122(), $artifact->getCurrentVersion());
        }, $edited);

        return "[Note from Ada, not written by the user: since your last change the user edited by hand:\n".implode("\n", $lines)."\nCall artifact_read before changing any of them, and keep their edits.]";
    }
}
