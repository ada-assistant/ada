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
use App\Repository\UserIdentityRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * An identity at an SSO provider, attached to an account. The pair (provider, subject) is what names a person
 * at the provider; the e-mail address is kept for display only. The issuer is who vouched for the subject: a
 * provider id pointed at another issuer names other people.
 */
#[ORM\Entity(repositoryClass: UserIdentityRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_user_identity_subject', columns: ['provider', 'subject'])]
class UserIdentity
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    // @phpstan-ignore-next-line property.unusedType (int is assigned by Doctrine via reflection)
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'identities')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 64)]
    private ?string $provider = null;

    #[ORM\Column(length: 255)]
    private ?string $subject = null;

    // null until the identity is next used, or until its provider's issuer is about to change
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $issuer = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(User $user, string $provider, string $subject, ?string $email = null)
    {
        $this->user = $user;
        $this->provider = $provider;
        $this->subject = $subject;
        $this->email = $email;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getIssuer(): ?string
    {
        return $this->issuer;
    }

    public function setIssuer(?string $issuer): static
    {
        $this->issuer = $issuer;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): static
    {
        $this->lastUsedAt = $lastUsedAt;

        return $this;
    }
}
