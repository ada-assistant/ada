<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `ADA_TLS_INSECURE=1` is a dev-only escape hatch for a self-signed certificate — e.g. a local
 * FrankenPHP/Caddy instance whose internal CA is not in the system trust store. It disables TLS
 * certificate verification on every request, which defeats `ApiClient::assertSecureServer()`'s
 * TLS-required policy (the CLI's threat model, C19) — never the default, and always surfaced to the
 * user so it cannot go unnoticed.
 */
final class TlsPolicy
{
    public static function resolve(SymfonyStyle $io): bool
    {
        $insecure = filter_var(getenv('ADA_TLS_INSECURE') ?: '', \FILTER_VALIDATE_BOOLEAN);

        if ($insecure) {
            $io->warning('ADA_TLS_INSECURE=1: TLS certificate verification is disabled. Use only against a server you fully trust (e.g. local development with a self-signed certificate).');
        }

        return $insecure;
    }
}
