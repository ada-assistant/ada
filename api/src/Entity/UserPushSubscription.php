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
use App\Repository\UserPushSubscriptionRepository;
use Doctrine\ORM\Mapping as ORM;
use WebPush\Exception\OperationException;
use WebPush\SubscriptionInterface;

#[ORM\Entity(repositoryClass: UserPushSubscriptionRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'user_push_subscription')]
#[ORM\UniqueConstraint(columns: ['endpoint'])]
#[ORM\Index(columns: ['user_id'], name: 'idx_push_sub_user')]
class UserPushSubscription implements SubscriptionInterface
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'pushSubscriptions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 2048)]
    private string $endpoint = '';

    #[ORM\Column(length: 512)]
    private string $p256dh = '';

    #[ORM\Column(length: 255)]
    private string $auth = '';

    /**
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $contentEncodings = ['aes128gcm', 'aesgcm'];

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $userAgent = null;

    // consecutive refusals by the push service; moved by targeted UPDATEs, never by a flush
    #[ORM\Column(options: ['default' => 0])]
    private int $rejectionCount = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function setEndpoint(string $endpoint): static
    {
        $this->endpoint = $endpoint;

        return $this;
    }

    public function getP256dh(): string
    {
        return $this->p256dh;
    }

    public function setP256dh(string $p256dh): static
    {
        $this->p256dh = $p256dh;

        return $this;
    }

    public function getAuth(): string
    {
        return $this->auth;
    }

    public function setAuth(string $auth): static
    {
        $this->auth = $auth;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getContentEncodings(): array
    {
        return $this->contentEncodings;
    }

    /**
     * @param list<string> $contentEncodings
     */
    public function setContentEncodings(array $contentEncodings): static
    {
        $this->contentEncodings = $contentEncodings;

        return $this;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = $userAgent;

        return $this;
    }

    public function getRejectionCount(): int
    {
        return $this->rejectionCount;
    }

    /**
     * @return array<string, string>
     */
    public function getKeys(): array
    {
        return [
            'p256dh' => $this->p256dh,
            'auth' => $this->auth,
        ];
    }

    public function hasKey(string $key): bool
    {
        return isset($this->getKeys()[$key]);
    }

    public function getKey(string $key): string
    {
        $keys = $this->getKeys();
        if (!isset($keys[$key])) {
            throw new OperationException(\sprintf('The key "%s" does not exist.', $key));
        }

        return $keys[$key];
    }

    public function getExpirationTime(): ?int
    {
        return null;
    }

    /**
     * @return list<string>
     */
    public function getSupportedContentEncodings(): array
    {
        return $this->contentEncodings;
    }

    /**
     * @return array<string, string|string[]>
     */
    public function jsonSerialize(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'supportedContentEncodings' => $this->contentEncodings,
            'keys' => $this->getKeys(),
        ];
    }
}
