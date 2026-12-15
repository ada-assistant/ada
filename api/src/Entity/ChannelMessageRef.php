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

use App\Repository\ChannelMessageRefRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A message Ada posted that something must be found back from: the question of a tool approval
 * (to withdraw its buttons once answered), or a message a reply to which is the only link to its thread.
 */
#[ORM\Entity(repositoryClass: ChannelMessageRefRepository::class)]
#[ORM\Index(columns: ['external_ref'])]
class ChannelMessageRef
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ChannelThread::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ChannelThread $thread;

    #[ORM\Column(length: 255)]
    private string $externalRef;

    #[ORM\ManyToOne(targetEntity: ToolApprovalRequest::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?ToolApprovalRequest $approval;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(ChannelThread $thread, string $externalRef, ?ToolApprovalRequest $approval = null, \DateTimeImmutable $now = new \DateTimeImmutable())
    {
        $this->thread = $thread;
        $this->externalRef = $externalRef;
        $this->approval = $approval;
        $this->createdAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getThread(): ChannelThread
    {
        return $this->thread;
    }

    public function getExternalRef(): string
    {
        return $this->externalRef;
    }

    public function getApproval(): ?ToolApprovalRequest
    {
        return $this->approval;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
