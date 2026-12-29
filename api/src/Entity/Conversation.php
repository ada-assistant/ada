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
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use App\Enum\PrivacyLevel;
use App\Repository\ConversationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: ConversationRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['owner_id', 'type', 'last_activity_at'], name: 'idx_conversation_owner_type_activity')]
#[ORM\Index(columns: ['owner_id', 'archived_at'], name: 'idx_conversation_owner_archived')]
class Conversation implements OwnedInterface
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $uuid;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $title = null;

    // true while $title is only an excerpt of the first user message, waiting for
    // GenerateConversationTitleHandler — the one thing that lets the handler still overwrite it; a
    // title set by a manual rename clears this and becomes untouchable
    #[ORM\Column(options: ['default' => false])]
    private bool $titlePending = false;

    #[ORM\Column(enumType: ConversationType::class, options: ['default' => 'chat'])]
    private ConversationType $type = ConversationType::CHAT;

    // where the conversation lives, fixed at creation: it survives the deletion of the device
    // (which only nulls $device) and decides the prompt, the tools and whether memory applies
    #[ORM\Column(enumType: ConversationSurface::class, options: ['default' => 'web'])]
    private ConversationSurface $surface = ConversationSurface::WEB;

    // a terminal conversation is the terminal's: the web app lists and reads it only once its owner
    // shared it from there (`/share`), and stops the day they take that back
    #[ORM\Column(options: ['default' => false])]
    private bool $webVisible = false;

    // the messaging app a DIRECT or SHARED conversation is held in (a key of "channels"), fixed at creation
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $channel = null;

    // chosen before the first message and never changed: no long-term memory in or out, listed
    // nowhere, deleted by PurgeTemporaryConversationsHandler a day after its last activity
    #[ORM\Column(options: ['default' => false])]
    private bool $temporary = false;

    // a guided "get to know me" interview, fixed at creation: the prompt carries the interview
    // playbook for the whole conversation (InterviewInputProcessor). Never CLI, never temporary.
    #[ORM\Column(options: ['default' => false])]
    private bool $interview = false;

    // the agent tier name (the configuration "agents.<name>"); null resolves to the default tier at read time
    #[ORM\Column(nullable: true)]
    private ?string $model = null;

    // the selected reasoning mode (the configuration "models.<name>.reasoning.<mode>"); null resolves
    // to the model's default (first declared) mode at read time. Kept even while a tier whose
    // model declares no mode is selected — it is simply ignored then.
    #[ORM\Column(nullable: true)]
    private ?string $reasoning = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'conversations')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $owner = null;

    /**
     * The most permissive tier that has ever answered in this conversation — a monotone ratchet,
     * starting PRIVATE and latching to PUBLIC the first time a public tier responds, never back.
     * Chat::setModel() lets a conversation change tier mid-way, so a mined window can straddle
     * both regimes; this is what decides whether the facts App\Memory\MemoryMaintenanceRunner
     * extracts from it may reach a public memory model. Classification follows where a fact has
     * already been exposed, not how sensitive it looks — see markExposure().
     */
    #[ORM\Column(length: 10, enumType: PrivacyLevel::class, options: ['default' => 'private'])]
    private PrivacyLevel $privacy = PrivacyLevel::PRIVATE;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    /** id of the last ChatMessage folded into $summary; null/0 means nothing folded yet */
    #[ORM\Column(nullable: true)]
    private ?int $summarizedUntilId = null;

    /**
     * id of the last ChatMessage the long-term memory consolidation has read. Independent of
     * $summarizedUntilId: that one serves context management and is driven by how much the window
     * weighs, this one tracks what has been mined for souvenirs. They move for unrelated reasons —
     * tying the second to the first is what kept the memory box empty (a conversation under the
     * fold threshold never produced a summary, so it was never consolidated either).
     */
    #[ORM\Column(nullable: true)]
    private ?int $consolidatedUntilId = null;

    /** size of the last request of the last turn (prompt + completion), null when unknown or after a fold */
    #[ORM\Column(nullable: true)]
    private ?int $contextTokens = null;

    /** @var Collection<int, ChatMessage> */
    #[ORM\OneToMany(targetEntity: ChatMessage::class, mappedBy: 'conversation', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => \SortDirection::Ascending, 'id' => \SortDirection::Ascending])]
    private Collection $messages;

    /**
     * Skills read at least once in this conversation, so the tools they unlock stay on the wire
     * for its whole lifetime instead of being withheld again on the next turn — see
     * App\Ai\Round\SkillScopedToolRoundProcessor.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $unlockedSkills = null;

    /**
     * When user-visible content was last added — a user message, an assistant answer, an error row.
     * Deliberately not $updatedAt: TimestampableTrait's #[ORM\PreUpdate] re-stamps that one on every
     * flush where the entity is dirty, which a working-memory compaction, a generated title, a skill
     * unlock or a rename all are — none of which the user can see.
     *
     * Nullable for the schema only; populated from the constructor onwards. A row without a value
     * reads as "never unread" — a safe failure mode.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastActivityAt = null;

    /** last time the owner viewed this conversation — drives isUnread()/the app badge */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastReadAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $favorite = false;

    /** out of the sidebar and the palette's resting state, still readable and searchable */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    // the scheduled run this conversation was opened to talk about; the run may go, the conversation stays
    #[ORM\ManyToOne(targetEntity: ScheduledTaskRun::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ScheduledTaskRun $sourceTaskRun = null;

    #[ORM\ManyToOne(targetEntity: Project::class, inversedBy: 'conversations')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Project $project = null;

    // the device that runs this conversation's local tools (App\Mcp\McpCatalog); null once it is deleted
    #[ORM\ManyToOne(targetEntity: UserDevice::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?UserDevice $device = null;

    // which folder of the device a terminal conversation works in: a SHA-256 the CLI computes, so the
    // path itself is never stored in clear. `ada --continue` reopens the latest one of its own folder.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $workspaceKey = null;

    // the running ada process whose tools serve this conversation: the last one that wrote to it
    #[ORM\ManyToOne(targetEntity: DeviceSession::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DeviceSession $deviceSession = null;

    // the CLI owns its agent definition and sends it once, at creation: frozen so the prompt prefix stays
    // byte-identical from one turn to the next. The context is workspace file content, hence encrypted.
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $agentPrompt = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $agentContext = null;

    // the owner's instructions as they were when the conversation started: editing them later must
    // not move the prompt prefix of the conversations already open
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $userInstructions = null;

    // what the conversation read of the owner's memory on its first turn, as it was rendered: a
    // summary rewritten overnight must not move the prompt prefix of the conversations already open
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $memorySnapshot = null;

    // the privacy level the snapshot was rendered for; null while none was taken
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $memorySnapshotLevel = null;

    public function __construct()
    {
        $this->uuid = Uuid::v7();
        $this->messages = new ArrayCollection();
        $this->lastActivityAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUuid(): Uuid
    {
        return $this->uuid;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $title = null !== $title ? trim($title) : null;
        $this->title = ('' === $title) ? null : $title;

        return $this;
    }

    public function isTitlePending(): bool
    {
        return $this->titlePending;
    }

    public function setTitlePending(bool $titlePending): static
    {
        $this->titlePending = $titlePending;

        return $this;
    }

    public function getType(): ConversationType
    {
        return $this->type;
    }

    public function setType(ConversationType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function isScheduled(): bool
    {
        return ConversationType::SCHEDULED === $this->type;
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

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getPrivacy(): PrivacyLevel
    {
        return $this->privacy;
    }

    /** never downgrades: a tier that already answered PUBLIC keeps this PUBLIC forever */
    public function markExposure(PrivacyLevel $tier): void
    {
        if (PrivacyLevel::PUBLIC === $tier) {
            $this->privacy = PrivacyLevel::PUBLIC;
        }
    }

    public function getLastActivityAt(): ?\DateTimeImmutable
    {
        return $this->lastActivityAt;
    }

    /**
     * Records user-visible content. Child ChatMessages don't dirty the Conversation, so
     * #[ORM\PreUpdate] would not fire on its own — and it is the wrong hook anyway, see
     * $lastActivityAt's docblock.
     *
     * Takes the row's own createdAt so that last_activity_at >= MAX(chat_message.created_at) holds
     * for every conversation.
     *
     * New content brings an archived conversation back: a notification would otherwise lead to a
     * conversation no list shows.
     *
     * @return bool true when that took it out of the archive, so the caller tells the sidebar
     */
    public function markActivity(?\DateTimeImmutable $at = null): bool
    {
        $this->lastActivityAt = $at ?? new \DateTimeImmutable();

        $unarchived = null !== $this->archivedAt;
        $this->archivedAt = null;

        return $unarchived;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setSummary(?string $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function getSummarizedUntilId(): ?int
    {
        return $this->summarizedUntilId;
    }

    public function setSummarizedUntilId(?int $summarizedUntilId): static
    {
        $this->summarizedUntilId = $summarizedUntilId;

        return $this;
    }

    public function getContextTokens(): ?int
    {
        return $this->contextTokens;
    }

    public function setContextTokens(?int $contextTokens): static
    {
        $this->contextTokens = $contextTokens;

        return $this;
    }

    public function getConsolidatedUntilId(): ?int
    {
        return $this->consolidatedUntilId;
    }

    public function setConsolidatedUntilId(?int $consolidatedUntilId): static
    {
        $this->consolidatedUntilId = $consolidatedUntilId;

        return $this;
    }

    /** @return Collection<int, ChatMessage> */
    public function getMessages(): Collection
    {
        return $this->messages;
    }

    /** @return list<string> */
    public function getUnlockedSkills(): array
    {
        return $this->unlockedSkills ?? [];
    }

    /** @return bool true when the skill was not already unlocked, i.e. the caller must flush */
    public function unlockSkill(string $skillId): bool
    {
        $unlocked = $this->getUnlockedSkills();
        if (\in_array($skillId, $unlocked, true)) {
            return false;
        }

        // insertion order is load-bearing: it is what lets a later unlock append to the tool block
        // rather than reshuffle it — see SkillScopedToolRoundProcessor
        $unlocked[] = $skillId;
        $this->unlockedSkills = $unlocked;

        return true;
    }

    public function getLastReadAt(): ?\DateTimeImmutable
    {
        return $this->lastReadAt;
    }

    /** sets the in-memory value only — persist via ConversationRepository::persistReadMark() */
    public function markRead(): void
    {
        $this->lastReadAt = new \DateTimeImmutable();
    }

    /** true once user-visible content landed after the owner last looked */
    public function isUnread(): bool
    {
        return null !== $this->lastReadAt
            && null !== $this->lastActivityAt
            && $this->lastActivityAt > $this->lastReadAt;
    }

    public function isFavorite(): bool
    {
        return $this->favorite;
    }

    public function setFavorite(bool $favorite): static
    {
        $this->favorite = $favorite;

        return $this;
    }

    public function isArchived(): bool
    {
        return null !== $this->archivedAt;
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    /** sets the in-memory value only — persist via ConversationRepository::persistArchiveMark() */
    public function setArchivedAt(?\DateTimeImmutable $archivedAt): static
    {
        $this->archivedAt = $archivedAt;

        return $this;
    }

    public function getSourceTaskRun(): ?ScheduledTaskRun
    {
        return $this->sourceTaskRun;
    }

    public function setSourceTaskRun(?ScheduledTaskRun $sourceTaskRun): static
    {
        $this->sourceTaskRun = $sourceTaskRun;

        return $this;
    }

    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function setProject(?Project $project): static
    {
        $this->project = $project;

        return $this;
    }

    public function getUserInstructions(): ?string
    {
        return $this->userInstructions;
    }

    public function setUserInstructions(?string $userInstructions): static
    {
        $this->userInstructions = $userInstructions;

        return $this;
    }

    public function getMemorySnapshot(): ?string
    {
        return $this->memorySnapshot;
    }

    public function hasMemorySnapshotFor(PrivacyLevel $level): bool
    {
        return $level->value === $this->memorySnapshotLevel;
    }

    // a null snapshot is one too: nothing was known, and nothing appears mid-conversation
    public function pinMemory(?string $snapshot, PrivacyLevel $level): static
    {
        $this->memorySnapshot = $snapshot;
        $this->memorySnapshotLevel = $level->value;

        return $this;
    }

    public function getAgentPrompt(): ?string
    {
        return $this->agentPrompt;
    }

    public function getAgentContext(): ?string
    {
        return $this->agentContext;
    }

    public function getWorkspaceKey(): ?string
    {
        return $this->workspaceKey;
    }

    public function setWorkspaceKey(?string $workspaceKey): static
    {
        $this->workspaceKey = $workspaceKey;

        return $this;
    }

    public function setAgentDefinition(string $prompt, ?string $context): static
    {
        $this->agentPrompt = $prompt;
        $this->agentContext = $context;

        return $this;
    }

    public function getSurface(): ConversationSurface
    {
        return $this->surface;
    }

    public function setSurface(ConversationSurface $surface): static
    {
        $this->surface = $surface;

        return $this;
    }

    public function isCli(): bool
    {
        return ConversationSurface::CLI === $this->surface;
    }

    public function isWebVisible(): bool
    {
        return $this->webVisible;
    }

    public function setWebVisible(bool $webVisible): static
    {
        $this->webVisible = $webVisible;

        return $this;
    }

    // what the browser must neither list, read nor hear of (ConversationRepository::ON_WEB says it in DQL)
    public function isHiddenFromWeb(): bool
    {
        return $this->isCli() && !$this->webVisible;
    }

    public function getChannel(): ?string
    {
        return $this->channel;
    }

    public function setChannel(?string $channel): static
    {
        $this->channel = $channel;

        return $this;
    }

    public function isShared(): bool
    {
        return ConversationSurface::SHARED === $this->surface;
    }

    public function isTemporary(): bool
    {
        return $this->temporary;
    }

    public function isInterview(): bool
    {
        return $this->interview;
    }

    public function setInterview(bool $interview): static
    {
        $this->interview = $interview;

        return $this;
    }

    public function setTemporary(bool $temporary): static
    {
        $this->temporary = $temporary;

        return $this;
    }

    // the web only reads these: a scheduled run has no one to answer, and a terminal conversation
    // needs its machine (workspace, tools, approvals) which a web turn cannot reach
    public function isReadOnly(): bool
    {
        return $this->isScheduled() || ConversationSurface::WEB !== $this->surface;
    }

    public function getDeviceSession(): ?DeviceSession
    {
        return $this->deviceSession;
    }

    public function setDeviceSession(?DeviceSession $deviceSession): static
    {
        $this->deviceSession = $deviceSession;

        return $this;
    }

    public function getDevice(): ?UserDevice
    {
        return $this->device;
    }

    public function setDevice(?UserDevice $device): static
    {
        $this->device = $device;

        return $this;
    }
}
