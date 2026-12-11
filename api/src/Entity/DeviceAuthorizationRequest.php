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
use App\Enum\DeviceAuthorizationStatus;
use App\Repository\DeviceAuthorizationRequestRepository;
use Doctrine\ORM\Mapping as ORM;

// RFC 8628 device authorization request. userCode is stored normalized (uppercase, no dash) with
// no unique constraint — the 20-letter/8-char alphabet gives 20^8 ≈ 2.56e10 combinations, a
// collision on generation is handled in the service that mints it, not in the schema.
#[ORM\Entity(repositoryClass: DeviceAuthorizationRequestRepository::class)]
#[ORM\Index(columns: ['user_code'])]
class DeviceAuthorizationRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private ?string $deviceCodeHash = null;

    #[ORM\Column(length: 8)]
    private ?string $userCode = null;

    #[ORM\Column(enumType: DeviceAuthorizationStatus::class)]
    private DeviceAuthorizationStatus $status = DeviceAuthorizationStatus::PENDING;

    #[ORM\Column(length: 100)]
    private ?string $deviceName = null;

    #[ORM\Column(length: 30)]
    private ?string $platform = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $cliVersion = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $requestIp = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $approvedBy = null;

    #[ORM\ManyToOne(targetEntity: UserDevice::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?UserDevice $issuedDevice = null;

    // the plaintext token, encrypted at rest, held only between approval and the CLI's next poll;
    // cleared the moment /device/token hands it out (status -> CONSUMED)
    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $issuedToken = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeviceCodeHash(): ?string
    {
        return $this->deviceCodeHash;
    }

    public function setDeviceCodeHash(string $deviceCodeHash): static
    {
        $this->deviceCodeHash = $deviceCodeHash;

        return $this;
    }

    public function getUserCode(): ?string
    {
        return $this->userCode;
    }

    public function setUserCode(string $userCode): static
    {
        $this->userCode = $userCode;

        return $this;
    }

    public function getStatus(): DeviceAuthorizationStatus
    {
        return $this->status;
    }

    public function setStatus(DeviceAuthorizationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getDeviceName(): ?string
    {
        return $this->deviceName;
    }

    public function setDeviceName(string $deviceName): static
    {
        $this->deviceName = $deviceName;

        return $this;
    }

    public function getPlatform(): ?string
    {
        return $this->platform;
    }

    public function setPlatform(string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    public function getCliVersion(): ?string
    {
        return $this->cliVersion;
    }

    public function setCliVersion(?string $cliVersion): static
    {
        $this->cliVersion = $cliVersion;

        return $this;
    }

    public function getRequestIp(): ?string
    {
        return $this->requestIp;
    }

    public function setRequestIp(?string $requestIp): static
    {
        $this->requestIp = $requestIp;

        return $this;
    }

    public function getApprovedBy(): ?User
    {
        return $this->approvedBy;
    }

    public function setApprovedBy(?User $approvedBy): static
    {
        $this->approvedBy = $approvedBy;

        return $this;
    }

    public function getIssuedDevice(): ?UserDevice
    {
        return $this->issuedDevice;
    }

    public function setIssuedDevice(?UserDevice $issuedDevice): static
    {
        $this->issuedDevice = $issuedDevice;

        return $this;
    }

    public function getIssuedToken(): ?string
    {
        return $this->issuedToken;
    }

    public function setIssuedToken(?string $issuedToken): static
    {
        $this->issuedToken = $issuedToken;

        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null === $this->expiresAt || $this->expiresAt < $now;
    }
}
