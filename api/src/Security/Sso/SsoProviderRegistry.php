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

namespace App\Security\Sso;

use App\Security\Sso\Oidc\OidcSsoProviderFactory;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class SsoProviderRegistry
{
    private const string ID_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    /**
     * @param iterable<SsoProviderInterface> $all providers that are services of their own
     */
    public function __construct(
        #[AutowireIterator('app.sso_provider')]
        private iterable $all,
        private ?OidcSsoProviderFactory $oidcProviders = null,
    ) {
    }

    /**
     * @return list<SsoProviderInterface> the providers an operator set up, in a stable order
     */
    public function configured(): array
    {
        $configured = array_values(array_filter($this->index(), static fn (SsoProviderInterface $p): bool => $p->isConfigured()));
        usort($configured, static fn (SsoProviderInterface $a, SsoProviderInterface $b): int => $a->id() <=> $b->id());

        return $configured;
    }

    public function get(string $id): ?SsoProviderInterface
    {
        $provider = $this->index()[$id] ?? null;

        return null !== $provider && $provider->isConfigured() ? $provider : null;
    }

    /**
     * @return array<string, SsoProviderInterface>
     */
    private function index(): array
    {
        $providers = [];
        foreach ([...$this->all, ...$this->oidcProviders?->all() ?? []] as $provider) {
            $id = $provider->id();
            if (1 !== preg_match(self::ID_PATTERN, $id)) {
                throw new \LogicException(\sprintf('The SSO provider "%s" has an invalid id "%s": use lowercase letters, digits and hyphens.', $provider::class, $id));
            }
            if (isset($providers[$id])) {
                throw new \LogicException(\sprintf('The SSO provider id "%s" is declared by both "%s" and "%s".', $id, $providers[$id]::class, $provider::class));
            }
            $providers[$id] = $provider;
        }

        return $providers;
    }
}
