<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Auth;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use PHPUnit\Framework\TestCase;

final class CredentialsResolverTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/ada-cli-test-'.bin2hex(random_bytes(8)).'/credentials.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @rmdir(\dirname($this->path));
        putenv('ADA_TOKEN');
        putenv('ADA_SERVER');
    }

    public function testFallsBackToTheStoredFileWhenNoEnvTokenIsSet(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_stored-token'));

        $resolved = (new CredentialsResolver($store))->resolve();

        self::assertNotNull($resolved);
        self::assertSame('ada_stored-token', $resolved->token);
    }

    public function testAdaTokenTakesPriorityOverAStoredFile(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_stored-token'));

        putenv('ADA_TOKEN=ada_env-token');

        $resolved = (new CredentialsResolver($store))->resolve();

        self::assertNotNull($resolved);
        self::assertSame('ada_env-token', $resolved->token);
        self::assertSame('https://ada.example.org', $resolved->server); // ADA_SERVER unset: falls back to the stored server
    }

    public function testAdaServerOverridesTheStoredServerToo(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_stored-token'));

        putenv('ADA_TOKEN=ada_env-token');
        putenv('ADA_SERVER=https://other.example.org');

        $resolved = (new CredentialsResolver($store))->resolve();

        self::assertNotNull($resolved);
        self::assertSame('https://other.example.org', $resolved->server);
    }

    public function testAdaTokenWithoutAnyKnownServerThrows(): void
    {
        $store = new CredentialStore(pathOverride: $this->path); // no stored credentials, no ADA_SERVER

        putenv('ADA_TOKEN=ada_env-token');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ADA_TOKEN is set but no server is known — pass ADA_SERVER too.');

        (new CredentialsResolver($store))->resolve();
    }

    public function testAdaTokenWithAdaServerNeedsNoStoredFile(): void
    {
        $store = new CredentialStore(pathOverride: $this->path); // no stored credentials

        putenv('ADA_TOKEN=ada_env-token');
        putenv('ADA_SERVER=https://ada.example.org');

        $resolved = (new CredentialsResolver($store))->resolve();

        self::assertNotNull($resolved);
        self::assertSame('https://ada.example.org', $resolved->server);
        self::assertSame('ada_env-token', $resolved->token);
    }

    public function testNoTokenAtAllResolvesToNull(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);

        self::assertNull((new CredentialsResolver($store))->resolve());
    }
}
