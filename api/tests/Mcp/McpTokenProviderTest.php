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

namespace App\Tests\Mcp;

use App\Entity\McpConnector;
use App\Mcp\McpTokenProvider;
use App\Mcp\OAuth\OAuthException;
use App\Mcp\OAuth\OAuthTokenClient;
use App\Repository\McpConnectorRepository;
use App\Tests\Double\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

final class McpTokenProviderTest extends TestCase
{
    private const string NOW = '2026-10-09 10:00:00';

    private function at(string $modifier): \DateTimeImmutable
    {
        return (new MockClock(self::NOW))->now()->modify($modifier);
    }

    private function provider(OAuthTokenClient $client, ?McpConnectorRepository $repository = null, ?LoggerInterface $logger = null): McpTokenProvider
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->createStub(Connection::class));

        return new McpTokenProvider($client, $repository ?? $this->createStub(McpConnectorRepository::class), $em, new MockClock(self::NOW), $logger);
    }

    private function stored(McpConnector $connector, int $id = 7): McpConnector
    {
        (new \ReflectionProperty(McpConnector::class, 'id'))->setValue($connector, $id);

        return $connector;
    }

    public function testAValidTokenIsReturnedAsIs(): void
    {
        $client = $this->createMock(OAuthTokenClient::class);
        $client->expects(self::never())->method('refresh');

        $connector = (new McpConnector())->setTokens('live', 'rt', $this->at('+10 minutes'));

        self::assertSame('live', $this->provider($client)->accessToken($connector));
    }

    public function testATokenWithNoExpiryIsReturnedAsIs(): void
    {
        self::assertSame('forever', $this->provider($this->createStub(OAuthTokenClient::class))->accessToken((new McpConnector())->setTokens('forever', null, null)));
    }

    public function testNoTokenMeansNothingToSend(): void
    {
        self::assertNull($this->provider($this->createStub(OAuthTokenClient::class))->accessToken(new McpConnector()));
    }

    public function testAnExpiredTokenIsRefreshedAndPersistedUnderTheLock(): void
    {
        $connector = $this->stored((new McpConnector())->setTokens('old', 'rt', $this->at('-1 minute')));
        $client = $this->createStub(OAuthTokenClient::class);
        $client->method('refresh')->willReturnCallback(static function (McpConnector $c): void {
            $c->setTokens('new', 'rt2', new \DateTimeImmutable('+1 hour'));
        });
        $repository = $this->createMock(McpConnectorRepository::class);
        $repository->method('lockTokens')->willReturn(['access' => 'old', 'refresh' => 'rt', 'expires_at' => $this->at('-1 minute')]);
        $repository->expects(self::once())->method('persistTokens')->with(7, 'new', 'rt2', self::isInstanceOf(\DateTimeImmutable::class));

        self::assertSame('new', $this->provider($client, $repository)->accessToken($connector));
    }

    public function testATokenRenewedByAnotherProcessIsUsedInsteadOfSpendingTheRefreshTokenTwice(): void
    {
        $connector = $this->stored((new McpConnector())->setTokens('old', 'rt', $this->at('-1 minute')));
        $client = $this->createMock(OAuthTokenClient::class);
        $client->expects(self::never())->method('refresh');
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('lockTokens')->willReturn(['access' => 'rotated', 'refresh' => 'rt-rotated', 'expires_at' => $this->at('+1 hour')]);

        self::assertSame('rotated', $this->provider($client, $repository)->accessToken($connector));
        self::assertSame('rt-rotated', $connector->getRefreshToken());
    }

    public function testARefusedRefreshTokenSignsTheConnectorOut(): void
    {
        $connector = $this->stored((new McpConnector())->setTokens('old', 'rt', $this->at('-1 minute')));
        $client = $this->createStub(OAuthTokenClient::class);
        $client->method('refresh')->willThrowException(new OAuthException('oauth_token_failed', 'refused', true));
        $repository = $this->createMock(McpConnectorRepository::class);
        $repository->method('lockTokens')->willReturn(['access' => 'old', 'refresh' => 'rt', 'expires_at' => null]);
        $repository->expects(self::once())->method('persistTokens')->with(7, null, null, null);

        self::assertNull($this->provider($client, $repository)->accessToken($connector));
        self::assertFalse($connector->isConnected());
    }

    public function testARefusedRefreshTokenIsLoggedAsASignOutWithoutAnyToken(): void
    {
        $connector = $this->stored((new McpConnector())->setTokens('old-access-secret', 'old-refresh-secret', $this->at('-1 minute')));
        $client = $this->createStub(OAuthTokenClient::class);
        $client->method('refresh')->willThrowException(new OAuthException('oauth_token_failed', 'invalid_grant', true));
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('lockTokens')->willReturn(['access' => 'old-access-secret', 'refresh' => 'old-refresh-secret', 'expires_at' => null]);
        $logger = new RecordingLogger();

        $this->provider($client, $repository, $logger)->refresh($connector);

        self::assertCount(1, $logger->at('warning'));
        self::assertStringContainsString('signed out', $logger->records[0]['message']);
        self::assertSame(7, $logger->records[0]['context']['connector_id']);
        self::assertStringNotContainsString('secret', $logger->dump());
    }

    public function testATemporaryFailureKeepsTheTokens(): void
    {
        $connector = $this->stored((new McpConnector())->setTokens('old', 'rt', $this->at('-1 minute')));
        $client = $this->createStub(OAuthTokenClient::class);
        $client->method('refresh')->willThrowException(new OAuthException('oauth_token_failed', 'unreachable'));
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('lockTokens')->willReturn(['access' => 'old', 'refresh' => 'rt', 'expires_at' => null]);

        self::assertFalse($this->provider($client, $repository)->refresh($connector));
        self::assertSame('rt', $connector->getRefreshToken());
    }

    public function testWithoutARefreshTokenThereIsNothingToSpend(): void
    {
        $client = $this->createMock(OAuthTokenClient::class);
        $client->expects(self::never())->method('refresh');

        self::assertFalse($this->provider($client)->refresh((new McpConnector())->setTokens('a', null, null)));
    }

    public function testAnUnsavedCopyRefreshesWithoutALock(): void
    {
        $client = $this->createStub(OAuthTokenClient::class);
        $client->method('refresh')->willReturnCallback(static function (McpConnector $c): void {
            $c->setTokens('new', 'rt', null);
        });
        $repository = $this->createMock(McpConnectorRepository::class);
        $repository->expects(self::never())->method('lockTokens');
        $connector = (new McpConnector())->setTokens('old', 'rt', null);

        self::assertTrue($this->provider($client, $repository)->refresh($connector));
        self::assertSame('new', $connector->getAccessToken());
    }
}
