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
use App\Repository\UserTokenUsageRepository;
use Doctrine\ORM\Mapping as ORM;

/** one row per user; TokenQuotaManager lazily zeroes the counters when periodKey (YYYY-MM) rolls over — no cron */
#[ORM\Entity(repositoryClass: UserTokenUsageRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(columns: ['user_id'])]
class UserTokenUsage
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    // @phpstan-ignore-next-line property.unusedType (int is assigned by Doctrine via reflection)
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 7)]
    private string $periodKey;

    #[ORM\Column(options: ['default' => 0])]
    private int $inputTokens = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $outputTokens = 0;

    // the period whose threshold alert has been sent; written by UserTokenUsageRepository only
    #[ORM\Column(length: 7, nullable: true)]
    // @phpstan-ignore property.unusedType (written by a DQL update, hydrated by Doctrine)
    private ?string $alertedPeriodKey = null;

    public function __construct(User $user, string $periodKey)
    {
        $this->user = $user;
        $this->periodKey = $periodKey;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getAlertedPeriodKey(): ?string
    {
        return $this->alertedPeriodKey;
    }

    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    public function setPeriodKey(string $periodKey): static
    {
        $this->periodKey = $periodKey;

        return $this;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function setInputTokens(int $inputTokens): static
    {
        $this->inputTokens = $inputTokens;

        return $this;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function setOutputTokens(int $outputTokens): static
    {
        $this->outputTokens = $outputTokens;

        return $this;
    }
}
