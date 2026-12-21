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

namespace App\Channel;

use App\Config\InstanceConfigStore;
use App\Enum\PrivacyLevel;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The "channels" section of the configuration, read at runtime (like OidcSsoProviderFactory), so a bot
 * token never lands in var/cache.
 */
class ChannelSettingsProvider implements ResetInterface
{
    /** @var array<string, ChannelSettings>|null */
    private ?array $settings = null;

    public function __construct(
        private readonly InstanceConfigStore $config,
    ) {
    }

    public function for(string $name): ?ChannelSettings
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * @return array<string, ChannelSettings>
     */
    public function all(): array
    {
        if (null !== $this->settings) {
            return $this->settings;
        }

        $this->settings = [];
        foreach ($this->config->current()->channels() as $name => $entry) {
            $this->settings[$name] = new ChannelSettings($name, PrivacyLevel::fromConfig($entry['privacy']), $entry['options']);
        }

        return $this->settings;
    }

    public function reset(): void
    {
        $this->settings = null;
    }
}
