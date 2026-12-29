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
use App\Enum\McpAuthMode;
use App\Enum\McpOAuthClientMode;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Enum\ToolDisclosure;
use App\Mcp\RemoteToolSourceInterface;
use App\Repository\McpConnectorRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A remote MCP server (streamable HTTP) the user plugged into Ada, with the owner's permission for
 * each of its tools. Secrets (URL, headers, OAuth client secret and tokens) are encrypted at rest
 * and never leave the API.
 *
 * @phpstan-import-type RemoteToolSnapshot from RemoteToolSourceInterface
 *
 * @phpstan-type OAuthMetadata array{issuer?: string, authorization_endpoint: string, token_endpoint: string, registration_endpoint?: string, revocation_endpoint?: string, auth_methods?: list<string>, resource: string, scopes?: list<string>}
 */
#[ORM\Entity(repositoryClass: McpConnectorRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['owner_id'])]
#[ORM\UniqueConstraint(columns: ['owner_id', 'slug'])]
class McpConnector implements OwnedInterface, RemoteToolSourceInterface
{
    use SyncStateTrait;
    use TimestampableTrait;

    public const int MAX_HEADERS = 4;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    #[ORM\Column(length: 100)]
    private ?string $label = null;

    // frozen once created: it prefixes every tool name, which a live conversation may already have unlocked
    #[ORM\Column(length: 50)]
    private ?string $slug = null;

    #[ORM\Column(type: EncryptedStringType::NAME)]
    private ?string $url = null;

    #[ORM\Column(enumType: McpAuthMode::class)]
    private McpAuthMode $authMode = McpAuthMode::NONE;

    // JSON {name: value}, at most MAX_HEADERS
    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $headers = null;

    #[ORM\Column(enumType: PrivacyLevel::class, options: ['default' => 'private'])]
    private PrivacyLevel $privacy = PrivacyLevel::PRIVATE;

    // a terminal reads files nobody vetted: it gets the account's connectors only where the owner said so
    #[ORM\Column(options: ['default' => false])]
    private bool $allowTerminal = false;

    #[ORM\Column(enumType: McpOAuthClientMode::class, nullable: true)]
    private ?McpOAuthClientMode $oauthClientMode = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $oauthClientId = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $oauthClientSecret = null;

    /** @var OAuthMetadata|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $oauthMetadata = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $accessToken = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $refreshToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $tokenExpiresAt = null;

    /** @var list<RemoteToolSnapshot>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $toolsSnapshot = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $instructions = null;

    /** @var array<string, string> raw tool name => PolicyDecision value */
    #[ORM\Column(type: Types::JSON)]
    private array $toolPermissions = [];

    // applied to a tool with no explicit permission (read-only by its own hint, or not)
    #[ORM\Column(enumType: PolicyDecision::class, options: ['default' => 'allow'])]
    private PolicyDecision $readOnlyDefault = PolicyDecision::ALLOW;

    #[ORM\Column(enumType: PolicyDecision::class, options: ['default' => 'ask_user'])]
    private PolicyDecision $writeDefault = PolicyDecision::ASK_USER;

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

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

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

    /** host part only — the full URL is never shown again */
    public function getUrlHost(): ?string
    {
        return null === $this->url ? null : (parse_url($this->url, \PHP_URL_HOST) ?: null);
    }

    public function getAuthMode(): McpAuthMode
    {
        return $this->authMode;
    }

    public function setAuthMode(McpAuthMode $authMode): static
    {
        $this->authMode = $authMode;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        if (null === $this->headers) {
            return [];
        }

        $decoded = json_decode($this->headers, true);

        return \is_array($decoded) ? array_map(strval(...), $decoded) : [];
    }

    /**
     * @param array<string, string> $headers
     */
    public function setHeaders(array $headers): static
    {
        $this->headers = [] === $headers ? null : json_encode($headers, \JSON_THROW_ON_ERROR);

        return $this;
    }

    public function getPrivacy(): PrivacyLevel
    {
        return $this->privacy;
    }

    public function setPrivacy(PrivacyLevel $privacy): static
    {
        $this->privacy = $privacy;

        return $this;
    }

    public function isAllowTerminal(): bool
    {
        return $this->allowTerminal;
    }

    public function setAllowTerminal(bool $allowTerminal): static
    {
        $this->allowTerminal = $allowTerminal;

        return $this;
    }

    public function getOauthClientMode(): ?McpOAuthClientMode
    {
        return $this->oauthClientMode;
    }

    public function setOauthClientMode(?McpOAuthClientMode $oauthClientMode): static
    {
        $this->oauthClientMode = $oauthClientMode;

        return $this;
    }

    public function getOauthClientId(): ?string
    {
        return $this->oauthClientId;
    }

    public function setOauthClientId(?string $oauthClientId): static
    {
        $this->oauthClientId = $oauthClientId;

        return $this;
    }

    public function getOauthClientSecret(): ?string
    {
        return $this->oauthClientSecret;
    }

    public function setOauthClientSecret(?string $oauthClientSecret): static
    {
        $this->oauthClientSecret = $oauthClientSecret;

        return $this;
    }

    /**
     * @return OAuthMetadata|null
     */
    public function getOauthMetadata(): ?array
    {
        return $this->oauthMetadata;
    }

    /**
     * @param OAuthMetadata|null $oauthMetadata
     */
    public function setOauthMetadata(?array $oauthMetadata): static
    {
        $this->oauthMetadata = $oauthMetadata;

        return $this;
    }

    public function getAccessToken(): ?string
    {
        return $this->accessToken;
    }

    public function getRefreshToken(): ?string
    {
        return $this->refreshToken;
    }

    public function getTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->tokenExpiresAt;
    }

    public function setTokens(?string $accessToken, ?string $refreshToken, ?\DateTimeImmutable $expiresAt): static
    {
        $this->accessToken = $accessToken;
        $this->refreshToken = $refreshToken;
        $this->tokenExpiresAt = $expiresAt;

        return $this;
    }

    public function isConnected(): bool
    {
        return null !== $this->accessToken;
    }

    /** a connector the model may use: it answered a discovery, and holds a token when it was asked to */
    public function isUsable(): bool
    {
        return null !== $this->toolsSnapshot && (McpAuthMode::OAUTH_NOW !== $this->authMode || $this->isConnected());
    }

    /**
     * @return list<RemoteToolSnapshot>|null
     */
    public function getToolsSnapshot(): ?array
    {
        return $this->toolsSnapshot;
    }

    /**
     * @param list<RemoteToolSnapshot>|null $toolsSnapshot
     */
    public function setToolsSnapshot(?array $toolsSnapshot): static
    {
        $this->toolsSnapshot = $toolsSnapshot;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return $this->instructions;
    }

    public function setInstructions(?string $instructions): static
    {
        $this->instructions = $instructions;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getToolPermissions(): array
    {
        return $this->toolPermissions;
    }

    /**
     * @param array<string, PolicyDecision> $permissions raw tool name => decision
     */
    public function setToolPermissions(array $permissions): static
    {
        $this->toolPermissions = array_map(static fn (PolicyDecision $decision): string => $decision->value, $permissions);

        return $this;
    }

    public function getReadOnlyDefault(): PolicyDecision
    {
        return $this->readOnlyDefault;
    }

    public function setReadOnlyDefault(PolicyDecision $readOnlyDefault): static
    {
        $this->readOnlyDefault = $readOnlyDefault;

        return $this;
    }

    public function getWriteDefault(): PolicyDecision
    {
        return $this->writeDefault;
    }

    public function setWriteDefault(PolicyDecision $writeDefault): static
    {
        $this->writeDefault = $writeDefault;

        return $this;
    }

    public function toolPrefix(): string
    {
        return 'mcp';
    }

    /**
     * @param RemoteToolSnapshot $tool
     */
    public function permissionFor(array $tool): PolicyDecision
    {
        $explicit = isset($this->toolPermissions[$tool['name']]) ? PolicyDecision::tryFrom($this->toolPermissions[$tool['name']]) : null;

        return $explicit ?? ($this->isReadOnly($tool) ? $this->readOnlyDefault : $this->writeDefault);
    }

    /**
     * The server's own `readOnlyHint`: it only decides which group a tool is listed in and which
     * default applies — the owner's choice is what protects, never a third party's claim.
     *
     * @param RemoteToolSnapshot $tool
     */
    public function isReadOnly(array $tool): bool
    {
        return true === ($tool['read_only'] ?? null);
    }

    public function approvalFor(array $tool): PolicyDecision
    {
        return $this->permissionFor($tool);
    }

    public function icon(): string
    {
        return 'lucide:plug';
    }

    public function describe(): string
    {
        return \sprintf('Tools exposed by the "%s" connector.', $this->label);
    }

    public function disclosure(): ToolDisclosure
    {
        return ToolDisclosure::SKILL;
    }
}
