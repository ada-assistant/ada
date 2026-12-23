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

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * `%env(ada:ADA_…)%`: a limit of the "advanced" section of the configuration, read from the database
 * the first time a service asks for it, never baked into the container. A variable set in the
 * real environment (or .env.local) wins, as it always did.
 *
 * A processor rather than an env-var loader on purpose: a loader is consulted for every variable
 * the environment lacks, which would open the database at each kernel boot.
 */
final class InstanceConfigEnvVarProcessor implements EnvVarProcessorInterface, ResetInterface
{
    public const string PREFIX = 'ada';

    /** @var array<string, string>|null */
    private ?array $vars = null;

    public function __construct(private readonly InstanceConfigStore $store)
    {
    }

    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        try {
            return (string) $getEnv($name);
        } catch (EnvNotFoundException) {
            // not in the environment: the usual case
        }

        return $this->vars()[$name] ?? throw new EnvNotFoundException(\sprintf('"%s" is not a setting of the instance configuration.', $name));
    }

    // the container keeps what it already resolved: this only spares a second read of the store
    public function reset(): void
    {
        $this->vars = null;
    }

    public static function getProvidedTypes(): array
    {
        return [self::PREFIX => 'string'];
    }

    /**
     * @return array<string, string>
     */
    private function vars(): array
    {
        if (null !== $this->vars) {
            return $this->vars;
        }

        try {
            return $this->vars = $this->store->current()->toEnvVars();
        } catch (\Throwable) {
            // no database yet, or a stored document a newer version refuses: the defaults keep the
            // console and the migrations working; the administration says what is wrong
            return $this->vars = AdaConfig::fromArray([])->toEnvVars();
        }
    }
}
