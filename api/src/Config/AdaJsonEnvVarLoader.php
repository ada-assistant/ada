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

namespace App\Config;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Feeds config.json into %env(...)% at runtime (not baked into the container) so secrets stay
 * out of var/cache; only consulted when a var is absent from the env, so .env.local still wins.
 */
final readonly class AdaJsonEnvVarLoader implements EnvVarLoaderInterface
{
    public function __construct(
        #[Autowire('%ada.config_file%')]
        private string $configFile,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function loadEnvVars(): array
    {
        return AdaConfig::fromFile($this->configFile)->toEnvVars();
    }
}
