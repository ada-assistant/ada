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

use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Enum\AuditOutcome;
use App\Repository\AuditEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of the audit journal. Written once by App\Audit\AuditLogger (a plain INSERT), never
 * changed, and only ever removed by age.
 */
#[ORM\Entity(repositoryClass: AuditEventRepository::class)]
#[ORM\Index(columns: ['occurred_at'])]
#[ORM\Index(columns: ['actor_id', 'occurred_at'])]
#[ORM\Index(columns: ['subject_id', 'occurred_at'])]
#[ORM\Index(columns: ['action', 'occurred_at'])]
class AuditEvent
{
    public const int LABEL_LENGTH = 180;
    public const int TARGET_LABEL_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param array<string, bool|int|float|string>|null $context
     */
    public function __construct(
        #[ORM\Column]
        private \DateTimeImmutable $occurredAt,
        #[ORM\Column(length: 40, enumType: AuditAction::class)]
        private AuditAction $action,
        #[ORM\Column(length: 10, enumType: AuditOutcome::class)]
        private AuditOutcome $outcome,
        #[ORM\Column(length: 10, enumType: AuditOrigin::class)]
        private AuditOrigin $origin,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $actor = null,
        // the actor's address at the time: it outlives the account, until the line is purged
        #[ORM\Column(length: self::LABEL_LENGTH, nullable: true)]
        private ?string $actorLabel = null,
        // the account concerned, when it is not the actor
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $subject = null,
        #[ORM\Column(length: 30, nullable: true)]
        private ?string $targetType = null,
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $targetId = null,
        #[ORM\Column(length: self::TARGET_LABEL_LENGTH, nullable: true)]
        private ?string $targetLabel = null,
        #[ORM\Column(length: 45, nullable: true)]
        private ?string $ip = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $userAgent = null,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        private ?array $context = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getAction(): AuditAction
    {
        return $this->action;
    }

    public function getOutcome(): AuditOutcome
    {
        return $this->outcome;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getActorLabel(): ?string
    {
        return $this->actorLabel;
    }

    public function getSubject(): ?User
    {
        return $this->subject;
    }

    public function getTargetType(): ?string
    {
        return $this->targetType;
    }

    public function getTargetId(): ?string
    {
        return $this->targetId;
    }

    public function getTargetLabel(): ?string
    {
        return $this->targetLabel;
    }

    public function getOrigin(): AuditOrigin
    {
        return $this->origin;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    /**
     * @return array<string, bool|int|float|string>
     */
    public function getContext(): array
    {
        return $this->context ?? [];
    }
}
