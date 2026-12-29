<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Support\Dataless;

/**
 * Patterns refused even inside the workspace root — capability secrets and
 * credential stores no tool should ever read or write, whatever the server asks. Matched two
 * ways: a glob against the basename or the whole root-relative path (covers file patterns like
 * `*.pem`, `.env.*`), and a plain directory-name containment check for a non-glob entry or one
 * ending in `/` (covers `.ssh/`, `.config/gh/` wherever they sit under the root, not only at its
 * top).
 *
 * Every comparison is case-folded (`FNM_CASEFOLD`, `strtolower()`): `realpath()` preserves the
 * casing a caller asks for, so on a case-insensitive filesystem (APFS, most Windows volumes)
 * `.ENV` and `.env` name the same inode — matching case-sensitively would let a differently-cased
 * request read straight past every pattern here. Case-folding can only ever widen a refusal, never
 * narrow one, so it is safe to apply unconditionally rather than gate it on the detected platform.
 */
final readonly class DenyList
{
    /** @var list<string> */
    private const array DEFAULT_PATTERNS = [
        '.env', '.env.*', '*.pem', '*.key', 'id_rsa*', 'id_ed25519*', '.git/config', '.git/hooks/',
        '.git-credentials', '.npmrc', '.pypirc', '.netrc', '.pgpass', '.my.cnf', '*.p12', '*.pfx',
        '*.jks', '*.kdbx', 'credentials.json', '.aws/', '.ssh/', '.gnupg/', '.config/gh/',
        '.config/ada/', '.local/state/ada/', '.docker/config.json', '.kube/', '.config/gcloud/', '.azure/',
        '.cargo/credentials', '.composer/auth.json', '.bashrc', '.zshrc', '.gitconfig', '.envrc',
        'auth.json', 'id_ecdsa*', 'id_dsa*', '*.tfstate', '.vault-token', '.s3cfg', '.boto', '.htpasswd',
        '.zshenv', '.zprofile', '.bash_profile', '.profile', '.git/info/', '.husky/',
        // where git reads another config and other hooks from
        '.git/commondir', '.git/modules/*/config', '.git/modules/*/hooks/*', '.git/worktrees/*/commondir',
        // outside a project (`--read-only` reads the whole disk)
        'Library/Keychains/', '.password-store/', '.config/op/', 'etc/shadow', 'etc/sudoers', 'etc/ssh/', 'master.passwd',
    ];

    private const string KEY_PATTERN = '*.key';
    private const string ENV_PATTERN = '.env.*';

    // the committed models of a `.env`: they document the variables and hold no value worth hiding
    private const array ENV_TEMPLATES = ['.env.example', '.env.sample', '.env.dist', '.env.template', '.env.defaults', '.env.*.example', '.env.*.sample', '.env.*.dist'];

    // denied first in a sandbox profile, so that a narrower rule can give part of them back
    private const array SOFTENED_PATTERNS = [self::ENV_PATTERN, '.git/config', '.git/info/'];

    /**
     * @param list<string>                  $extra
     * @param (\Closure(string): bool)|null $isPlaceholder a file whose content is not on this machine; defaults to Dataless
     */
    public function __construct(private array $extra = [], private ?\Closure $isPlaceholder = null)
    {
    }

    /**
     * All active patterns (defaults + user-supplied), for a caller that wants to translate them
     * into its own exclusion syntax (e.g. `fs_search`'s `rg --glob '!<pattern>'`) as a performance
     * optimization — matches() itself remains the sole authority on what is actually denied.
     *
     * @return list<string>
     */
    public function patterns(): array
    {
        return [...self::DEFAULT_PATTERNS, ...$this->extra];
    }

    public function matches(string $resolvedPath, string $root): bool
    {
        $relative = ltrim(substr($resolvedPath, \strlen($root)), '/');
        if ('' === $relative) {
            return false;
        }

        $relativeFolded = strtolower($relative);
        $basename = basename($relativeFolded);

        // a file named `.git` points git at a directory of its choice, whose config names programs to run
        if ('.git' === $basename && !is_dir($resolvedPath)) {
            return true;
        }

        foreach ($this->patterns() as $pattern) {
            $trimmed = strtolower(rtrim($pattern, '/'));

            if (fnmatch($trimmed, $basename, \FNM_CASEFOLD) || fnmatch($trimmed, $relativeFolded, \FNM_CASEFOLD)) {
                // the content is read only for a name that already looks like a key, never for the files a walk crosses
                if (self::KEY_PATTERN === $pattern && $this->isKeynoteDocument($resolvedPath)) {
                    continue;
                }
                if (self::ENV_PATTERN === $pattern && self::isEnvTemplate($basename)) {
                    continue;
                }

                return true;
            }

            $isDirectoryStyle = str_ends_with($pattern, '/') || 0 === preg_match('/[*?\[]/', $pattern);
            if ($isDirectoryStyle && $this->containsSegmentSequence($relativeFolded, $trimmed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a git config can be shown to a sandboxed command: no address carrying a login, no
     * header, password or token. A file that cannot be read whole is not shown.
     */
    public static function holdsNoCredential(string $gitConfig): bool
    {
        if (is_link($gitConfig) || !is_file($gitConfig) || filesize($gitConfig) > 262_144) {
            return false;
        }

        $content = @file_get_contents($gitConfig);

        return false !== $content
            && 0 === preg_match('~https?://[^/\s@]+@~i', $content)
            // any other scheme with a password before the host (`socks5://user:pass@proxy`), never the bare `ssh://git@host`
            && 0 === preg_match('~[a-z][a-z0-9+.-]*://[^/\s@:]+:[^/\s@]+@~i', $content)
            // `smtpPass` and `imap.pass` as well as `password`
            && 0 === preg_match('/^\s*[a-z0-9.-]*(extraheader|pass|token|secret)[a-z0-9-]*\s*=/mi', $content)
            // a helper written as a shell snippet that prints the secret itself
            && 0 === preg_match('/^\s*helper\s*=.*!.*(password|token|secret)/mi', $content);
    }

    /**
     * One case-insensitive extended regex per pattern, each matching the paths under `$root` that
     * the pattern denies (the root itself excluded), for a sandbox that enforces the list on
     * whatever a shell opens. Written without backslashes or quotes — every special character is a
     * bracket class — so it can sit in a Seatbelt `#"…"` literal as is; the root stays
     * case-sensitive, it is the canonical path the kernel reports.
     *
     * @return list<string>
     */
    public function sandboxRegexes(string $root): array
    {
        return self::regexesFor($root, $this->patterns());
    }

    /**
     * The same regexes in the order a last-match-wins profile needs them: the patterns part of
     * which is given back (`softened`), what is given back whole (`templates`, the models of a
     * `.env`), then everything else, which nothing overrides — a pattern of the user's included.
     *
     * @return array{softened: list<string>, templates: list<string>, hard: list<string>}
     */
    public function sandboxRules(string $root): array
    {
        return [
            'softened' => self::regexesFor($root, self::SOFTENED_PATTERNS),
            'templates' => self::regexesFor($root, self::ENV_TEMPLATES, '$'),
            'hard' => self::regexesFor($root, array_values(array_diff($this->patterns(), self::SOFTENED_PATTERNS))),
        ];
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private static function regexesFor(string $root, array $patterns, string $tail = '(/.*)?$'): array
    {
        $prefix = '^'.self::regexFor(rtrim($root, '/'), foldCase: false).'/([^/]*/)*(';

        return array_map(
            static fn (string $pattern): string => $prefix.self::regexFor(rtrim($pattern, '/'), foldCase: true).')'.$tail,
            $patterns,
        );
    }

    private static function isEnvTemplate(string $foldedBasename): bool
    {
        return array_any(self::ENV_TEMPLATES, static fn (string $template): bool => fnmatch($template, $foldedBasename));
    }

    /**
     * Every existing path under `$root` that matches() denies, for a sandbox that has to mask them
     * one by one. A denied directory is returned whole, not walked. Null when the tree is larger
     * than `$limit` entries: the caller cannot promise it saw everything.
     *
     * @return list<string>|null
     */
    public function existingMatches(string $root, int $limit = 200_000): ?array
    {
        $found = [];
        $seen = 0;
        $pending = [$root];

        while ([] !== $pending) {
            $directory = array_pop($pending);
            foreach (@scandir($directory) ?: [] as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if (++$seen > $limit) {
                    return null;
                }

                $path = $directory.'/'.$entry;
                if ($this->matches($path, $root)) {
                    $found[] = $path;
                } elseif (is_dir($path) && !is_link($path)) {
                    $pending[] = $path;
                }
            }
        }

        return $found;
    }

    /**
     * Whether moving the directory `$source` to `$target` would take something protected by where it
     * is (`.git/config`, `.git/hooks/`) to a path no pattern names any more. Null past `$limit` entries.
     */
    public function movingUnprotects(string $source, string $target, string $root, int $limit = 200_000): ?bool
    {
        $seen = 0;
        $pending = [$source];

        while ([] !== $pending) {
            $directory = array_pop($pending);
            foreach (@scandir($directory) ?: [] as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if (++$seen > $limit) {
                    return null;
                }

                $path = $directory.'/'.$entry;
                if ($this->matches($path, $root)) {
                    if (!$this->matches($target.substr($path, \strlen($source)), $root)) {
                        return true;
                    }
                } elseif (is_dir($path) && !is_link($path)) {
                    $pending[] = $path;
                }
            }
        }

        return false;
    }

    // a Keynote presentation is a zip archive named `*.key`; a private key never starts with the zip signature.
    // A file not downloaded yet is not opened (that would block): it stays denied.
    private function isKeynoteDocument(string $path): bool
    {
        if (is_link($path) || !is_file($path) || ($this->isPlaceholder ?? Dataless::isPlaceholder(...))($path)) {
            return false;
        }

        return "PK\x03\x04" === @file_get_contents($path, false, null, 0, 4);
    }

    private static function regexFor(string $text, bool $foldCase): string
    {
        $regex = '';
        foreach (str_split($text) as $char) {
            $regex .= match (true) {
                '*' === $char => '[^/]*',
                '?' === $char => '[^/]',
                1 === preg_match('/^[A-Za-z]$/', $char) => $foldCase ? '['.strtolower($char).strtoupper($char).']' : $char,
                1 === preg_match('/^[0-9_\/]$/', $char) => $char,
                1 === preg_match('/^[-.+ @:,=~%#!]$/', $char) => '['.$char.']',
                default => '[^/]',
            };
        }

        return $regex;
    }

    /**
     * Both arguments are already lower-cased by matches() before reaching here.
     */
    private function containsSegmentSequence(string $relative, string $needle): bool
    {
        return $relative === $needle
            || str_starts_with($relative, $needle.'/')
            || str_ends_with($relative, '/'.$needle)
            || str_contains($relative, '/'.$needle.'/');
    }

    /**
     * Whether an absolute, already-normalized path is itself one of the directory-style deny
     * patterns (e.g. ".ssh", ".config/ada") — used by Workspace to refuse a workspace root planted
     * directly inside a denied directory (`--root ~/.ssh`). matches() cannot see this case: it
     * computes a path *relative to the root*, and there is no such thing when the candidate under
     * test is the root itself.
     */
    public function matchesAsRoot(string $normalizedAbsolutePath): bool
    {
        $folded = strtolower(rtrim(str_replace('\\', '/', $normalizedAbsolutePath), '/'));

        foreach ($this->patterns() as $pattern) {
            $isDirectoryStyle = str_ends_with($pattern, '/') || 0 === preg_match('/[*?\[]/', $pattern);
            if (!$isDirectoryStyle) {
                continue;
            }

            // at or anywhere under a denied directory: `~/.ssh/sub` is as bad a root as `~/.ssh`
            $needle = strtolower(rtrim($pattern, '/'));
            if (str_contains($folded.'/', '/'.$needle.'/')) {
                return true;
            }
        }

        return false;
    }
}
