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

use App\Doctrine\Type\EncryptedStringType;
use App\Repository\TotpCredentialRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user's authenticator app. Kept apart from User, which is serialized whole into the session:
 * the secret must not travel there. Not enabled until a first code proved the app holds the secret.
 */
#[ORM\Entity(repositoryClass: TotpCredentialRepository::class)]
class TotpCredential
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $enabledAt = null;

    /** @var list<string> SHA-256 of each unused recovery code */
    #[ORM\Column]
    private array $recoveryCodes = [];

    // the time step of the last accepted code: a code is good once
    #[ORM\Column(nullable: true)]
    private ?int $lastStep = null;

    public function __construct(
        #[ORM\OneToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private User $owner,
        #[ORM\Column(type: EncryptedStringType::NAME)]
        private string $secret,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function setSecret(#[\SensitiveParameter] string $secret): static
    {
        $this->secret = $secret;

        return $this;
    }

    public function isEnabled(): bool
    {
        return null !== $this->enabledAt;
    }

    public function getEnabledAt(): ?\DateTimeImmutable
    {
        return $this->enabledAt;
    }

    public function setEnabledAt(\DateTimeImmutable $enabledAt): static
    {
        $this->enabledAt = $enabledAt;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getRecoveryCodes(): array
    {
        return $this->recoveryCodes;
    }

    /**
     * @param list<string> $recoveryCodes
     */
    public function setRecoveryCodes(array $recoveryCodes): static
    {
        $this->recoveryCodes = $recoveryCodes;

        return $this;
    }

    public function getLastStep(): ?int
    {
        return $this->lastStep;
    }

    public function setLastStep(int $lastStep): static
    {
        $this->lastStep = $lastStep;

        return $this;
    }
}
