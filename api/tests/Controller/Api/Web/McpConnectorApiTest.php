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

namespace App\Tests\Controller\Api\Web;

use App\Entity\McpConnector;
use App\Enum\McpAuthMode as AuthMode;
use App\Enum\McpOAuthClientMode;
use App\Enum\PolicyDecision;
use App\Factory\McpConnectorFactory;
use App\Factory\UserFactory;
use App\Http\SourceFetchException;
use App\Mcp\McpConnection;
use App\Mcp\McpConnectionFactory;
use App\Mcp\McpProbe;
use App\Mcp\McpSnapshotRefresher;
use App\Mcp\OAuth\OAuthAuthorizer;
use App\Mcp\OAuth\OAuthException;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Schema\Tool as SdkTool;
use Mcp\Schema\ToolAnnotations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\save;

#[ResetDatabase]
final class McpConnectorApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/connectors');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListNeverCarriesASecret(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        McpConnectorFactory::createOne([
            'owner' => $user,
            'label' => 'Cookbook',
            'url' => 'https://mcp.example.test/mcp?key=url-secret',
        ]);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'label' => 'Keyed', 'slug' => 'keyed']);
        $connector->setHeaders(['X-Api-Key' => 'header-secret'])->setTokens('access-secret', 'refresh-secret', null)->setOauthClientSecret('client-secret');
        save($connector);
        McpConnectorFactory::createOne(['label' => 'Not mine']);

        $data = $this->api($client, 'GET', '/api/web/connectors');
        $body = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertSame(['Cookbook', 'Keyed'], array_column($data['connectors'], 'label'));
        self::assertSame('mcp.example.test', $data['connectors'][0]['url_host']);
        self::assertSame(['X-Api-Key'], $data['connectors'][1]['header_names']);
        foreach (['url-secret', 'header-secret', 'access-secret', 'refresh-secret', 'client-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
    }

    public function testAConnectorWithNoAuthenticationIsCreatedOnceItAnswersADiscovery(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->serverExposes([$this->tool('ask', true), $this->tool('write', false)]);

        $data = $this->api($client, 'POST', '/api/web/connectors', $this->payload(['headers' => ['X-Api-Key' => 'k']]));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('cookbook-app', $data['slug']);
        self::assertSame('ok', $data['sync']['status']);
        self::assertSame(2, $data['sync']['item_count']);
        $connector = self::getContainer()->get(EntityManagerInterface::class)->find(McpConnector::class, $data['id']);
        self::assertSame('https://cookbook.example.test/_mcp', $connector->getUrl());
        self::assertSame(['X-Api-Key' => 'k'], $connector->getHeaders());
        self::assertSame(['ask', 'write'], array_column($connector->getToolsSnapshot() ?? [], 'name'));
    }

    public function testAnOauthNowConnectorWaitsForTheSignInBeforeAnyDiscovery(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->serverFails('must not be contacted');

        $data = $this->api($client, 'POST', '/api/web/connectors', $this->payload(['auth_mode' => 'oauth_now']));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('disconnected', $data['connection']);
        self::assertSame('unknown', $data['sync']['status']);
    }

    public function testASecondConnectorWithTheSameNameGetsAnotherSlug(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->serverExposes([$this->tool('ask', true)]);

        $first = $this->api($client, 'POST', '/api/web/connectors', $this->payload(['label' => 'Cookbook']));
        $second = $this->api($client, 'POST', '/api/web/connectors', $this->payload(['label' => 'Cookbook']));

        self::assertSame('cookbook', $first['slug']);
        self::assertSame('cookbook-2', $second['slug']);
    }

    public function testAnUnreachableServerIsRefusedAndNothingIsSaved(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->serverFails('connection refused');

        $data = $this->api($client, 'POST', '/api/web/connectors', $this->payload());

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['url'], array_column($data['violations'], 'propertyPath'));
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(McpConnector::class)->count([]));
    }

    /**
     * @param array<string, mixed> $override
     * @param list<string>         $paths
     */
    #[DataProvider('invalidPayloads')]
    public function testValidation(array $override, array $paths): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/connectors', $override + $this->payload());

        self::assertResponseStatusCodeSame(422);
        self::assertSame($paths, array_column($data['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'missing url' => [['url' => null], ['url']];
        yield 'not a url' => [['url' => 'ftp://nope'], ['url']];
        yield 'blank label' => [['label' => ' '], ['label']];
        yield 'unknown auth mode' => [['auth_mode' => 'yolo'], ['authMode']];
        yield 'too many headers' => [['headers' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4', 'E' => '5']], ['headers']];
        yield 'reserved header' => [['headers' => ['Content-Type' => 'text/plain']], ['headers']];
        yield 'invalid header name' => [['headers' => ['Bad Name' => 'x']], ['headers']];
        yield 'an empty header with nothing stored' => [['headers' => ['X-Api-Key' => '']], ['headers']];
    }

    public function testAnUpdateKeepsTheStoredSecretsAndFreezesTheSlug(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'slug' => 'cookbook', 'url' => 'https://mcp.example.test/keep']);
        $connector->setHeaders(['X-Api-Key' => 'keep-me'])->setToolsSnapshot([]);
        save($connector);

        $data = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId(), ['label' => 'Renamed', 'headers' => ['X-Api-Key' => ''], 'privacy' => 'public']);

        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $data['label']);
        self::assertSame('cookbook', $data['slug']);
        self::assertSame('public', $data['privacy']);
        self::assertSame('https://mcp.example.test/keep', $connector->getUrl());
        self::assertSame(['X-Api-Key' => 'keep-me'], $connector->getHeaders());
    }

    public function testChangingTheAddressSignsTheConnectorOutAndReadsTheNewServer(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'url' => 'https://old.example.test/mcp']);
        $connector->setAuthMode(AuthMode::OAUTH_ON_DEMAND)->setTokens('old-token', 'r', null);
        save($connector);
        $this->serverExposes([$this->tool('ask', true)]);

        $data = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId(), ['label' => 'Moved', 'url' => 'https://new.example.test/mcp', 'auth_mode' => 'oauth_on_demand']);

        self::assertResponseIsSuccessful();
        self::assertSame('disconnected', $data['connection']);
        self::assertNull($connector->getAccessToken());
        self::assertSame(['ask'], array_column($connector->getToolsSnapshot() ?? [], 'name'));
    }

    public function testARejectedNewAddressDoesNotMarkTheStoredConnectorAsFailing(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'url' => 'https://old.example.test/mcp']);
        $this->serverFails('connection refused');

        $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId(), ['label' => 'x', 'url' => 'https://bad.example.test/mcp']);

        self::assertResponseStatusCodeSame(422);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->find(McpConnector::class, $connector->getId());
        self::assertSame('https://old.example.test/mcp', $stored->getUrl());
        self::assertNull($stored->getLastError());
    }

    public function testRefreshRewritesTheSnapshotAndKeepsThePermissions(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $this->serverExposes([$this->tool('ask', true), $this->tool('write', false)]);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/refresh');

        self::assertResponseIsSuccessful();
        self::assertSame(['ask', 'write'], array_column($data['tools'], 'name'));
        self::assertSame(['allow', 'ask_user'], array_column($data['tools'], 'permission'));
        self::assertSame([true, false], array_column($data['tools'], 'read_only'));
        self::assertSame('Ask about cooking.', $data['instructions']);
    }

    public function testAFailedRefreshIsExplainedAndRecorded(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willThrowException(\App\Mcp\Exception\McpException::connectFailed($connector, new \App\Mcp\Http\McpHttpException('x', true)));
        self::getContainer()->set(McpConnectionFactory::class, $factory);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/refresh');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('refresh_failed', $data['code']);
        self::assertSame('auth_required', $data['detail']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertSame('auth_required', $em->find(McpConnector::class, $connector->getId())->getLastError());
    }

    public function testPermissionsAreSavedPerToolAndPerGroup(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $connector->setToolsSnapshot([
            ['name' => 'search', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => true],
            ['name' => 'add', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => false],
        ]);
        save($connector);

        $data = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId().'/permissions', ['tools' => ['add' => 'deny'], 'read_only_default' => 'ask_user']);

        self::assertResponseIsSuccessful();
        self::assertSame(['ask_user', 'deny'], array_column($data['tools'], 'permission'));
        self::assertSame('ask_user', $data['read_only_default']);
        self::assertSame('ask_user', $data['write_default']);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('looseningPermissions')]
    public function testAskingLessOftenNeedsARecentSignIn(array $body): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $connector->setToolsSnapshot([['name' => 'add', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => false]]);
        $connector->setToolPermissions(['add' => PolicyDecision::DENY]);
        save($connector);

        $problem = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId().'/permissions', $body);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function looseningPermissions(): iterable
    {
        yield 'a tool allowed' => [['tools' => ['add' => 'allow']]];
        yield 'a denied tool asked for' => [['tools' => ['add' => 'ask_user']]];
        yield 'the write default allowed' => [['write_default' => 'allow']];
    }

    public function testAskingLessOftenWorksAfterAnInteractiveLogin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $connector->setToolsSnapshot([['name' => 'add', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => false]]);
        save($connector);

        $data = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId().'/permissions', ['tools' => ['add' => 'allow'], 'write_default' => 'allow']);

        self::assertResponseIsSuccessful();
        self::assertSame(['allow'], array_column($data['tools'], 'permission'));
        self::assertSame('allow', $data['write_default']);
    }

    public function testOpeningAConnectorToTheTerminalNeedsARecentSignIn(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);

        $problem = $this->api($client, 'PATCH', '/api/web/connectors/'.$connector->getId().'/settings', ['allow_terminal' => true]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertFalse($connector->isAllowTerminal());
    }

    public function testAConnectorIsOpenedToTheTerminalAfterAnInteractiveLogin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        self::assertFalse($this->api($client, 'GET', '/api/web/connectors/'.$connector->getId())['connector']['allow_terminal']);

        $data = $this->api($client, 'PATCH', '/api/web/connectors/'.$connector->getId().'/settings', ['allow_terminal' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($data['allow_terminal']);
    }

    public function testClosingAConnectorToTheTerminalNeedsNoRecentSignIn(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $connector->setAllowTerminal(true);
        save($connector);

        $data = $this->api($client, 'PATCH', '/api/web/connectors/'.$connector->getId().'/settings', ['allow_terminal' => false]);

        self::assertResponseIsSuccessful();
        self::assertFalse($data['allow_terminal']);
    }

    public function testTheTerminalSettingOfAnotherAccountsConnectorIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $connector = McpConnectorFactory::createOne(['owner' => UserFactory::createOne()]);

        $this->api($client, 'PATCH', '/api/web/connectors/'.$connector->getId().'/settings', ['allow_terminal' => false]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidPermissions')]
    public function testInvalidPermissionsAreRefused(array $body): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $connector->setToolsSnapshot([['name' => 'search', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => true]]);
        save($connector);

        $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId().'/permissions', $body);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPermissions(): iterable
    {
        yield 'unknown decision' => [['tools' => ['search' => 'maybe']]];
        yield 'unknown tool' => [['tools' => ['ghost' => 'allow']]];
        yield 'unknown default' => [['write_default' => 'yolo']];
    }

    public function testProbeReportsWhatTheEndpointAsksFor(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $probe = $this->createStub(McpProbe::class);
        $probe->method('detect')->willReturn(['auth' => 'oauth', 'registration' => null]);
        self::getContainer()->set(McpProbe::class, $probe);

        $data = $this->api($client, 'POST', '/api/web/connectors/probe', ['url' => 'https://cookbook.example.test/_mcp']);

        self::assertResponseIsSuccessful();
        self::assertSame(['auth' => 'oauth', 'registration' => null], $data);
    }

    public function testProbeExplainsAnUnreachableEndpoint(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $probe = $this->createStub(McpProbe::class);
        $probe->method('detect')->willThrowException(new SourceFetchException('down', 'unreachable'));
        self::getContainer()->set(McpProbe::class, $probe);

        $data = $this->api($client, 'POST', '/api/web/connectors/probe', ['url' => 'https://cookbook.example.test/_mcp']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('probe_failed', $data['code']);
        self::assertSame('unreachable', $data['detail']);
    }

    public function testAConnectorIsDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $id = McpConnectorFactory::createOne(['owner' => $user])->getId();

        $this->api($client, 'DELETE', '/api/web/connectors/'.$id);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(McpConnector::class, $id));
    }

    public function testAuthorizeHandsBackTheAuthorizationUrl(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW]);
        $authorizer = $this->createMock(OAuthAuthorizer::class);
        $authorizer->expects(self::once())->method('begin')->with(self::anything(), self::anything(), '/chat/abc')->willReturn('https://auth.test/authorize?state=s');
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/authorize', ['return_to' => '/chat/abc']);

        self::assertResponseIsSuccessful();
        self::assertSame(['authorization_url' => 'https://auth.test/authorize?state=s'], $data);
    }

    public function testAuthorizeExplainsWhyAServerCannotBeSignedInTo(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW]);
        $authorizer = $this->createStub(OAuthAuthorizer::class);
        $authorizer->method('begin')->willThrowException(new OAuthException('oauth_registration_unavailable', 'no registration endpoint'));
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/authorize', []);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('oauth_registration_unavailable', $data['code']);
    }

    public function testAuthorizeIsRefusedForAConnectorWithoutOauth(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::NONE]);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/authorize', []);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('oauth_not_enabled', $data['code']);
    }

    #[DataProvider('unsafeReturnTargets')]
    public function testAuthorizeOnlyReturnsToAnInAppPath(string $target): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW]);

        $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/authorize', ['return_to' => $target]);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeReturnTargets(): iterable
    {
        yield 'another host' => ['https://evil.test/'];
        yield 'a tab a browser would drop' => ["/\t/evil.test"];
        yield 'protocol relative' => ['//evil.test/'];
        yield 'backslash' => ['/\\evil.test'];
    }

    public function testAnotherUsersConnectorCannotBeAuthorized(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $connector = McpConnectorFactory::createOne();

        $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/authorize', []);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheCallbackStoresNothingItselfAndLandsOnTheConnectorPage(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW]);
        $authorizer = $this->createStub(OAuthAuthorizer::class);
        $authorizer->method('complete')->willReturn(['connector' => $connector, 'return_to' => null]);
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);
        $refresher = $this->createMock(McpSnapshotRefresher::class);
        $refresher->expects(self::once())->method('refresh')->willReturn(3);
        self::getContainer()->set(McpSnapshotRefresher::class, $refresher);

        $client->request('GET', '/api/web/connectors/oauth/callback?code=c&state=s');

        self::assertResponseRedirects('/settings/connectors/'.$connector->getId().'?connected=1');
    }

    public function testTheCallbackLandsWhereTheAuthorizationWasStartedFrom(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $authorizer = $this->createStub(OAuthAuthorizer::class);
        $authorizer->method('complete')->willReturn(['connector' => $connector, 'return_to' => '/chat/abc']);
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);
        $refresher = $this->createStub(McpSnapshotRefresher::class);
        $refresher->method('refresh')->willThrowException(new \App\Mcp\Exception\McpException('down'));
        self::getContainer()->set(McpSnapshotRefresher::class, $refresher);

        $client->request('GET', '/api/web/connectors/oauth/callback?code=c&state=s');

        // the sign-in worked even though the first read did not: that is shown on the connector
        self::assertResponseRedirects('/chat/abc?connected=1');
    }

    public function testTheCallbackReportsAnInvalidState(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $authorizer = $this->createStub(OAuthAuthorizer::class);
        $authorizer->method('complete')->willThrowException(new OAuthException('oauth_invalid_state'));
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);

        $client->request('GET', '/api/web/connectors/oauth/callback?code=c&state=forged');

        self::assertResponseRedirects('/settings/connectors?oauth_error=oauth_invalid_state');
    }

    public function testTheCallbackReportsADeclinedAuthorization(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user]);
        $authorizer = $this->createStub(OAuthAuthorizer::class);
        $authorizer->method('abort')->willReturn($connector);
        self::getContainer()->set(OAuthAuthorizer::class, $authorizer);

        $client->request('GET', '/api/web/connectors/oauth/callback?error=access_denied&state=s');

        self::assertResponseRedirects('/settings/connectors/'.$connector->getId().'?oauth_error=access_denied');
    }

    public function testTheCallbackSendsASignedOutBrowserToTheLoginPageNotAJson401(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/web/connectors/oauth/callback?code=c&state=s');

        self::assertResponseRedirects('/login?redirect=%2Fsettings%2Fconnectors');
    }

    public function testDisconnectForgetsTheTokensAndTheRegisteredClient(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW, 'oauthClientMode' => McpOAuthClientMode::DYNAMIC, 'oauthClientId' => 'dyn-1']);
        $connector->setTokens('at', 'rt', null);
        save($connector);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/disconnect', []);

        self::assertResponseIsSuccessful();
        self::assertSame('disconnected', $data['connection']);
        self::assertNull($data['oauth_client_id']);
        self::assertFalse($connector->isConnected());
    }

    public function testAManualClientSurvivesADisconnect(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'authMode' => AuthMode::OAUTH_NOW, 'oauthClientMode' => McpOAuthClientMode::MANUAL, 'oauthClientId' => 'mine']);
        $connector->setTokens('at', 'rt', null);
        save($connector);

        $data = $this->api($client, 'POST', '/api/web/connectors/'.$connector->getId().'/disconnect', []);

        self::assertSame('mine', $data['oauth_client_id']);
    }

    public function testAnUpdateKeepsARegisteredClientAndTheTokens(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'url' => 'https://mcp.example.test/mcp', 'authMode' => AuthMode::OAUTH_NOW, 'oauthClientMode' => McpOAuthClientMode::DYNAMIC, 'oauthClientId' => 'dyn-1']);
        $connector->setTokens('at', 'rt', null);
        save($connector);

        $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId(), ['label' => 'Renamed', 'auth_mode' => 'oauth_now', 'privacy' => 'public']);

        self::assertResponseIsSuccessful();
        self::assertSame('dyn-1', $connector->getOauthClientId());
        self::assertSame('at', $connector->getAccessToken());
    }

    public function testChangingToAManualClientAsksForItsId(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $connector = McpConnectorFactory::createOne(['owner' => $user, 'url' => 'https://mcp.example.test/mcp', 'authMode' => AuthMode::OAUTH_NOW, 'oauthClientMode' => McpOAuthClientMode::DYNAMIC, 'oauthClientId' => 'dyn-1']);

        $data = $this->api($client, 'PUT', '/api/web/connectors/'.$connector->getId(), ['label' => 'x', 'auth_mode' => 'oauth_now', 'oauth_client_mode' => 'manual', 'oauth_client_id' => 'mine', 'oauth_client_secret' => 's3']);

        self::assertResponseIsSuccessful();
        self::assertSame('manual', $data['oauth_client_mode']);
        self::assertSame('mine', $data['oauth_client_id']);
        self::assertSame('s3', $connector->getOauthClientSecret());
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersConnectorIsForbidden(string $method, string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $connector = McpConnectorFactory::createOne();

        $this->api($client, $method, '/api/web/connectors/'.$connector->getId().$suffix, 'GET' === $method || 'DELETE' === $method ? null : ['label' => 'x']);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'show' => ['GET', ''];
        yield 'update' => ['PUT', ''];
        yield 'delete' => ['DELETE', ''];
        yield 'refresh' => ['POST', '/refresh'];
        yield 'permissions' => ['PUT', '/permissions'];
        yield 'disconnect' => ['POST', '/disconnect'];
    }

    /**
     * @param list<SdkTool> $tools
     */
    private function serverExposes(array $tools): void
    {
        $connection = $this->createStub(McpConnection::class);
        $connection->method('instructions')->willReturn('Ask about cooking.');
        $connection->method('tools')->willReturn($tools);

        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willReturn($connection);
        self::getContainer()->set(McpConnectionFactory::class, $factory);
    }

    private function serverFails(string $reason): void
    {
        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willThrowException(new \RuntimeException($reason));
        self::getContainer()->set(McpConnectionFactory::class, $factory);
    }

    private function tool(string $name, bool $readOnly): SdkTool
    {
        return new SdkTool($name, null, ['type' => 'object', 'properties' => [], 'required' => null], 'A tool.', new ToolAnnotations(readOnlyHint: $readOnly));
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return $override + [
            'label' => 'Cookbook app',
            'url' => 'https://cookbook.example.test/_mcp',
            'auth_mode' => 'none',
        ];
    }
}
