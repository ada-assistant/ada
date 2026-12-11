<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

use Ada\Cli\Support\StateFile;

/**
 * Local credentials storage: `$XDG_CONFIG_HOME/ada/credentials.json` (`~/.config/ada/…` on
 * macOS too — more predictable for a CLI than `~/Library/Application Support`). `0600`
 * permissions, sodium_crypto_secretbox content encrypted with a key derived (via
 * sodium_crypto_pwhash, Argon2id) from a per-machine secret (MachineIdResolver). This is not
 * strong protection — the machine secret is readable by any process running as the same user —
 * it only rules out a bare copy of the file, or a fortuitous plaintext read; the real protection
 * is that the token is revocable and scoped to /api/cli only.
 */
final class CredentialStore
{
    private const int SCHEMA_VERSION = 1;

    public function __construct(
        private readonly MachineIdResolver $machineIdResolver = new MachineIdResolver(),
        private readonly ?string $pathOverride = null,
    ) {
    }

    public function load(): ?Credentials
    {
        $path = $this->path();
        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if (false === $raw || '' === $raw) {
            return null;
        }

        $envelope = json_decode($raw, true);
        if (!\is_array($envelope) || !isset($envelope['ciphertext']) || !\is_string($envelope['ciphertext'])) {
            return null;
        }

        $plaintext = $this->decrypt($envelope['ciphertext']);
        if (null === $plaintext) {
            return null;
        }

        $data = json_decode($plaintext, true);
        if (!\is_array($data)) {
            return null;
        }

        return Credentials::fromArray($data);
    }

    public function save(Credentials $credentials): void
    {
        $envelope = [
            'schema_version' => self::SCHEMA_VERSION,
            'server' => $credentials->server,
            'ciphertext' => $this->encrypt(json_encode($credentials->toArray(), \JSON_THROW_ON_ERROR)),
        ];

        StateFile::write($this->path(), json_encode($envelope, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    public function clear(): void
    {
        $path = $this->path();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * A 401 only says that one token is dead: if another terminal logged in again since, the file
     * holds a newer token and must stay.
     */
    public function clearIfToken(string $token): void
    {
        StateFile::locked($this->path(), function () use ($token): void {
            if ($this->load()?->token === $token) {
                $this->clear();
            }
        });
    }

    private function path(): string
    {
        if (null !== $this->pathOverride) {
            return $this->pathOverride;
        }

        $xdgConfigHome = getenv('XDG_CONFIG_HOME');
        $base = \is_string($xdgConfigHome) && '' !== $xdgConfigHome ? $xdgConfigHome : \sprintf('%s/.config', getenv('HOME') ?: '');

        return $base.'/ada/credentials.json';
    }

    private function key(): string
    {
        // fixed salt: this derives an encryption key from a machine secret, not a password hash —
        // there is no separate "password" per install to distinguish one salt per user for.
        $salt = substr(hash('sha256', 'ada-cli-credentials', true), 0, \SODIUM_CRYPTO_PWHASH_SALTBYTES);

        return sodium_crypto_pwhash(
            \SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            $this->machineIdResolver->resolve(),
            $salt,
            \SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            \SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        );
    }

    private function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $this->key());

        return base64_encode($nonce.$ciphertext);
    }

    private function decrypt(string $encoded): ?string
    {
        $raw = base64_decode($encoded, true);
        if (false === $raw || \strlen($raw) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $nonce = substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key());

        return false !== $plaintext ? $plaintext : null;
    }
}
