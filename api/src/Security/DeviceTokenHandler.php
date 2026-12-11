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

namespace App\Security;

use App\Repository\UserDeviceRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

// resolves the api firewall's stateless bearer token — never accepts a session cookie, never
// exchanges a token for one. See UserDevice::isExpiredOrRevoked() for the 90-day sliding
// expiration (Q3.1) applied here alongside an explicit revocation.
final readonly class DeviceTokenHandler implements AccessTokenHandlerInterface
{
    private const string TOKEN_PREFIX = 'ada_';

    public function __construct(
        private UserDeviceRepository $devices,
        private ClockInterface $clock = new NativeClock(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if (!str_starts_with($accessToken, self::TOKEN_PREFIX)) {
            $this->logger?->info('A bearer token without the device prefix was refused on the api firewall.');

            throw new BadCredentialsException('Invalid device token.');
        }

        $device = $this->devices->findOneByTokenHash(hash('sha256', $accessToken));

        if (null === $device || $device->isExpiredOrRevoked($this->clock->now())) {
            // never the token itself, only whether it was known: a revoked CLI and a guessed token read differently
            $this->logger?->info('A device token was refused.', ['reason' => null === $device ? 'unknown' : 'expired_or_revoked', 'device_id' => $device?->getId()]);

            throw new BadCredentialsException('Invalid or expired device token.');
        }

        return new UserBadge($device->getUser()->getUserIdentifier(), null, ['device_id' => $device->getId()]);
    }
}
