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

namespace App\Tests\Security\Sso\Oidc;

use App\Security\Sso\Oidc\OidcSsoProviderFactory;
use App\Security\Sso\SsoProviderRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class OidcSsoProviderKernelTest extends KernelTestCase
{
    public function testADeclaredProviderIsNotOfferedUntilItIsConfigured(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get(OidcSsoProviderFactory::class);
        self::assertInstanceOf(OidcSsoProviderFactory::class, $factory);
        $registry = self::getContainer()->get(SsoProviderRegistry::class);
        self::assertInstanceOf(SsoProviderRegistry::class, $registry);

        // config.test.json declares "authelia" with no issuer, client id or secret
        self::assertSame(['authelia'], array_map(static fn ($p): string => $p->id(), $factory->all()));
        self::assertNull($registry->get('authelia'));
        self::assertNotContains('authelia', array_map(static fn ($p): string => $p->id(), $registry->configured()));
    }
}
