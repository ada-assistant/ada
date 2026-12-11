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

namespace App\Mcp;

use App\Entity\McpConnector;
use App\Mcp\OAuth\OAuthException;
use App\Mcp\OAuth\OAuthTokenClient;
use App\Repository\McpConnectorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The Bearer token to send for a connector, and the one place a refresh token is spent. The web
 * container and the chat worker can both find a token expired at once, and a refresh token usually
 * rotates: the row is locked, and a token already renewed by the other side is used as is.
 */
class McpTokenProvider
{
    // a token about to expire is as good as expired by the time the request lands
    private const int EXPIRY_MARGIN = 30;

    public function __construct(
        private readonly OAuthTokenClient $client,
        private readonly McpConnectorRepository $connectors,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function accessToken(McpConnector $connector): ?string
    {
        $token = $connector->getAccessToken();
        if (null === $token) {
            return null;
        }

        $expiresAt = $connector->getTokenExpiresAt();
        if (null === $expiresAt || $expiresAt > $this->clock->now()->modify('+'.self::EXPIRY_MARGIN.' seconds')) {
            return $token;
        }

        return $this->refresh($connector) ? $connector->getAccessToken() : null;
    }

    public function refresh(McpConnector $connector): bool
    {
        if (null === $connector->getRefreshToken()) {
            return false;
        }

        $id = $connector->getId();
        // a copy being probed is not stored: nobody else can be spending its token
        if (null === $id) {
            return $this->exchange($connector);
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $refreshed = $this->refreshLocked($connector, $id);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $refreshed;
    }

    private function refreshLocked(McpConnector $connector, int $id): bool
    {
        $stored = $this->connectors->lockTokens($id);
        if (null !== $stored && $stored['refresh'] !== $connector->getRefreshToken()) {
            // another process spent the refresh token first (they rotate): its result is reused
            $this->logger?->info('An MCP connector token was already refreshed by another process.', ['connector_id' => $id]);
            $connector->setTokens($stored['access'], $stored['refresh'], $stored['expires_at']);

            return null !== $stored['access'];
        }

        $refreshed = $this->exchange($connector);
        $this->connectors->persistTokens($id, $connector->getAccessToken(), $connector->getRefreshToken(), $connector->getTokenExpiresAt());

        return $refreshed;
    }

    private function exchange(McpConnector $connector): bool
    {
        try {
            $this->client->refresh($connector);
        } catch (OAuthException $e) {
            // refused for good: signed out, the user has to connect again
            if ($e->isInvalidGrant()) {
                $connector->setTokens(null, null, null);
            }

            $this->logger?->warning($e->isInvalidGrant() ? 'An MCP connector refresh token was refused; the connector is signed out.' : 'An MCP connector token refresh failed.', [
                'connector_id' => $connector->getId(),
                'reason' => $e->getMessage(),
            ]);

            return false;
        }

        $this->logger?->info('An MCP connector token was refreshed.', ['connector_id' => $connector->getId()]);

        return true;
    }
}
