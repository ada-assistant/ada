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
use App\Security\Sso\Oidc\OidcSettings;
use App\Security\Sso\SsoException;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Drives the flow against a double of an OIDC provider that signs real ID tokens, so that what is under test is the
 * verification (state, nonce, audience, issuer, signature, expiry, re-authentication), not a mock of it.
 */
final class OidcFlowTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.test';

    private JWK $key;
    private MockClock $clock;
    private Session $session;
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];
    private string $nonce = '';
    /** @var array<string, mixed> overrides of the ID token claims */
    private array $idTokenClaims = [];
    /** @var array<string, mixed> */
    private array $userInfo = [];
    private ?JWK $signingKey = null;
    private bool $unreachable = false;

    protected function setUp(): void
    {
        $this->key = JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1']);
        $this->signingKey = null;
        $this->clock = new MockClock('2026-12-08 12:00:00');
        $this->session = new Session(new MockArraySessionStorage());
        $this->requests = [];
        $this->idTokenClaims = [];
        $this->unreachable = false;
        $this->userInfo = ['sub' => 'user-1', 'email' => 'ada@example.test', 'email_verified' => true, 'given_name' => 'Ada', 'family_name' => 'Lovelace'];
    }

    public function testTheAuthorizationRequestCarriesPkceStateAndNonce(): void
    {
        $url = $this->start();

        self::assertStringStartsWith(self::ISSUER.'/authorize?', $url);
        $query = $this->query($url);
        self::assertSame('code', $query['response_type']);
        self::assertSame('ada', $query['client_id']);
        self::assertSame('https://ada.example.test/api/web/login/sso/test/callback', $query['redirect_uri']);
        self::assertSame('openid email profile', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertNotEmpty($query['code_challenge']);
        self::assertGreaterThanOrEqual(32, \strlen($query['state']));
        self::assertGreaterThanOrEqual(32, \strlen($query['nonce']));
        self::assertArrayNotHasKey('prompt', $query);
        self::assertArrayNotHasKey('max_age', $query);
    }

    public function testASignedAnswerGivesTheIdentity(): void
    {
        $query = $this->query($this->start());

        $identity = $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), false);

        self::assertSame('test', $identity->provider);
        self::assertSame('user-1', $identity->subject);
        self::assertSame('ada@example.test', $identity->email);
        self::assertTrue($identity->emailVerified);
        self::assertSame('Ada', $identity->firstName);
        self::assertSame('Lovelace', $identity->lastName);
        self::assertSame($this->clock->now()->getTimestamp() - 20, $identity->authTime);
        self::assertSame(['pwd', 'mfa'], $identity->methods);
    }

    public function testTheCodeIsExchangedWithTheSecretAndTheVerifier(): void
    {
        $query = $this->query($this->start());

        $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state'], 'the-code'), false);

        $token = $this->requestTo('/token');
        parse_str((string) $token['options']['body'], $body);
        self::assertSame('authorization_code', $body['grant_type']);
        self::assertSame('the-code', $body['code']);
        self::assertSame('https://ada.example.test/api/web/login/sso/test/callback', $body['redirect_uri']);
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $body['code_verifier'], true)), '+/', '-_'), '='),
            $query['code_challenge'],
        );
        self::assertSame('Basic '.base64_encode('ada:s3cret'), $this->header($token, 'authorization'));
    }

    public function testAReauthenticationAsksTheProviderForAFreshLogin(): void
    {
        $query = $this->query($this->start(reauth: true));

        self::assertSame('login', $query['prompt']);
        self::assertSame('300', $query['max_age']);
    }

    public function testAReauthenticationIsRefusedWhenTheProviderKeptAnOldLogin(): void
    {
        $query = $this->query($this->start(reauth: true));
        $this->idTokenClaims = ['auth_time' => $this->clock->now()->getTimestamp() - 3600];

        $this->assertRefused(SsoException::FAILED, $query['state'], reauth: true);
    }

    public function testAReauthenticationIsAcceptedWhenTheLoginIsFresh(): void
    {
        $query = $this->query($this->start(reauth: true));
        $this->idTokenClaims = ['auth_time' => $this->clock->now()->getTimestamp() - 10];

        $identity = $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), true);

        self::assertSame($this->clock->now()->getTimestamp() - 10, $identity->authTime);
    }

    public function testAnUnknownStateIsRefused(): void
    {
        $this->start();

        $this->assertRefused(SsoException::INVALID_STATE, 'not-the-state');
    }

    public function testACallbackCannotBePlayedTwice(): void
    {
        $query = $this->query($this->start());
        $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), false);

        $this->assertRefused(SsoException::INVALID_STATE, $query['state']);
    }

    public function testACallbackWithoutAnyAttemptIsRefused(): void
    {
        $this->assertRefused(SsoException::INVALID_STATE, 'whatever');
    }

    public function testTheProviderDenyingAccessIsReportedAsSuch(): void
    {
        $query = $this->query($this->start());

        try {
            $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state'], error: 'access_denied'), false);
            self::fail('The sign-in should have been refused.');
        } catch (SsoException $e) {
            self::assertSame(SsoException::DENIED, $e->errorCode());
        }
    }

    public function testAnIdTokenForAnotherNonceIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->idTokenClaims = ['nonce' => 'another-nonce'];

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testAnIdTokenForAnotherClientIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->idTokenClaims = ['aud' => 'someone-else'];

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testAnIdTokenFromAnotherIssuerIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->idTokenClaims = ['iss' => 'https://evil.example.test'];

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testAnExpiredIdTokenIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->idTokenClaims = ['exp' => $this->clock->now()->getTimestamp() - 600, 'iat' => $this->clock->now()->getTimestamp() - 1200];

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testAnIdTokenSignedByAnotherKeyIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->signingKey = JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1']);

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testUserInfoAboutAnotherSubjectIsRefused(): void
    {
        $query = $this->query($this->start());
        $this->userInfo['sub'] = 'user-2';

        $this->assertRefused(SsoException::FAILED, $query['state']);
    }

    public function testTheReasonOfAFailureIsLoggedForTheOperator(): void
    {
        $query = $this->query($this->start());
        $this->idTokenClaims['aud'] = 'someone-else';

        $this->assertRefused(SsoException::FAILED, $query['state']);

        self::assertCount(1, $this->logs);
        self::assertSame('test', $this->logs[0]['provider']);
        self::assertStringContainsString('Invalid ID token', $this->logs[0]['reason']);
    }

    public function testAnUnknownStateIsNotWorthALogLine(): void
    {
        $this->start();

        $this->assertRefused(SsoException::INVALID_STATE, 'forged');

        self::assertSame([], $this->logs);
    }

    public function testAnEmailThatIsNotVerifiedIsNotReportedVerified(): void
    {
        $query = $this->query($this->start());
        $this->userInfo['email_verified'] = 'maybe';

        $identity = $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), false);

        self::assertFalse($identity->emailVerified);
    }

    public function testTheNameFallsBackOnTheFullNameThenTheUsername(): void
    {
        $query = $this->query($this->start());
        $this->userInfo = ['sub' => 'user-1', 'name' => 'Grace Brewster Hopper'];
        $identity = $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), false);
        self::assertSame('Grace', $identity->firstName);
        self::assertSame('Brewster Hopper', $identity->lastName);

        $query = $this->query($this->start());
        $this->userInfo = ['sub' => 'user-1', 'preferred_username' => 'grace'];
        $identity = $this->flow()->authenticate($this->settings(), $this->returnRequest($query['state']), false);
        self::assertSame('grace', $identity->firstName);
        self::assertNull($identity->lastName);
    }

    public function testAProviderThatCannotBeReachedIsAFailureNotACrash(): void
    {
        $this->unreachable = true;

        $this->expectException(SsoException::class);
        $this->start();
    }

    public function testTheDiscoveryDocumentIsCached(): void
    {
        $this->start();
        $this->start();

        self::assertCount(1, array_filter($this->requests, static fn (array $r): bool => str_ends_with($r['url'], '/.well-known/openid-configuration')));
    }

    private function assertRefused(string $code, string $state, bool $reauth = false): void
    {
        try {
            $this->flow()->authenticate($this->settings(), $this->returnRequest($state), $reauth);
        } catch (SsoException $e) {
            self::assertSame($code, $e->errorCode(), $e->getMessage());

            return;
        }

        self::fail('The sign-in should have been refused.');
    }

    private function settings(): OidcSettings
    {
        return new OidcSettings('test', self::ISSUER, 'ada', 's3cret');
    }

    private function start(bool $reauth = false): string
    {
        $request = Request::create('/api/web/login/sso/test');
        $request->setSession($this->session);

        return $this->flow()->start($this->settings(), $request, $reauth)->getTargetUrl();
    }

    private function returnRequest(string $state, string $code = 'code', ?string $error = null): Request
    {
        $request = Request::create('/api/web/login/sso/test/callback', parameters: ['state' => $state] + (null === $error ? ['code' => $code] : ['error' => $error]));
        $request->setSession($this->session);

        return $request;
    }

    /**
     * @return array<string, string>
     */
    private function query(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $this->nonce = $query['nonce'];

        return $query;
    }

    private function flow(): OidcFlow
    {
        $client = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->answer($method, $url, $options));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext('', 'GET', 'ada.example.test', 'https'));

        return new OidcFlow($client, $client, $this->cache ??= new ArrayAdapter(), $this->clock, new AppUrl($router), $this->logger());
    }

    private function logger(): LoggerInterface
    {
        return new class(function (array $context): void {
            $this->logs[] = $context;
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)($context);
            }
        };
    }

    /** @var list<array<string, mixed>> */
    private array $logs = [];

    private ?ArrayAdapter $cache = null;

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
        if ($this->unreachable) {
            throw new TransportException('connection refused');
        }

        $now = $this->clock->now()->getTimestamp();

        return match (true) {
            str_ends_with($url, '/.well-known/openid-configuration') => $this->json([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'userinfo_endpoint' => self::ISSUER.'/userinfo',
                'jwks_uri' => self::ISSUER.'/jwks',
            ]),
            str_ends_with($url, '/jwks') => $this->json(['keys' => [$this->key->toPublic()->jsonSerialize()]]),
            str_ends_with($url, '/token') => $this->json([
                'token_type' => 'Bearer',
                'access_token' => 'access-token',
                'id_token' => $this->sign($this->idTokenClaims + [
                    'iss' => self::ISSUER,
                    'aud' => 'ada',
                    'sub' => 'user-1',
                    'iat' => $now - 20,
                    'exp' => $now + 300,
                    'nonce' => $this->nonce,
                    'auth_time' => $now - 20,
                    'amr' => ['pwd', 'mfa'],
                ]),
            ]),
            str_ends_with($url, '/userinfo') => $this->json($this->userInfo),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function sign(array $claims): string
    {
        $jws = (new JWSBuilder(new AlgorithmManager([new RS256()])))
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature($this->signingKey ?? $this->key, ['alg' => 'RS256', 'kid' => 'k1'])
            ->build();

        return (new CompactSerializer())->serialize($jws, 0);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @return array{method: string, url: string, options: array<string, mixed>}
     */
    private function requestTo(string $path): array
    {
        foreach ($this->requests as $request) {
            if (str_ends_with($request['url'], $path)) {
                return $request;
            }
        }

        self::fail('No request to '.$path.'.');
    }

    /**
     * @param array{method: string, url: string, options: array<string, mixed>} $request
     */
    private function header(array $request, string $name): ?string
    {
        foreach ($request['options']['headers'] ?? [] as $line) {
            if (str_starts_with(strtolower((string) $line), $name.':')) {
                return trim(substr((string) $line, \strlen($name) + 1));
            }
        }

        return null;
    }
}
