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

namespace App\Config;

use App\Enum\ProviderType;

/**
 * Where the secrets of the configuration live. They never leave the API: masked when the document
 * is read, kept when a save leaves them out or empty. A kept secret stays with the host it was
 * typed for: an entry whose address moves elsewhere has to be given its secret again, or saving
 * would be a way to have it sent to a server of one's choosing.
 *
 * A messaging app's options are its own, so its secrets are recognised by their name: a platform
 * added later is covered without declaring anything, and a key that merely looks like one is
 * masked for nothing rather than shown by mistake.
 */
final class SecretPaths
{
    private const string CHANNEL_SECRET = '/(token|secret|password|key)$/i';
    // where an entry sends its secret: "base_url" of a provider or a messaging app, "issuer" of an SSO provider
    private const string ADDRESS = '/(url|issuer)$/i';

    /**
     * The document without its secrets, and the paths ("platforms.mistral.api_key") of those that are set.
     *
     * @param array<string, mixed> $document
     *
     * @return array{document: array<string, mixed>, secrets: list<string>}
     */
    public static function mask(#[\SensitiveParameter] array $document): array
    {
        $set = [];
        foreach (self::locate($document) as [$section, $name, $key]) {
            $value = null === $name ? $document[$section][$key] : $document[$section][$name][$key];
            if (\is_string($value) && '' !== $value) {
                $set[] = implode('.', array_filter([$section, $name, $key], static fn (?string $part): bool => null !== $part));
            }

            if (null === $name) {
                unset($document[$section][$key]);
            } else {
                unset($document[$section][$name][$key]);
            }
        }

        return ['document' => $document, 'secrets' => $set];
    }

    /**
     * $document with every secret it leaves out, or empty, taken from $stored at the same path.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     *
     * @throws InvalidConfigException
     */
    public static function keep(#[\SensitiveParameter] array $document, #[\SensitiveParameter] array $stored): array
    {
        foreach (self::locate($stored) as [$section, $name, $key]) {
            if (null === $name) {
                if (\is_array($document[$section] ?? null) && '' === (string) ($document[$section][$key] ?? '')) {
                    $document[$section][$key] = $stored[$section][$key];
                }

                continue;
            }

            // an entry that was removed or renamed takes its secret with it
            if (\is_array($document[$section][$name] ?? null) && '' === (string) ($document[$section][$name][$key] ?? '')) {
                $secret = $stored[$section][$name][$key];
                if (\is_string($secret) && '' !== $secret && null !== $moved = self::movedAddress($stored[$section][$name], $document[$section][$name])) {
                    throw new InvalidConfigException(\sprintf('Ada config: "%s.%s.%s" has to be typed again, "%s" now names another server.', $section, $name, $key, $moved));
                }
                $document[$section][$name][$key] = $secret;
            }
        }

        return $document;
    }

    /**
     * The address key of an entry that no longer names the same scheme, host and port, if any.
     *
     * @param array<array-key, mixed> $stored
     * @param array<array-key, mixed> $entry
     */
    private static function movedAddress(#[\SensitiveParameter] array $stored, #[\SensitiveParameter] array $entry): ?string
    {
        // a provider's type decides its address when it gives none
        if (($stored['type'] ?? ProviderType::GENERIC->value) !== ($entry['type'] ?? ProviderType::GENERIC->value)) {
            return 'type';
        }

        // so does the region of the one provider that has some
        if (($stored['region'] ?? '') !== ($entry['region'] ?? '')) {
            return 'region';
        }

        foreach (array_keys($stored + $entry) as $key) {
            if (\is_string($key) && preg_match(self::ADDRESS, $key) && self::origin($stored[$key] ?? null) !== self::origin($entry[$key] ?? null)) {
                return $key;
            }
        }

        return null;
    }

    // anything that is not an address with a host stands for itself: a change of it is a move
    private static function origin(mixed $address): mixed
    {
        $parts = \is_string($address) ? parse_url(trim($address)) : false;
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return $address;
        }

        $scheme = strtolower($parts['scheme']);

        return $scheme.'://'.strtolower($parts['host']).':'.($parts['port'] ?? ('https' === $scheme ? 443 : 80));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<array{string, string|null, string}> section, entry name (none for a flat section), key
     */
    private static function locate(#[\SensitiveParameter] array $document): array
    {
        $found = [];

        if (\is_array($document['web_search'] ?? null) && \array_key_exists('api_key', $document['web_search'])) {
            $found[] = ['web_search', null, 'api_key'];
        }

        foreach (['platforms' => 'api_key', 'sso' => 'client_secret'] as $section => $key) {
            foreach (\is_array($document[$section] ?? null) ? $document[$section] : [] as $name => $entry) {
                if (\is_array($entry) && \array_key_exists($key, $entry)) {
                    $found[] = [$section, (string) $name, $key];
                }
            }
        }

        foreach (\is_array($document['channels'] ?? null) ? $document['channels'] : [] as $name => $entry) {
            foreach (\is_array($entry) ? array_keys($entry) : [] as $key) {
                if (\is_string($key) && preg_match(self::CHANNEL_SECRET, $key)) {
                    $found[] = ['channels', (string) $name, $key];
                }
            }
        }

        return $found;
    }
}
