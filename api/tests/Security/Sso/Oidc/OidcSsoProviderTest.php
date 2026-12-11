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

use App\Http\AppUrl;
use App\Security\Sso\Oidc\OidcFlow;
use App\Security\Sso\Oidc\OidcSsoProvider;
use App\Security\Sso\Oidc\OidcSsoProviderFactory;
use App\Security\Sso\SsoProviderRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

final class OidcSsoProviderTest extends TestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];
    /** @var list<string> */
    private array $requestedUrls = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];
        $this->requestedUrls = [];
    }

    public function testItIsNamedAfterItsKeyInTheConfiguration(): void
    {
        $provider = $this->provider([]);

        self::assertSame('authelia', $provider->id());
        self::assertSame('lucide:shield-check', $provider->icon());
    }

    public function testTheLabelIsTheOperatorsOrDerivedFromTheId(): void
    {
        self::assertSame('Authelia', $this->provider([])->label());
        self::assertSame('Company sso', $this->provider([], 'company-sso')->label());
        self::assertSame('Authelia', $this->provider(['label' => '  '])->label());
        self::assertSame('Single sign-on', $this->provider(['label' => 'Single sign-on'])->label());
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('configurations')]
    public function testItIsOfferedOnlyWhenFullyConfigured(array $config, bool $expected): void
    {
        self::assertSame($expected, $this->provider($config)->isConfigured());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function configurations(): iterable
    {
        $full = ['issuer' => 'https://auth.example.com', 'client_id' => 'ada', 'client_secret' => 's3cret'];

        yield 'nothing' => [[], false];
        yield 'everything' => [$full, true];
        yield 'a trailing slash on the issuer' => [['issuer' => 'https://auth.example.com/'] + $full, true];
        yield 'no secret' => [['client_secret' => ''] + $full, false];
        yield 'no client id' => [['client_id' => ''] + $full, false];
        yield 'no issuer' => [['issuer' => ''] + $full, false];
        yield 'not an address' => [['issuer' => 'auth.example.com'] + $full, false];
        yield 'plain http is refused' => [['issuer' => 'http://auth.lan'] + $full, false];
        yield 'plain http is refused on a network the operator owns too' => [['issuer' => 'http://auth.lan', 'allow_private_network' => true] + $full, false];
        yield 'plain http on the machine itself' => [['issuer' => 'http://localhost:9091'] + $full, true];
    }

    public function testNewIdentitiesAreLinkedByEmailButNeverCreatedByDefault(): void
    {
        $policy = $this->provider([])->accountPolicy();

        self::assertTrue($policy->linkByEmail);
        self::assertFalse($policy->autoCreate);
    }

    public function testBothBehavioursCanBeSetByTheOperator(): void
    {
        $policy = $this->provider(['link_by_email' => false, 'auto_create' => true])->accountPolicy();

        self::assertFalse($policy->linkByEmail);
        self::assertTrue($policy->autoCreate);
    }

    public function testEveryDeclaredProviderIsOfferedOnceConfigured(): void
    {
        $full = ['issuer' => 'https://auth.example.com', 'client_id' => 'ada', 'client_secret' => 's3cret'];
        $registry = new SsoProviderRegistry([], $this->factory(['keycloak' => $full, 'authelia' => $full, 'pending' => []]));

        self::assertSame(['authelia', 'keycloak'], array_map(static fn ($p): string => $p->id(), $registry->configured()));
        self::assertNull($registry->get('pending'));
    }

    public function testStartingSendsTheBrowserToTheProviderWithItsOwnCallback(): void
    {
        $provider = $this->provider(['issuer' => 'https://auth.example.com/', 'client_id' => 'ada', 'client_secret' => 's3cret']);
        $request = Request::create('/api/web/login/sso/authelia');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $url = $provider->start($request, false)->getTargetUrl();

        self::assertStringStartsWith('https://auth.example.com/api/oidc/authorization?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('ada', $query['client_id']);
        self::assertSame('https://ada.example.test/api/web/login/sso/authelia/callback', $query['redirect_uri']);
        self::assertSame(['https://auth.example.com/.well-known/openid-configuration'], $this->requestedUrls);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function provider(array $settings, string $id = 'authelia'): OidcSsoProvider
    {
        return $this->factory([$id => $settings])->all()[0];
    }

    /**
     * @param array<string, array<string, mixed>> $sso
     */
    private function factory(array $sso): OidcSsoProviderFactory
    {
        $path = tempnam(sys_get_temp_dir(), 'ada_sso_cfg_').'.json';
        file_put_contents($path, json_encode(['sso' => array_map(static fn (array $settings): object => (object) $settings, $sso)], \JSON_THROW_ON_ERROR));
        $this->tmpFiles[] = $path;

        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;

            return new MockResponse(json_encode([
                'issuer' => 'https://auth.example.com',
                'authorization_endpoint' => 'https://auth.example.com/api/oidc/authorization',
                'token_endpoint' => 'https://auth.example.com/api/oidc/token',
                'userinfo_endpoint' => 'https://auth.example.com/api/oidc/userinfo',
                'jwks_uri' => 'https://auth.example.com/jwks.json',
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext('', 'GET', 'ada.example.test', 'https'));

        return new OidcSsoProviderFactory($path, new OidcFlow($client, $client, new ArrayAdapter(), new MockClock(), new AppUrl($router), new NullLogger()));
    }
}
