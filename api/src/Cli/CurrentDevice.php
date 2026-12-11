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

namespace App\Cli;

use App\Api\Problem\ApiProblemException;
use App\Entity\DeviceSession;
use App\Entity\UserDevice;
use App\Repository\DeviceSessionRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

// request-scoped "current device", mirroring App\Ai\ConversationContext — the User alone is not
// enough on the api firewall: which appareil is speaking matters (04's tool bridge, approvals).
class CurrentDevice implements ResetInterface
{
    private ?UserDevice $device = null;
    private ?string $sessionHeader = null;
    private ?DeviceSession $session = null;
    private bool $sessionResolved = false;

    public function __construct(private readonly ?DeviceSessionRepository $sessions = null)
    {
    }

    public function set(UserDevice $device): void
    {
        $this->device = $device;
    }

    public function get(): ?UserDevice
    {
        return $this->device;
    }

    /**
     * @throws \RuntimeException when no device is set in the current context
     */
    public function requireDevice(): UserDevice
    {
        if (null === $this->device) {
            throw new \RuntimeException('No device in the current context.');
        }

        return $this->device;
    }

    // the raw X-Ada-Session value; validated only when something asks for the session
    public function setSessionHeader(?string $header): void
    {
        $this->sessionHeader = null === $header || '' === $header ? null : $header;
    }

    /**
     * @throws ApiProblemException 400 when the header is not a UUID
     */
    public function sessionPublicId(): ?Uuid
    {
        if (null === $this->sessionHeader) {
            return null;
        }

        if (!Uuid::isValid($this->sessionHeader)) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'invalid_session', 'X-Ada-Session must be a UUID.');
        }

        return Uuid::fromString($this->sessionHeader);
    }

    // null without a header, or when the header names no session of this device
    public function session(): ?DeviceSession
    {
        if (!$this->sessionResolved) {
            $publicId = $this->sessionPublicId();
            $this->session = null !== $publicId && null !== $this->device
                ? $this->sessions?->findOneByDeviceAndPublicId($this->device, $publicId)
                : null;
            $this->sessionResolved = true;
        }

        return $this->session;
    }

    /**
     * @throws ApiProblemException 409 when a session is announced by the header but unknown (purged
     *                             after a long sleep): the CLI announces again
     */
    public function requireSessionIfSent(): ?DeviceSession
    {
        if (null === $this->sessionPublicId()) {
            return null;
        }

        return $this->session() ?? throw new ApiProblemException(Response::HTTP_CONFLICT, 'unknown_session', 'This session is unknown: announce it again.');
    }

    // one bucket per process, so five terminals do not trip each other's limit; a header that names no
    // known session falls back to the device's bucket, or a random UUID would mint a fresh one each time
    public function limiterKey(): string
    {
        $device = $this->requireDevice();
        $session = $this->session();

        return null === $session ? (string) $device->getPublicId() : $device->getPublicId().':'.$session->getPublicId();
    }

    public function reset(): void
    {
        $this->device = null;
        $this->sessionHeader = null;
        $this->session = null;
        $this->sessionResolved = false;
    }
}
