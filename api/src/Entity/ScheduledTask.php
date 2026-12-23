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
use App\Entity\Trait\TimestampableTrait;
use App\Enum\PrivacyLevel;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Repository\ScheduledTaskRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ScheduledTaskRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['active', 'next_run_at'])]
#[ORM\Index(columns: ['owner_id'])]
class ScheduledTask implements OwnedInterface
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $prompt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $description = null;

    /** a SCHEDULE task sets exactly one of cronExpression / runAt (recurring vs one-off); any other trigger sets neither */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $cronExpression = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $runAt = null;

    /** IANA tz used only to interpret the cron; 'UTC' is a placeholder always overwritten at creation */
    #[ORM\Column(length: 64)]
    private string $timezone = 'UTC';

    // the agent tier name (the configuration "agents.<name>"); null resolves to the default tier at read time
    #[ORM\Column(nullable: true)]
    private ?string $model = null;

    // the selected reasoning mode (the configuration "models.<name>.reasoning.<mode>"); null both for a
    // tier whose model declares none and as "use the default (first) mode"
    #[ORM\Column(nullable: true)]
    private ?string $reasoning = null;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextRunAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    // end of the last day a recurring clock task may run, in its own timezone; null = never ends
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    #[ORM\Column(enumType: TaskTrigger::class, options: ['default' => 'schedule'])]
    private TaskTrigger $triggerType = TaskTrigger::SCHEDULE;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $triggerConfig = null;

    /**
     * what a polled trigger has already seen; null until its first pass.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $triggerCursor = null;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $webhookTokenHash = null;

    #[ORM\Column(enumType: TaskNotifyMode::class, options: ['default' => 'always'])]
    private TaskNotifyMode $notifyMode = TaskNotifyMode::ALWAYS;

    // whether a run is given the last delivered result and the notebook; off, nothing is injected
    #[ORM\Column(options: ['default' => false])]
    private bool $remember = false;

    // what the task wrote for its next run: model-written from content it read, so it is only ever data
    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $noteUpdatedAt = null;

    // the privacy of the tier that wrote the note: it is not handed to a less private one
    #[ORM\Column(nullable: true, enumType: PrivacyLevel::class)]
    private ?PrivacyLevel $notePrivacy = null;

    #[ORM\OneToOne(targetEntity: Conversation::class, cascade: ['remove'])]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation = null;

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

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPrompt(): ?string
    {
        return $this->prompt;
    }

    public function setPrompt(string $prompt): static
    {
        $this->prompt = $prompt;

        return $this;
    }

    public function getCronExpression(): ?string
    {
        return $this->cronExpression;
    }

    public function setCronExpression(?string $cronExpression): static
    {
        $this->cronExpression = $cronExpression;

        return $this;
    }

    public function getRunAt(): ?\DateTimeImmutable
    {
        return $this->runAt;
    }

    public function setRunAt(?\DateTimeImmutable $runAt): static
    {
        $this->runAt = $runAt;

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getNotifyMode(): TaskNotifyMode
    {
        return $this->notifyMode;
    }

    public function setNotifyMode(TaskNotifyMode $notifyMode): static
    {
        $this->notifyMode = $notifyMode;

        return $this;
    }

    public function isRemember(): bool
    {
        return $this->remember;
    }

    public function setRemember(bool $remember): static
    {
        $this->remember = $remember;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getNoteUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->noteUpdatedAt;
    }

    public function getNotePrivacy(): ?PrivacyLevel
    {
        return $this->notePrivacy;
    }

    public function saveNote(string $note, PrivacyLevel $privacy, \DateTimeImmutable $at): static
    {
        $this->note = $note;
        $this->noteUpdatedAt = $at;
        $this->notePrivacy = $privacy;

        return $this;
    }

    public function clearNote(): static
    {
        $this->note = null;
        $this->noteUpdatedAt = null;
        $this->notePrivacy = null;

        return $this;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function setEndsAt(?\DateTimeImmutable $endsAt): static
    {
        $this->endsAt = $endsAt;

        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(?string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function getReasoning(): ?string
    {
        return $this->reasoning;
    }

    public function setReasoning(?string $reasoning): static
    {
        $this->reasoning = $reasoning;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getNextRunAt(): ?\DateTimeImmutable
    {
        return $this->nextRunAt;
    }

    public function setNextRunAt(?\DateTimeImmutable $nextRunAt): static
    {
        $this->nextRunAt = $nextRunAt;

        return $this;
    }

    public function getLastRunAt(): ?\DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function setLastRunAt(?\DateTimeImmutable $lastRunAt): static
    {
        $this->lastRunAt = $lastRunAt;

        return $this;
    }

    public function isRecurring(): bool
    {
        return null !== $this->cronExpression;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function setConversation(?Conversation $conversation): static
    {
        $this->conversation = $conversation;

        return $this;
    }

    public function getTriggerType(): TaskTrigger
    {
        return $this->triggerType;
    }

    public function setTriggerType(TaskTrigger $triggerType): static
    {
        $this->triggerType = $triggerType;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getTriggerConfig(): array
    {
        return $this->triggerConfig ?? [];
    }

    /**
     * @param array<string, mixed> $triggerConfig
     */
    public function setTriggerConfig(array $triggerConfig): static
    {
        $this->triggerConfig = [] === $triggerConfig ? null : $triggerConfig;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTriggerCursor(): ?array
    {
        return $this->triggerCursor;
    }

    /**
     * @param array<string, mixed>|null $triggerCursor
     */
    public function setTriggerCursor(?array $triggerCursor): static
    {
        $this->triggerCursor = $triggerCursor;

        return $this;
    }

    public function getWebhookTokenHash(): ?string
    {
        return $this->webhookTokenHash;
    }

    public function setWebhookTokenHash(?string $webhookTokenHash): static
    {
        $this->webhookTokenHash = $webhookTokenHash;

        return $this;
    }
}
