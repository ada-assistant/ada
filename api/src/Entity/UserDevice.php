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
use App\Enum\McpTrustLevel;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Mcp\RemoteToolSourceInterface;
use App\Repository\UserDeviceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @phpstan-type DeviceToolSnapshot array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}
 */
#[ORM\Entity(repositoryClass: UserDeviceRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['user_id'])]
#[ORM\UniqueConstraint(columns: ['user_id', 'slug'])]
class UserDevice implements OwnedInterface, RemoteToolSourceInterface
{
    use TimestampableTrait;
    /**
     * The device announces its own `readOnlyHint` (`POST /api/cli/session`, cli/src/Mcp/ToolRegistry.php).
     * A compromised device process, or a stolen device token replayed from elsewhere, could
     * announce `shell_run`/`fs_write` as read-only and have the default READ_ONLY trust auto-approve
     * them with no bubble at all. Pinning the claim against the tools this server has actually
     * vetted as read-only — the CLI's own `readOnly(): true` tools — closes that: an unrecognised
     * name is never treated as read-only, whatever the announcement says.
     *
     * @var list<string>
     */
    private const array READ_ONLY_TOOL_NAMES = ['fs_read', 'fs_list', 'fs_search', 'fs_glob', 'fs_info', 'system_info', 'shell_read', 'shell_output', 'forge_read', 'ask_user', 'todo_write', 'plan_propose'];

    /**
     * What a delegated sub-task may read on the device: the read-only tools that need no human. Closed
     * by name, so a read-only tool added to READ_ONLY_TOOL_NAMES later stays out until listed here
     * (ask_user, todo_write and plan_propose drive the user's screen, and nobody answers in a sub-task).
     *
     * @var list<string>
     */
    private const array SUBTASK_TOOL_NAMES = ['fs_read', 'fs_list', 'fs_search', 'fs_glob', 'fs_info', 'system_info', 'shell_read', 'shell_output'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // exposed to the CLI and in Mercure topics instead of the internal id
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $publicId;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'devices')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 100)]
    private ?string $name = null;

    // prefixes the "device" tool namespace once the bridge to the CLI's own tools lands:
    // must stay stable once tools have been unlocked in a live conversation
    #[ORM\Column(length: 50)]
    private ?string $slug = null;

    #[ORM\Column(length: 30)]
    private ?string $platform = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $cliVersion = null;

    #[ORM\Column(length: 64, unique: true)]
    private ?string $tokenHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $lastIp = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    // v1: never FULL — a remote CLI device is limited to read-only/ask-user, see étapes 04/06
    #[ORM\Column(enumType: McpTrustLevel::class)]
    private McpTrustLevel $trust = McpTrustLevel::READ_ONLY;

    /** @var list<DeviceToolSnapshot>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $toolsSnapshot = null;

    // v1 default: a device only ever reaches PRIVATE conversations — see PrivacyPolicy
    #[ORM\Column(options: ['default' => false])]
    private bool $allowPublicTiers = false;

    public function __construct()
    {
        $this->publicId = Uuid::v7();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): Uuid
    {
        return $this->publicId;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    // OwnerVoter's attribute — UserDevice is owned by the user it belongs to
    public function getOwner(): ?User
    {
        return $this->user;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getPlatform(): ?string
    {
        return $this->platform;
    }

    public function setPlatform(string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    public function getCliVersion(): ?string
    {
        return $this->cliVersion;
    }

    public function setCliVersion(?string $cliVersion): static
    {
        $this->cliVersion = $cliVersion;

        return $this;
    }

    public function getTokenHash(): ?string
    {
        return $this->tokenHash;
    }

    public function setTokenHash(string $tokenHash): static
    {
        $this->tokenHash = $tokenHash;

        return $this;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(?\DateTimeImmutable $lastSeenAt): static
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }

    public function getLastIp(): ?string
    {
        return $this->lastIp;
    }

    public function setLastIp(?string $lastIp): static
    {
        $this->lastIp = $lastIp;

        return $this;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function setRevokedAt(?\DateTimeImmutable $revokedAt): static
    {
        $this->revokedAt = $revokedAt;

        return $this;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function getTrust(): McpTrustLevel
    {
        return $this->trust;
    }

    public function approvalFor(array $tool): PolicyDecision
    {
        $readOnly = (bool) ($tool['read_only'] ?? false) && \in_array($tool['name'], self::READ_ONLY_TOOL_NAMES, true);

        return $this->trust->approvalFor($readOnly);
    }

    /**
     * @param array{name: string, title: string|null, description: string|null, input_schema: array<string, mixed>, read_only: bool|null} $tool
     */
    public function allowsInSubtask(array $tool): bool
    {
        return PolicyDecision::ALLOW === $this->approvalFor($tool) && \in_array($tool['name'], self::SUBTASK_TOOL_NAMES, true);
    }

    public function icon(): string
    {
        return 'lucide:laptop';
    }

    public function describe(): string
    {
        return \sprintf('Tools exposed by the "%s" device.', $this->name);
    }

    public function setTrust(McpTrustLevel $trust): static
    {
        $this->trust = $trust;

        return $this;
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

    // the CLI sends its instructions as the system prompt of each conversation, not as a skill
    public function getInstructions(): ?string
    {
        return null;
    }

    public function disclosure(): ToolDisclosure
    {
        return ToolDisclosure::ALWAYS;
    }

    public function isAllowPublicTiers(): bool
    {
        return $this->allowPublicTiers;
    }

    public function setAllowPublicTiers(bool $allowPublicTiers): static
    {
        $this->allowPublicTiers = $allowPublicTiers;

        return $this;
    }

    // gates App\Mcp\McpCatalog's device source: online means "heartbeat seen within the grace
    // window", not merely "not revoked" — a crashed CLI must stop offering tools promptly
    public function isAvailable(\DateTimeImmutable $now, int $onlineGraceSeconds): bool
    {
        if ($this->isRevoked() || null === $this->lastSeenAt) {
            return false;
        }

        return $this->lastSeenAt >= $now->modify(\sprintf('-%d seconds', $onlineGraceSeconds));
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function toolPrefix(): string
    {
        return 'device';
    }

    // centralizes the 90-day sliding expiration (Q3.1): a token unused for that long is treated
    // as revoked by DeviceTokenHandler, without a separate expiresAt column to keep in sync.
    public function isExpiredOrRevoked(\DateTimeImmutable $now): bool
    {
        if ($this->isRevoked()) {
            return true;
        }

        $reference = $this->lastSeenAt ?? $this->getCreatedAt();
        if (null === $reference) {
            return false;
        }

        return $reference->modify('+90 days') < $now;
    }
}
