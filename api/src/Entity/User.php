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
use App\Enum\NotificationEmailPreference;
use App\Enum\ThemePreference;
use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\HasLifecycleCallbacks]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    use TimestampableTrait;

    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private ?string $email = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $lastName = null;

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = ['ROLE_USER'];

    // null for an account that only signs in through an SSO provider or a passkey
    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordChangedAt = null;

    // an administrator moved the address a password reset goes to: see UserAdministration::holdsPasswordReset()
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emailChangedByAdminAt = null;

    // set once by a targeted UPDATE (KnownBrowserRepository): an account that has no known browser left is not a new one
    #[ORM\Column(nullable: true)]
    // @phpstan-ignore-next-line property.unusedType (the value comes from the database, assigned by Doctrine via reflection)
    private ?\DateTimeImmutable $firstSignedInAt = null;

    // when the dream pass last read this person's conversations: written by a targeted UPDATE, never through the entity
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastDreamAt = null;

    #[ORM\Column]
    private bool $isBlocked = false;

    #[ORM\Column(length: 10, enumType: ThemePreference::class, options: ['default' => 'system'])]
    private ThemePreference $theme = ThemePreference::SYSTEM;

    // when a scheduled task's outcome is also sent by e-mail: never, only without a working push, or always
    #[ORM\Column(length: 10, enumType: NotificationEmailPreference::class, options: ['default' => 'fallback'])]
    private NotificationEmailPreference $notificationEmail = NotificationEmailPreference::FALLBACK;

    // null falls back to APP_LOCALE, so an install that never touches this keeps its current language
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $locale = null;

    // an IANA identifier; null means unknown, tools then fall back to UTC
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $timezone = null;

    // a tier name from the configuration; null means "whatever tier is flagged default"
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $defaultTier = null;

    // free text the user wants every web conversation to follow (tone, format)
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $instructions = null;

    // what the assistant may do for this person: each one is a tool (or a nightly pass) withheld when off
    #[ORM\Column(options: ['default' => true])]
    private bool $memoryGeneration = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $webAccess = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $conversationSearch = true;

    #[ORM\Column(options: ['default' => 5000000])]
    private int $inputTokenQuota = 5000000;

    #[ORM\Column(options: ['default' => 1000000])]
    private int $outputTokenQuota = 1000000;

    /** @var Collection<int, Conversation> */
    #[ORM\OneToMany(targetEntity: Conversation::class, mappedBy: 'owner', cascade: ['remove'])]
    private Collection $conversations;

    /**
     * Declared so the ORM removes the generated media with their owner and the file cleaner hears about it.
     *
     * @var Collection<int, GeneratedMedia>
     */
    #[ORM\OneToMany(targetEntity: GeneratedMedia::class, mappedBy: 'owner', cascade: ['remove'])]
    private Collection $media;

    /** @var Collection<int, Project> */
    #[ORM\OneToMany(targetEntity: Project::class, mappedBy: 'owner', cascade: ['remove'])]
    private Collection $projects;

    /** @var Collection<int, Memory> */
    #[ORM\OneToMany(targetEntity: Memory::class, mappedBy: 'owner', cascade: ['remove'])]
    private Collection $memories;

    /** @var Collection<int, UserPushSubscription> */
    #[ORM\OneToMany(targetEntity: UserPushSubscription::class, mappedBy: 'user', cascade: ['remove'])]
    private Collection $pushSubscriptions;

    /** @var Collection<int, Passkey> */
    #[ORM\OneToMany(targetEntity: Passkey::class, mappedBy: 'user', cascade: ['remove'])]
    private Collection $passkeys;

    /** @var Collection<int, UserIdentity> */
    #[ORM\OneToMany(targetEntity: UserIdentity::class, mappedBy: 'user', cascade: ['remove'])]
    private Collection $identities;

    /** @var Collection<int, UserDevice> */
    #[ORM\OneToMany(targetEntity: UserDevice::class, mappedBy: 'user', cascade: ['remove'])]
    private Collection $devices;

    public function __construct()
    {
        $this->conversations = new ArrayCollection();
        $this->media = new ArrayCollection();
        $this->projects = new ArrayCollection();
        $this->memories = new ArrayCollection();
        $this->pushSubscriptions = new ArrayCollection();
        $this->passkeys = new ArrayCollection();
        $this->identities = new ArrayCollection();
        $this->devices = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        // stored in lower case: PostgreSQL compares text exactly, and two spellings of one address must stay one account
        $this->email = mb_strtolower($email);

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function isAdmin(): bool
    {
        return \in_array(self::ROLE_ADMIN, $this->roles, true);
    }

    public function setAdmin(bool $admin): static
    {
        $roles = array_values(array_diff($this->roles, [self::ROLE_ADMIN]));
        $this->roles = $admin ? [...$roles, self::ROLE_ADMIN] : $roles;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function hasPassword(): bool
    {
        return null !== $this->password && '' !== $this->password;
    }

    public function getPasswordChangedAt(): ?\DateTimeImmutable
    {
        return $this->passwordChangedAt;
    }

    public function getEmailChangedByAdminAt(): ?\DateTimeImmutable
    {
        return $this->emailChangedByAdminAt;
    }

    public function setEmailChangedByAdminAt(?\DateTimeImmutable $emailChangedByAdminAt): static
    {
        $this->emailChangedByAdminAt = $emailChangedByAdminAt;

        return $this;
    }

    public function getFirstSignedInAt(): ?\DateTimeImmutable
    {
        return $this->firstSignedInAt;
    }

    public function getLastDreamAt(): ?\DateTimeImmutable
    {
        return $this->lastDreamAt;
    }

    public function setPasswordChangedAt(?\DateTimeImmutable $passwordChangedAt): static
    {
        $this->passwordChangedAt = $passwordChangedAt;

        return $this;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function setFirstName(?string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function setLastName(?string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function isBlocked(): bool
    {
        return $this->isBlocked;
    }

    public function setIsBlocked(bool $isBlocked): static
    {
        $this->isBlocked = $isBlocked;

        return $this;
    }

    public function getTheme(): ThemePreference
    {
        return $this->theme;
    }

    public function setTheme(ThemePreference $theme): static
    {
        $this->theme = $theme;

        return $this;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function setLocale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getNotificationEmail(): NotificationEmailPreference
    {
        return $this->notificationEmail;
    }

    public function setNotificationEmail(NotificationEmailPreference $notificationEmail): static
    {
        $this->notificationEmail = $notificationEmail;

        return $this;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function setTimezone(?string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getDefaultTier(): ?string
    {
        return $this->defaultTier;
    }

    public function setDefaultTier(?string $defaultTier): static
    {
        $this->defaultTier = $defaultTier;

        return $this;
    }

    public function isMemoryGenerationEnabled(): bool
    {
        return $this->memoryGeneration;
    }

    public function setMemoryGeneration(bool $memoryGeneration): static
    {
        $this->memoryGeneration = $memoryGeneration;

        return $this;
    }

    public function isWebAccessEnabled(): bool
    {
        return $this->webAccess;
    }

    public function setWebAccess(bool $webAccess): static
    {
        $this->webAccess = $webAccess;

        return $this;
    }

    public function isConversationSearchEnabled(): bool
    {
        return $this->conversationSearch;
    }

    public function setConversationSearch(bool $conversationSearch): static
    {
        $this->conversationSearch = $conversationSearch;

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

    public function getInputTokenQuota(): int
    {
        return $this->inputTokenQuota;
    }

    public function setInputTokenQuota(int $inputTokenQuota): static
    {
        $this->inputTokenQuota = $inputTokenQuota;

        return $this;
    }

    public function getOutputTokenQuota(): int
    {
        return $this->outputTokenQuota;
    }

    public function setOutputTokenQuota(int $outputTokenQuota): static
    {
        $this->outputTokenQuota = $outputTokenQuota;

        return $this;
    }

    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->id === $user->getId();
    }

    /** @return Collection<int, Conversation> */
    public function getConversations(): Collection
    {
        return $this->conversations;
    }

    /** @return Collection<int, GeneratedMedia> */
    public function getMedia(): Collection
    {
        return $this->media;
    }

    /** @return Collection<int, Project> */
    public function getProjects(): Collection
    {
        return $this->projects;
    }

    /** @return Collection<int, Memory> */
    public function getMemories(): Collection
    {
        return $this->memories;
    }

    /** @return Collection<int, UserPushSubscription> */
    public function getPushSubscriptions(): Collection
    {
        return $this->pushSubscriptions;
    }

    /** @return Collection<int, Passkey> */
    public function getPasskeys(): Collection
    {
        return $this->passkeys;
    }

    /** @return Collection<int, UserIdentity> */
    public function getIdentities(): Collection
    {
        return $this->identities;
    }

    /** @return Collection<int, UserDevice> */
    public function getDevices(): Collection
    {
        return $this->devices;
    }

    public function getFullName(): string
    {
        return trim(($this->firstName ?? '').' '.($this->lastName ?? ''));
    }

    public function getInitials(): string
    {
        $name = trim($this->getFullName());
        if ('' === $name) {
            $name = $this->email ?? '?';
        }

        $words = preg_split('/\s+/', $name) ?: [];
        $initials = '';
        foreach ($words as $word) {
            if ('' !== $word) {
                $initials .= mb_strtoupper(mb_substr($word, 0, 1));
            }
        }

        return mb_substr($initials, 0, 2) ?: '?';
    }
}
