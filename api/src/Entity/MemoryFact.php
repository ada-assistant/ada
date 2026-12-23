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

use App\Entity\Trait\TimestampableTrait;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One durable fact inside a MemoryTheme, classified public or private — the unit App\Privacy\
 * PrivacyPolicy filters on. Themes group facts under a topic; facts carry the actual sensitivity.
 *
 * No createdAt setter, same reason as MemoryTheme: a fact's position in the rendered block is
 * decided once (App\Memory\FactSync matches by content so an unchanged fact keeps its row, hence
 * its createdAt and its privacy — see FactSync's docblock).
 */
#[ORM\Entity(repositoryClass: MemoryFactRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['theme_id', 'created_at'])]
class MemoryFact implements OwnedInterface
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MemoryTheme::class, inversedBy: 'facts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?MemoryTheme $theme = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $content = null;

    // fail-closed: an unclassified fact defaults to private — see PrivacyLevel's docblock for why
    // this default is the opposite of a model's own (the configuration models.<x>.privacy: PUBLIC)
    #[ORM\Column(length: 10, enumType: PrivacyLevel::class, options: ['default' => 'private'])]
    private PrivacyLevel $privacy = PrivacyLevel::PRIVATE;

    // the subject the extraction gave this fact: a theme is the set of topics it gathers — see MemoryFiler
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $topic = null;

    // the precise thing the fact is about ("Seat Ateca", "Symfony"), asked of the model after
    // filing; a subject that keeps coming back earns its own theme — see SubjectSplitter
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $about = null;

    // false until the model was asked: a fact about nothing in particular has about = null too
    #[ORM\Column(options: ['default' => false])]
    private bool $aboutKnown = false;

    // inferred by the dream pass from several conversations rather than said by the user: shown as
    // such, and hedged in the written note
    #[ORM\Column(options: ['default' => false])]
    private bool $derived = false;

    // the day the user said it, carried over from the inbox row: see Memory::$observedAt
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $observedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTheme(): ?MemoryTheme
    {
        return $this->theme;
    }

    /** delegates to the theme's owner — App\Security\Voter\OwnerVoter checks this directly */
    public function getOwner(): ?User
    {
        return $this->theme?->getOwner();
    }

    public function setTheme(MemoryTheme $theme): static
    {
        $this->theme = $theme;

        return $this;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getTopic(): ?string
    {
        return $this->topic;
    }

    public function setTopic(?string $topic): static
    {
        $this->topic = $topic;

        return $this;
    }

    public function getPrivacy(): PrivacyLevel
    {
        return $this->privacy;
    }

    public function setPrivacy(PrivacyLevel $privacy): static
    {
        $this->privacy = $privacy;

        return $this;
    }

    public function getAbout(): ?string
    {
        return $this->about;
    }

    public function isAboutKnown(): bool
    {
        return $this->aboutKnown;
    }

    /** @param bool $known false puts the fact back in the "never asked" state */
    public function setAbout(?string $about, bool $known = true): static
    {
        $this->about = $known ? $about : null;
        $this->aboutKnown = $known;

        return $this;
    }

    public function isDerived(): bool
    {
        return $this->derived;
    }

    public function setDerived(bool $derived): static
    {
        $this->derived = $derived;

        return $this;
    }

    public function getObservedAt(): ?\DateTimeImmutable
    {
        return $this->observedAt;
    }

    public function setObservedAt(?\DateTimeImmutable $observedAt): static
    {
        $this->observedAt = $observedAt;

        return $this;
    }
}
