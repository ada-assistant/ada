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
use App\Repository\DeviceRpcCallRepository;
use Doctrine\ORM\Mapping as ORM;

// the shared mailbox App\Mcp\Transport\ReverseTransport polls: a request/response pair per
// device_rpc_call row, since the worker (blocked in the tool call) and the php container (handling
// the CLI's POST /api/cli/rpc) are different processes. The SDK's ClientState renumbers requests
// from 1 on every connection, so ReverseTransport sends each under a random id of its own: the
// (device, requestId) constraint then holds across workers serving the same device.
//
// request/response can carry file content read off the user's disk, so both are encrypted at rest
// (EncryptedStringType, same as Calendar::$url) — stored as a JSON string rather than the native
// Types::JSON, since the encrypted column is a plain TEXT underneath. The public getRequest()/
// getResponse() API still returns arrays; only the storage representation changed.
#[ORM\Entity(repositoryClass: DeviceRpcCallRepository::class)]
#[ORM\UniqueConstraint(columns: ['device_id', 'request_id'])]
class DeviceRpcCall
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: UserDevice::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?UserDevice $device = null;

    #[ORM\Column(length: 40)]
    private ?string $requestId = null;

    #[ORM\Column(type: EncryptedStringType::NAME)]
    private string $request = '{}';

    #[ORM\Column(type: EncryptedStringType::NAME, length: 16_777_215, nullable: true)]
    private ?string $response = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    // when a worker last said it still waits for this answer: a call whose worker died is never handed out again
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $waitedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->waitedAt = $this->createdAt;
    }

    public function getWaitedAt(): ?\DateTimeImmutable
    {
        return $this->waitedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDevice(): ?UserDevice
    {
        return $this->device;
    }

    public function setDevice(UserDevice $device): static
    {
        $this->device = $device;

        return $this;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function setRequestId(string $requestId): static
    {
        $this->requestId = $requestId;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getRequest(): array
    {
        /* @var array<string, mixed> */
        return json_decode($this->request, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $request */
    public function setRequest(array $request): static
    {
        $this->request = json_encode($request, \JSON_THROW_ON_ERROR);

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getResponse(): ?array
    {
        if (null === $this->response) {
            return null;
        }

        /* @var array<string, mixed> */
        return json_decode($this->response, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $response */
    public function setResponse(array $response): static
    {
        $this->response = json_encode($response, \JSON_THROW_ON_ERROR);

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isAnswered(): bool
    {
        return null !== $this->response;
    }
}
