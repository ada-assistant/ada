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

use App\Enum\WebSessionMethod;
use App\Repository\WebSessionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One signed-in browser. The PHP session carries a random key and this row its hash: a session
 * whose row is gone is signed out on its next request.
 */
#[ORM\Entity(repositoryClass: WebSessionRepository::class)]
#[ORM\Index(columns: ['owner_id'])]
#[ORM\Index(columns: ['remember_me_series'])]
class WebSession implements OwnedInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userAgent = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    // the series of the browser's remember-me cookie, deleted with the session
    #[ORM\Column(length: 88, nullable: true)]
    private ?string $rememberMeSeries = null;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $owner,
        #[ORM\Column(length: 64, unique: true)]
        private string $keyHash,
        #[ORM\Column(length: 16, enumType: WebSessionMethod::class)]
        private WebSessionMethod $method,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->lastSeenAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getKeyHash(): string
    {
        return $this->keyHash;
    }

    public function getMethod(): WebSessionMethod
    {
        return $this->method;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = null === $userAgent ? null : mb_substr($userAgent, 0, 255);

        return $this;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function setIp(?string $ip): static
    {
        $this->ip = $ip;

        return $this;
    }

    public function getRememberMeSeries(): ?string
    {
        return $this->rememberMeSeries;
    }

    public function setRememberMeSeries(?string $rememberMeSeries): static
    {
        $this->rememberMeSeries = $rememberMeSeries;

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
}
