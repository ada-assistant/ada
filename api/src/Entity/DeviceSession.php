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

use App\Repository\DeviceSessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One running `ada` process of a device. The device is the trust and token boundary; the session is
 * what owns a tool set, a Mercure topic and a presence, so two terminals (or a `-p` next to a TUI)
 * never share them. The id is chosen by the client.
 *
 * @phpstan-import-type DeviceToolSnapshot from UserDevice
 */
#[ORM\Entity(repositoryClass: DeviceSessionRepository::class)]
#[ORM\UniqueConstraint(columns: ['device_id', 'public_id'])]
class DeviceSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $publicId;

    #[ORM\ManyToOne(targetEntity: UserDevice::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserDevice $device;

    /** @var list<DeviceToolSnapshot>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $toolsSnapshot = null;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(UserDevice $device, Uuid $publicId, \DateTimeImmutable $now = new \DateTimeImmutable())
    {
        $this->device = $device;
        $this->publicId = $publicId;
        $this->lastSeenAt = $now;
        $this->createdAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): Uuid
    {
        return $this->publicId;
    }

    public function getDevice(): UserDevice
    {
        return $this->device;
    }

    /** @return list<DeviceToolSnapshot>|null */
    public function getToolsSnapshot(): ?array
    {
        return $this->toolsSnapshot;
    }

    /** @param list<DeviceToolSnapshot>|null $toolsSnapshot */
    public function setToolsSnapshot(?array $toolsSnapshot): static
    {
        $this->toolsSnapshot = $toolsSnapshot;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function touch(\DateTimeImmutable $now): static
    {
        $this->lastSeenAt = $now;

        return $this;
    }

    // a clean exit: the process is gone, its tools must stop being offered at once
    public function close(): static
    {
        $this->lastSeenAt = new \DateTimeImmutable('@0');

        return $this;
    }

    public function isAlive(\DateTimeImmutable $now, int $graceSeconds): bool
    {
        return !$this->device->isRevoked() && $this->lastSeenAt >= $now->modify(\sprintf('-%d seconds', $graceSeconds));
    }
}
