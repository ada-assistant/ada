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

use App\Enum\ArtifactAuthor;
use App\Repository\ArtifactVersionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One state of an artifact, whole: a version is never patched, the next one replaces it.
 */
#[ORM\Entity(repositoryClass: ArtifactVersionRepository::class)]
#[ORM\UniqueConstraint(columns: ['artifact_id', 'number'])]
class ArtifactVersion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Artifact::class, inversedBy: 'versions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Artifact $artifact;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    #[ORM\Column]
    private int $byteSize;

    #[ORM\Column(length: 10, enumType: ArtifactAuthor::class)]
    private ArtifactAuthor $author;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Artifact $artifact, int $number, string $content, ArtifactAuthor $author)
    {
        $this->artifact = $artifact;
        $this->number = $number;
        $this->content = $content;
        $this->byteSize = \strlen($content);
        $this->author = $author;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getArtifact(): Artifact
    {
        return $this->artifact;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getByteSize(): int
    {
        return $this->byteSize;
    }

    public function getAuthor(): ArtifactAuthor
    {
        return $this->author;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
