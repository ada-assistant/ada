<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Auth;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\CredentialStore;
use PHPUnit\Framework\TestCase;

final class CredentialStoreTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/ada-cli-test-'.bin2hex(random_bytes(8)).'/credentials.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @unlink($this->path.'.lock');
        @rmdir(\dirname($this->path));
    }

    public function testLoadReturnsNullWhenNoFileExists(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);

        self::assertNull($store->load());
    }

    public function testSaveAndLoadRoundTrip(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $credentials = new Credentials('https://ada.example.org', 'device-public-id', 'my-laptop', 'ada_secret-token');

        $store->save($credentials);
        $reloaded = $store->load();

        self::assertNotNull($reloaded);
        self::assertSame($credentials->server, $reloaded->server);
        self::assertSame($credentials->devicePublicId, $reloaded->devicePublicId);
        self::assertSame($credentials->slug, $reloaded->slug);
        self::assertSame($credentials->token, $reloaded->token);
    }

    public function testSavedFileIsNotWorldOrGroupReadable(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_token'));

        $mode = fileperms($this->path) & 0777;

        self::assertSame(0600, $mode);
    }

    public function testTheTokenNeverAppearsInPlaintextOnDisk(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_super-secret-token'));

        $raw = file_get_contents($this->path);
        self::assertIsString($raw);
        self::assertStringNotContainsString('ada_super-secret-token', $raw);
        self::assertStringContainsString('https://ada.example.org', $raw); // server is stored in the clear, by design
    }

    public function testClearRemovesTheFile(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_token'));
        self::assertFileExists($this->path);

        $store->clear();

        self::assertFileDoesNotExist($this->path);
        self::assertNull($store->load());
    }

    public function testClearIfTokenKeepsCredentialsAnotherTerminalJustStored(): void
    {
        $store = new CredentialStore(pathOverride: $this->path);
        $store->save(new Credentials('https://ada.example.org', 'id', 'slug', 'ada_new'));

        $store->clearIfToken('ada_revoked');
        self::assertSame('ada_new', $store->load()?->token);

        $store->clearIfToken('ada_new');
        self::assertNull($store->load());
    }
}
