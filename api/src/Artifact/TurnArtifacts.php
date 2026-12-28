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

use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Entity\Artifact;
use App\Entity\ArtifactPassage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\File\FilenameCleaner;
use App\File\GeneratedFileBuilder;
use App\Privacy\PrivacyPolicy;
use App\Repository\ArtifactPassageRepository;
use App\Repository\ArtifactRepository;

/**
 * What the artifact tools share during a turn: whose artifacts they act on, which ones the running tier may
 * read, and the step that shows the result.
 */
final readonly class TurnArtifacts
{
    public function __construct(
        private ConversationContext $conversationContext,
        private PrivacyPolicy $privacyPolicy,
        private ArtifactRepository $artifacts,
        private TurnStepCollector $steps,
        private ArtifactPassageRepository $passages,
    ) {
    }

    public function owner(): User
    {
        return $this->conversationContext->requireOwner();
    }

    public function conversation(): Conversation
    {
        return $this->conversationContext->requireConversation();
    }

    public function level(): PrivacyLevel
    {
        return $this->privacyPolicy->effectiveLevel();
    }

    /**
     * An artifact the tier may not read is not found, exactly like one that does not exist.
     *
     * @throws \InvalidArgumentException
     */
    public function find(string $id): Artifact
    {
        return $this->artifacts->findReadable($this->owner(), trim($id), $this->privacyPolicy->readableLevels(), $this->scope())
            ?? throw new \InvalidArgumentException('No artifact has this id. Use the id a previous artifact call returned, or artifact_list to find one.');
    }

    /**
     * @return list<Artifact>
     */
    public function search(string $query, int $limit): array
    {
        return $this->artifacts->searchReadable($this->owner(), $this->privacyPolicy->readableLevels(), trim($query), $limit, $this->scope());
    }

    /**
     * The passages of the library that match, those of the conversation's project first.
     *
     * @return list<ArtifactPassage>
     */
    public function passages(string $query, int $limit): array
    {
        return $this->passages->search($this->owner(), $this->privacyPolicy->readableLevels(), $query, $this->conversation()->getProject(), $limit);
    }

    /**
     * The title a tool may give: a code artifact is downloaded under it, so there it is a file name.
     *
     * @throws \InvalidArgumentException
     */
    public function title(ArtifactType $type, string $title): string
    {
        if (ArtifactType::CODE !== $type) {
            return $title;
        }

        $name = new FilenameCleaner()->clean($title);
        if (!GeneratedFileBuilder::isTextName($name)) {
            throw new \InvalidArgumentException(\sprintf('The title of a code artifact is its file name: end it with one of .%s.', implode(', .', GeneratedFileBuilder::TEXT_EXTENSIONS)));
        }

        return $name;
    }

    /**
     * Shows the artifact under the running step. What a private tier wrote may hold private content, so
     * the artifact becomes private with it; nothing here ever makes one public.
     */
    public function written(Artifact $artifact): void
    {
        if ($this->level()->isPrivate()) {
            $artifact->setPrivacy(PrivacyLevel::PRIVATE);
        }

        $this->steps->attachArtifact($artifact->getUuid()->toRfc4122(), $artifact->getCurrentVersion(), $artifact->getType(), $artifact->getTitle());
    }

    private function scope(): ?Conversation
    {
        $conversation = $this->conversation();

        return $conversation->isTemporary() ? $conversation : null;
    }
}
