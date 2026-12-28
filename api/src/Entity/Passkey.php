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
use App\Repository\PasskeyRepository;
use Doctrine\ORM\Mapping as ORM;
use Webauthn\CredentialRecord;

// CredentialRecord (mapped-superclass, XML-mapped by the bundle) exposes its own fields as public
// properties — the "no public property" convention does not apply to inherited vendor state.
#[ORM\Entity(repositoryClass: PasskeyRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Passkey extends CredentialRecord
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'passkeys')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public static function fromCredentialRecord(CredentialRecord $credentialRecord, User $user, ?string $defaultLabel = null): self
    {
        $passkey = new self(
            $credentialRecord->publicKeyCredentialId,
            $credentialRecord->type,
            $credentialRecord->transports,
            $credentialRecord->attestationType,
            $credentialRecord->trustPath,
            $credentialRecord->aaguid,
            $credentialRecord->credentialPublicKey,
            $credentialRecord->userHandle,
            $credentialRecord->counter,
            $credentialRecord->otherUI,
            $credentialRecord->backupEligible,
            $credentialRecord->backupStatus,
            $credentialRecord->uvInitialized,
            $credentialRecord->rpId,
        );
        $passkey->user = $user;
        $passkey->label = $defaultLabel;

        return $passkey;
    }

    // called on every successful login: the assertion validator re-persists the anti-replay
    // counter (and backup flags) each time, not only at registration
    public function syncFrom(CredentialRecord $credentialRecord): void
    {
        $this->counter = $credentialRecord->counter;
        $this->backupEligible = $credentialRecord->backupEligible;
        $this->backupStatus = $credentialRecord->backupStatus;
        $this->uvInitialized = $credentialRecord->uvInitialized;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $this->label = $label;

        return $this;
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
