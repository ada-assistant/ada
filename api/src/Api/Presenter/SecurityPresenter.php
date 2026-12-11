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

namespace App\Api\Presenter;

use App\Api\Resource\DeviceResource;
use App\Api\Resource\PasskeyResource;
use App\Api\Resource\WebSessionResource;
use App\Entity\Passkey;
use App\Entity\UserDevice;
use App\Entity\WebSession;
use App\Http\UserAgentSummary;

/**
 * Presents what the profile's security and devices tabs list. Neither a passkey's credential
 * material nor a device's token hash is ever returned.
 */
final readonly class SecurityPresenter
{
    public function passkey(Passkey $passkey): PasskeyResource
    {
        return new PasskeyResource(
            $passkey->getId(),
            $passkey->getLabel(),
            $passkey->getCreatedAt()?->format(\DATE_ATOM),
            $passkey->getLastUsedAt()?->format(\DATE_ATOM),
        );
    }

    public function device(UserDevice $device): DeviceResource
    {
        return new DeviceResource(
            $device->getId(),
            $device->getPublicId()->toRfc4122(),
            (string) $device->getName(),
            (string) $device->getSlug(),
            (string) $device->getPlatform(),
            $device->getCliVersion(),
            $device->getLastSeenAt()?->format(\DATE_ATOM),
            $device->getLastIp(),
            $device->getRevokedAt()?->format(\DATE_ATOM),
            $device->getCreatedAt()?->format(\DATE_ATOM),
            $device->getTrust()->value,
            $device->isAllowPublicTiers(),
        );
    }

    public function webSession(WebSession $session, bool $current): WebSessionResource
    {
        $userAgent = UserAgentSummary::of($session->getUserAgent());

        return new WebSessionResource(
            (int) $session->getId(),
            $userAgent->browser,
            $userAgent->os,
            $session->getIp(),
            $session->getMethod()->value,
            $session->getCreatedAt()->format(\DATE_ATOM),
            $session->getLastSeenAt()->format(\DATE_ATOM),
            $current,
        );
    }
}
