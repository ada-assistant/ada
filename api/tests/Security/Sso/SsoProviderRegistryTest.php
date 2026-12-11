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

namespace App\Tests\Security\Sso;

use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoIdentity;
use App\Security\Sso\SsoProviderInterface;
use App\Security\Sso\SsoProviderRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

final class SsoProviderRegistryTest extends TestCase
{
    public function testOnlyConfiguredProvidersAreListedInIdOrder(): void
    {
        $registry = new SsoProviderRegistry([self::provider('zeta'), self::provider('off', false), self::provider('alpha')]);

        self::assertSame(['alpha', 'zeta'], array_map(static fn (SsoProviderInterface $p): string => $p->id(), $registry->configured()));
    }

    public function testAProviderIsFoundByIdOnlyWhenConfigured(): void
    {
        $registry = new SsoProviderRegistry([self::provider('on'), self::provider('off', false)]);

        self::assertSame('on', $registry->get('on')?->id());
        self::assertNull($registry->get('off'));
        self::assertNull($registry->get('unknown'));
    }

    public function testAnInvalidIdIsRefused(): void
    {
        $registry = new SsoProviderRegistry([self::provider('Bad/Id')]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('invalid id');
        $registry->configured();
    }

    public function testTwoProvidersCannotShareAnId(): void
    {
        $registry = new SsoProviderRegistry([self::provider('same'), self::provider('same')]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declared by both');
        $registry->get('same');
    }

    private static function provider(string $id, bool $configured = true): SsoProviderInterface
    {
        return new readonly class($id, $configured) implements SsoProviderInterface {
            public function __construct(private string $id, private bool $configured)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return $this->id;
            }

            public function icon(): string
            {
                return 'lucide:key-round';
            }

            public function isConfigured(): bool
            {
                return $this->configured;
            }

            public function accountPolicy(): SsoAccountPolicy
            {
                return new SsoAccountPolicy();
            }

            public function start(Request $request, bool $reauth): RedirectResponse
            {
                return new RedirectResponse('/');
            }

            public function authenticate(Request $request, bool $reauth): SsoIdentity
            {
                return new SsoIdentity($this->id, 'sub');
            }
        };
    }
}
