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
use App\Entity\Trait\SyncStateTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Repository\CalendarRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CalendarRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['owner_id'])]
class Calendar implements OwnedInterface
{
    use SyncStateTrait;
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    #[ORM\Column(length: 100)]
    private ?string $label = null;

    #[ORM\Column(type: EncryptedStringType::NAME)]
    private ?string $url = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(string $url): static
    {
        $this->url = $url;

        return $this;
    }

    // only a file-like last segment ("basic.ics") is ever shown
    public function getUrlTail(): ?string
    {
        $path = parse_url((string) $this->url, \PHP_URL_PATH);
        $last = \is_string($path) ? basename(rtrim($path, '/')) : '';

        return 1 === preg_match('/^[\w-]{1,40}\.[A-Za-z0-9]{2,5}$/', $last) ? '…/'.$last : null;
    }

    /** host part only — the full URL is a secret capability link, never shown in the UI */
    public function getUrlHost(): ?string
    {
        if (null === $this->url) {
            return null;
        }

        return parse_url($this->url, \PHP_URL_HOST) ?: null;
    }
}
