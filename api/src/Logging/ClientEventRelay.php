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

namespace App\Logging;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Sentry\Dsn;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts a browser event to the tracker the operator configured (`SENTRY_DSN`), so the page never
 * needs the DSN nor a second origin in the CSP. The DSN is the operator's own setting, often on a
 * private network: the default HTTP client, not the one that refuses private addresses.
 */
#[WithMonologChannel('client')]
final class ClientEventRelay
{
    private readonly ?Dsn $dsn;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::SENTRY_DSN)%')]
        ?string $dsn,
    ) {
        $this->dsn = self::parse($dsn);
    }

    public function isEnabled(): bool
    {
        return null !== $this->dsn;
    }

    /**
     * @param array<string, mixed> $event a sanitized event
     */
    public function send(array $event): void
    {
        if (null === $this->dsn) {
            return;
        }

        $payload = json_encode($event, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (false === $payload) {
            return;
        }
        $envelope = json_encode(['event_id' => $event['event_id'] ?? null, 'sent_at' => gmdate('Y-m-d\TH:i:s\Z'), 'dsn' => (string) $this->dsn], \JSON_UNESCAPED_SLASHES)
            ."\n".json_encode(['type' => 'event', 'length' => \strlen($payload)])
            ."\n".$payload."\n";

        try {
            $this->httpClient->request('POST', $this->dsn->getEnvelopeApiEndpointUrl(), [
                'headers' => [
                    'Content-Type' => 'application/x-sentry-envelope',
                    'X-Sentry-Auth' => 'Sentry sentry_version=7, sentry_client=ada-web-relay/1.0, sentry_key='.$this->dsn->getPublicKey(),
                ],
                'body' => $envelope,
                'timeout' => 2,
                'max_duration' => 3,
            ])->getStatusCode();
        } catch (\Throwable $e) {
            // the reporter never reacts to its own report
            $this->logger->warning('The frontend event could not be relayed to the tracker.', ['exception' => $e]);
        }
    }

    private static function parse(?string $dsn): ?Dsn
    {
        if (null === $dsn || '' === $dsn) {
            return null;
        }

        try {
            return Dsn::createFromString($dsn);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
