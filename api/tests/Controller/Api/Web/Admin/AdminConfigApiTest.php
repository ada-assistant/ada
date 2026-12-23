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

namespace App\Tests\Controller\Api\Web\Admin;

use App\Config\InstanceConfigStore;
use App\Config\PlatformProbe;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Tests\Audit\AuditTestTrait;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Double\StaticConfigStore;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The suite's "never configured" state is config.test.json (FixtureConfigStore): revision 0, three
 * tiers on two providers. The first save writes the row, and the real path runs from there.
 */
#[ResetDatabase]
final class AdminConfigApiTest extends WebTestCase
{
    use AuditTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testOnlyAnAdministratorReadsTheConfiguration(): void
    {
        $this->api($this->client, 'GET', '/api/web/admin/config');
        self::assertResponseStatusCodeSame(401);

        UserFactory::createOne(['email' => 'user@example.com']);
        $this->signIn('user@example.com');
        $this->api($this->client, 'GET', '/api/web/admin/config');
        self::assertResponseStatusCodeSame(403);
        $this->api($this->client, 'PUT', '/api/web/admin/config/web_search', ['revision' => 0, 'value' => ['api_key' => 'stolen']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSavingNeedsFreshCredentials(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]));

        $this->api($this->client, 'GET', '/api/web/admin/config');
        self::assertResponseIsSuccessful();

        $problem = $this->api($this->client, 'PUT', '/api/web/admin/config/web_search', ['revision' => 0, 'value' => ['api_key' => 'k']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    public function testASecretIsWrittenKeptAndNeverReadBack(): void
    {
        $this->signInAsAdmin();

        $config = $this->api($this->client, 'GET', '/api/web/admin/config');
        self::assertSame(0, $config['revision']);
        self::assertSame(['fast', 'medium', 'private'], array_column($config['report']['tiers'], 'name'));
        self::assertContains('fake', $config['report']['known_channels']);
        self::assertContains('web_fetch', $config['report']['known_tools']);
        self::assertNotContains('reasoning', $config['report']['known_tools']);

        $saved = $this->api($this->client, 'PUT', '/api/web/admin/config/platforms', ['revision' => 0, 'value' => [
            'mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => 'sk-very-secret'],
            'tiny' => ['base_url' => 'http://127.0.0.1:9'],
        ]]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $saved['revision']);
        self::assertSame(['platforms.mistral.api_key'], $saved['secrets']);
        self::assertSame(['base_url' => 'https://api.mistral.ai'], $saved['document']['platforms']['mistral']);
        self::assertStringNotContainsString('sk-very-secret', (string) $this->client->getResponse()->getContent());

        // the address changes, the key is left out: it is kept
        $again = $this->api($this->client, 'PUT', '/api/web/admin/config/platforms', ['revision' => 1, 'value' => [
            'mistral' => ['base_url' => 'https://api.mistral.ai/eu', 'api_key' => ''],
            'tiny' => ['base_url' => 'http://127.0.0.1:9'],
        ]]);
        self::assertSame(['platforms.mistral.api_key'], $again['secrets']);
        self::assertStringNotContainsString('sk-very-secret', (string) $this->client->getResponse()->getContent());

        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT document, revision, updated_by_id FROM instance_config');
        self::assertSame(2, (int) $row['revision']);
        self::assertStringStartsWith('v1:', $row['document']);
        self::assertStringNotContainsString('sk-very-secret', $row['document']);
        self::assertNotNull($row['updated_by_id']);

        // on another host it would be sent there: it has to be typed again
        $problem = $this->api($this->client, 'PUT', '/api/web/admin/config/platforms', ['revision' => 2, 'value' => [
            'mistral' => ['base_url' => 'https://elsewhere.example', 'api_key' => ''],
            'tiny' => ['base_url' => 'http://127.0.0.1:9'],
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_config', $problem['code']);
        self::assertStringContainsString('"platforms.mistral.api_key" has to be typed again', $problem['detail']);
        self::assertSame(2, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT revision FROM instance_config'));

        // and it is what the next request runs on
        self::assertStringNotContainsString('sk-very-secret', json_encode($this->api($this->client, 'GET', '/api/web/admin/config'), \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('sk-very-secret', (string) $this->client->getResponse()->getContent());
    }

    public function testASaveTakesEffectOnTheNextRequestAndTellsTheWorkers(): void
    {
        $this->signInAsAdmin();

        $this->api($this->client, 'PUT', '/api/web/admin/config/agents', ['revision' => 0, 'value' => [
            'brand-new' => ['model' => 'large', 'label' => 'Brand new'],
            // the sub-task tier of the configuration: removing it is refused, like any dangling reference
            'fast' => ['model' => 'small', 'label' => 'Fast', 'default' => true],
        ]]);
        self::assertResponseIsSuccessful();

        // no cache:clear, no restart: the pickers of the very next request know the new tiers
        $tiers = $this->api($this->client, 'GET', '/api/web/tiers');
        self::assertSame(['brand-new', 'fast'], array_column($tiers['tiers'], 'name'));

        $signal = self::getContainer()->get('cache.messenger.restart_workers_signal')->getItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY);
        self::assertTrue($signal->isHit());
    }

    public function testAnInvalidSectionIsRefusedWithWhatIsWrongAndNothingIsSaved(): void
    {
        $this->signInAsAdmin();

        // "small" is still the model of a tier: its provider cannot go
        $problem = $this->api($this->client, 'PUT', '/api/web/admin/config/platforms', ['revision' => 0, 'value' => [
            'tiny' => ['base_url' => 'http://127.0.0.1:9'],
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_config', $problem['code']);
        self::assertStringContainsString('mistral', $problem['detail']);
        self::assertStringNotContainsString('Ada config:', $problem['detail']);
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM instance_config'));

        $this->api($this->client, 'PUT', '/api/web/admin/config/advanced', ['revision' => 0, 'value' => ['max_tool_calls' => 'many']]);
        self::assertResponseStatusCodeSame(422);

        $this->api($this->client, 'PUT', '/api/web/admin/config/secrets', ['revision' => 0, 'value' => []]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTwoAdministratorsCannotOverwriteEachOther(): void
    {
        $this->signInAsAdmin();
        $this->api($this->client, 'PUT', '/api/web/admin/config/web_search', ['revision' => 0, 'value' => ['api_key' => 'first']]);
        self::assertResponseIsSuccessful();

        $problem = $this->api($this->client, 'PUT', '/api/web/admin/config/web_search', ['revision' => 0, 'value' => ['api_key' => 'second']]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('config_conflict', $problem['code']);
    }

    public function testAProviderMovedToAnotherIssuerLeavesItsIdentitiesWithTheOneTheyWereMadeUnder(): void
    {
        $this->signInAsAdmin();
        $provider = ['issuer' => 'https://idp.test', 'client_id' => 'ada', 'client_secret' => 's3cret'];
        $this->api($this->client, 'PUT', '/api/web/admin/config/sso', ['revision' => 0, 'value' => ['corp' => $provider, 'other' => ['issuer' => 'https://other.test'] + $provider]]);
        self::assertResponseIsSuccessful();

        $connection = self::getContainer()->get(Connection::class);
        $owner = UserFactory::createOne()->getId();
        foreach (['corp', 'other'] as $id) {
            $connection->insert('user_identity', ['user_id' => $owner, 'provider' => $id, 'subject' => 'sub-1', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }

        // "corp" answers for another issuer, "other" goes away
        $this->api($this->client, 'PUT', '/api/web/admin/config/sso', ['revision' => 1, 'value' => ['corp' => ['issuer' => 'https://evil.test'] + $provider]]);
        self::assertResponseIsSuccessful();

        self::assertSame(
            ['corp' => 'https://idp.test', 'other' => 'https://other.test'],
            $connection->fetchAllKeyValue('SELECT provider, issuer FROM user_identity ORDER BY provider'),
        );
    }

    public function testShorteningWhatTheJournalKeepsIsWrittenInIt(): void
    {
        $this->signInAsAdmin();
        $advanced = self::getContainer()->get(InstanceConfigStore::class)->current()->toArray()['advanced'];

        $this->api($this->client, 'PUT', '/api/web/admin/config/advanced', ['revision' => 0, 'value' => ['audit' => ['retention_days' => 400]] + $advanced]);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'PUT', '/api/web/admin/config/advanced', ['revision' => 1, 'value' => ['audit' => ['retention_days' => 30, 'store_ip' => false]] + $advanced]);
        self::assertResponseIsSuccessful();

        $contexts = array_column($this->journal('admin.config_changed'), 'context');
        self::assertSame(['sections' => 'advanced', 'revision' => 1], $contexts[0]);
        self::assertSame(['sections' => 'advanced', 'revision' => 2, 'audit_retention_lowered' => true, 'audit_ip_storage_changed' => true], $contexts[1]);
    }

    public function testAnEmptySectionIsRemoved(): void
    {
        $this->signInAsAdmin();

        $saved = $this->api($this->client, 'PUT', '/api/web/admin/config/sso', ['revision' => 0, 'value' => []]);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('sso', $saved['document']);
        self::assertArrayHasKey('agents', $saved['document']);
    }

    public function testAnInstanceWithoutATierSaysSoInsteadOfFailing(): void
    {
        $this->signInAsAdmin();
        // what a fresh instance looks like: the three tiers of the suite are taken away
        $this->api($this->client, 'PUT', '/api/web/admin/config/advanced', ['revision' => 0, 'value' => []]);
        $this->api($this->client, 'PUT', '/api/web/admin/config/agents', ['revision' => 1, 'value' => []]);
        self::assertResponseIsSuccessful();

        self::assertSame([], $this->api($this->client, 'GET', '/api/web/tiers')['tiers']);

        $problem = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Hello']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_configured', $problem['code']);
    }

    public function testEachTypeOfProviderIsAskedForItsModelsItsOwnWay(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, array_values(array_filter($options['headers'], static fn (string $header): bool => 1 === preg_match('/^(x-api-key|anthropic-version|x-goog-api-key|authorization):/i', $header)))];

            return new MockResponse(str_contains($url, 'googleapis') ? '{"models": [{"name": "a"}]}' : '{"data": [{"id": "a"}, {"id": "b"}]}');
        });
        $probe = new PlatformProbe(new StaticConfigStore(['platforms' => [
            'claude' => ['type' => 'anthropic', 'api_key' => 'k1'],
            'gemini' => ['type' => 'gemini', 'api_key' => 'k2'],
            'openai' => ['type' => 'openai', 'api_key' => 'sk-k3'],
        ]]), $http);

        self::assertSame([2, 1, 2], [$probe->probe('claude')['models'] ?? null, $probe->probe('gemini')['models'] ?? null, $probe->probe('openai')['models'] ?? null]);
        self::assertSame([
            ['https://api.anthropic.com/v1/models?limit=1000', ['x-api-key: k1', 'anthropic-version: 2023-06-01']],
            ['https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', ['x-goog-api-key: k2']],
            ['https://api.openai.com/v1/models', ['Authorization: Bearer sk-k3']],
        ], $requests);
    }

    public function testTheCatalogueSuggestsTheModelsOfEachTypeAndTheirReasoningModes(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]));

        $catalog = $this->api($this->client, 'GET', '/api/web/admin/config/provider-catalog');
        self::assertResponseIsSuccessful();

        $types = array_column($catalog['types'], null, 'type');
        self::assertSame(['generic', 'anthropic', 'openai', 'gemini', 'mistral'], array_keys($types));
        // an OpenAI-compatible server is asked for its address and knows no model in advance
        self::assertNull($types['generic']['base_url']);
        self::assertSame([], $types['generic']['models']);
        self::assertFalse($types['openai']['accepts_base_url']);
        self::assertFalse($types['anthropic']['serves_media']);

        $claude = array_column($types['anthropic']['models'], null, 'model');
        self::assertTrue($claude['claude-opus-5-5']['vision']);
        self::assertSame(['light', 'balanced', 'deep'], array_keys($claude['claude-opus-5-5']['reasoning']));
        self::assertSame(['thinking' => ['type' => 'adaptive', 'display' => 'summarized'], 'output_config' => ['effort' => 'low']], $claude['claude-opus-5-5']['reasoning']['light']['options']);
        // the more thinking is asked for, the more room its cap leaves; an internal task keeps its own cap
        self::assertSame([null, 16000, 32000], array_map(static fn (array $mode): ?int => $mode['options']['max_tokens'] ?? null, array_values($claude['claude-opus-5-5']['reasoning'])));
        // Anthropic's cache starts with the tools: a list that grows with each skill read would empty it
        self::assertSame('static', $claude['claude-opus-5-5']['tool_disclosure']);
        self::assertNull($types['mistral']['models'][0]['tool_disclosure']);
        // an earlier model thinks on a budget fitted to its output cap: nothing is proposed
        self::assertSame([], $claude['claude-haiku-4-5']['reasoning']);
        // only what chats: no embedding, speech or image model
        foreach ($types as $type) {
            self::assertSame([], array_filter(array_column($type['models'], 'model'), static fn (string $model): bool => 1 === preg_match('/embed|whisper|tts|image|dall-e/', $model)), $type['type']);
        }
    }

    public function testAProviderIsTestedByNameAndNothingOfItsAnswerComesBack(): void
    {
        $this->signInAsAdmin();
        $this->client->disableReboot();
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['normalized_headers']['authorization'][0] ?? null, $options['max_redirects']];

            return str_contains($url, 'mistral')
                ? new MockResponse('{"data": [{"id": "a"}, {"id": "b"}], "internal": "do-not-leak"}')
                : new MockResponse('nope', ['http_code' => 401]);
        });
        $store = new StaticConfigStore(['platforms' => [
            'mistral' => ['base_url' => 'https://api.mistral.ai/', 'api_key' => 'sk-very-secret'],
            'tiny' => ['base_url' => 'http://127.0.0.1:9'],
        ]]);
        self::getContainer()->set(PlatformProbe::class, new PlatformProbe($store, $http));

        $ok = $this->api($this->client, 'POST', '/api/web/admin/config/platforms/mistral/test');
        self::assertResponseIsSuccessful();
        self::assertTrue($ok['ok']);
        self::assertSame(200, $ok['status']);
        self::assertSame(2, $ok['models']);
        self::assertStringNotContainsString('do-not-leak', (string) $this->client->getResponse()->getContent());
        self::assertSame(['GET', 'https://api.mistral.ai/v1/models', 'Authorization: Bearer sk-very-secret', 0], $requests[0]);

        $refused = $this->api($this->client, 'POST', '/api/web/admin/config/platforms/tiny/test');
        self::assertFalse($refused['ok']);
        self::assertSame(401, $refused['status']);
        self::assertNull($requests[1][2]);

        $this->api($this->client, 'POST', '/api/web/admin/config/platforms/unknown/test');
        self::assertResponseStatusCodeSame(404);
        // a name is all the request carries: no address of the caller's choosing
        $this->api($this->client, 'POST', '/api/web/admin/config/platforms/http:%2F%2Fevil/test');
        self::assertResponseStatusCodeSame(404);
    }

    private function signInAsAdmin(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        $this->signIn('boss@example.com');
    }

    // a real login: loginUser() bypasses the firewall, and with it the freshness of the credentials
    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
        self::assertResponseIsSuccessful();
    }
}
