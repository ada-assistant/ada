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

namespace App\Security\Sso\Oidc;

use App\Config\AdaConfig;
use App\Security\Sso\SsoAccountPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Builds the providers of the "sso" section of config.json. Read at runtime (like AdaJsonEnvVarLoader) so a
 * client secret never lands in var/cache.
 */
final class OidcSsoProviderFactory implements ResetInterface
{
    /** @var list<OidcSsoProvider>|null */
    private ?array $providers = null;

    public function __construct(
        #[Autowire('%ada.config_file%')]
        private readonly string $configFile,
        private readonly OidcFlow $oidc,
    ) {
    }

    /**
     * @return list<OidcSsoProvider>
     */
    public function all(): array
    {
        if (null !== $this->providers) {
            return $this->providers;
        }

        $this->providers = [];
        foreach (AdaConfig::fromFile($this->configFile)->ssoProviders() as $id => $provider) {
            $this->providers[] = new OidcSsoProvider(
                $provider['label'],
                new OidcSettings($id, $provider['issuer'], $provider['client_id'], $provider['client_secret'], allowPrivateNetwork: $provider['allow_private_network']),
                new SsoAccountPolicy(linkByEmail: $provider['link_by_email'], autoCreate: $provider['auto_create']),
                $this->oidc,
            );
        }

        return $this->providers;
    }

    public function reset(): void
    {
        $this->providers = null;
    }
}
