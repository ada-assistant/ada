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
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// the configuration of the instance, one row (id 1): only ever read and written through raw DBAL
// (App\Config\InstanceConfigStore), the entity is here for the schema and the key rotation
#[ORM\Entity]
class InstanceConfig
{
    public const int ID = 1;

    public function __construct(
        // the whole document as JSON text: providers' keys, SSO secrets and bot tokens are in it
        #[ORM\Column(type: EncryptedStringType::NAME)]
        private string $document,
        // moves by one on every save: what an administrator read is what they replace, or nothing
        #[ORM\Column]
        private int $revision,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $updatedBy = null,
        #[ORM\Id]
        #[ORM\Column]
        private int $id = self::ID,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getDocument(): string
    {
        return $this->document;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }
}
