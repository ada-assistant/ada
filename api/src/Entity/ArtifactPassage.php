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

namespace App\Entity;

use App\Repository\ArtifactPassageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A piece of the current source of an artifact, small enough to be handed to the model as a search result.
 * The passages are rewritten with every version; the full-text index of PostgreSQL sits on `content`.
 */
#[ORM\Entity(repositoryClass: ArtifactPassageRepository::class)]
class ArtifactPassage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Artifact::class, inversedBy: 'passages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Artifact $artifact;

    #[ORM\Column]
    private int $position;

    // where the passage starts in the source, in characters: what artifact_read takes as its offset
    #[ORM\Column]
    private int $startOffset;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    public function __construct(Artifact $artifact, int $position, int $startOffset, string $content)
    {
        $this->artifact = $artifact;
        $this->position = $position;
        $this->startOffset = $startOffset;
        $this->content = $content;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getArtifact(): Artifact
    {
        return $this->artifact;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getStartOffset(): int
    {
        return $this->startOffset;
    }

    public function getContent(): string
    {
        return $this->content;
    }
}
