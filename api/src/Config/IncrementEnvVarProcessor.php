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

/**
 * `%env(increment:…)%`: a whole number plus one, for a limit a vendor service enforces one step
 * before the application has had its say.
 */
final class IncrementEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): int
    {
        return (int) $getEnv($name) + 1;
    }

    public static function getProvidedTypes(): array
    {
        return ['increment' => 'int'];
    }
}
