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

use App\Enum\UsageSource;
use App\Repository\UsageRecordRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What one day cost, per account, source, tier and model. A journal and never a gate: the quota reads
 * UserTokenUsage. Written by App\Quota\UsageRecorder in raw SQL, the ORM only reads it.
 */
#[ORM\Entity(repositoryClass: UsageRecordRepository::class)]
#[ORM\UniqueConstraint(columns: ['day', 'user_id', 'source', 'tier', 'model'])]
// a unique constraint does not see two null accounts as equal: the instance's own lines need their own key
#[ORM\UniqueConstraint(columns: ['instance_key'])]
#[ORM\Index(columns: ['day'])]
#[ORM\Index(columns: ['user_id', 'day'])]
class UsageRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    // @phpstan-ignore property.unusedType (assigned by Doctrine)
    private ?int $id = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    // @phpstan-ignore property.unusedType (written in SQL, hydrated by Doctrine)
    private ?User $user = null;

    #[ORM\Column(length: 20, enumType: UsageSource::class)]
    private UsageSource $source;

    #[ORM\Column(length: 100)]
    private string $tier = '';

    #[ORM\Column(length: 100)]
    private string $model = '';

    #[ORM\Column(length: 255, nullable: true)]
    // @phpstan-ignore property.unusedType (written in SQL, hydrated by Doctrine)
    private ?string $instanceKey = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $inputTokens = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $outputTokens = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $cachedInputTokens = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $weightedInputTokens = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $weightedOutputTokens = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $units = 0;

    // millionths of the currency; null when the model has no price
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    // @phpstan-ignore property.unusedType (written in SQL, hydrated by Doctrine)
    private ?int $costMicros = null;

    public function __construct(\DateTimeImmutable $day, UsageSource $source)
    {
        $this->day = $day;
        $this->source = $source;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getSource(): UsageSource
    {
        return $this->source;
    }

    public function getTier(): string
    {
        return $this->tier;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getInstanceKey(): ?string
    {
        return $this->instanceKey;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getCachedInputTokens(): int
    {
        return $this->cachedInputTokens;
    }

    public function getWeightedInputTokens(): int
    {
        return $this->weightedInputTokens;
    }

    public function getWeightedOutputTokens(): int
    {
        return $this->weightedOutputTokens;
    }

    public function getUnits(): int
    {
        return $this->units;
    }

    public function getCostMicros(): ?int
    {
        return $this->costMicros;
    }
}
