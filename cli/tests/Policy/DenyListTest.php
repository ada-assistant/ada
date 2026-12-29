<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\DenyList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DenyListTest extends TestCase
{
    #[DataProvider('deniedPaths')]
    public function testDeniesByDefault(string $relative): void
    {
        $denyList = new DenyList();

        self::assertTrue($denyList->matches('/root/'.$relative, '/root'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedPaths(): iterable
    {
        yield 'dotenv' => ['.env'];
        yield 'git common directory' => ['.git/commondir'];
        yield 'git common directory of a worktree' => ['.git/worktrees/feature/commondir'];
        yield 'submodule config' => ['.git/modules/lib/config'];
        yield 'submodule hook' => ['.git/modules/lib/hooks/pre-commit'];
        yield 'nested repository common directory' => ['vendor/x/.git/commondir'];
        yield 'dotenv variant' => ['.env.local'];
        yield 'pem key' => ['certs/server.pem'];
        yield 'private key extension' => ['keys/app.key'];
        yield 'rsa key' => ['id_rsa'];
        yield 'rsa pub still matches the prefix' => ['id_rsa.pub'];
        yield 'ed25519 key' => ['.ssh/id_ed25519'];
        yield 'git config' => ['.git/config'];
        yield 'npmrc' => ['.npmrc'];
        yield 'pypirc' => ['.pypirc'];
        yield 'netrc' => ['.netrc'];
        yield 'p12 bundle' => ['client.p12'];
        yield 'aws dir' => ['.aws/credentials'];
        yield 'ssh dir nested' => ['project/.ssh/known_hosts'];
        yield 'gnupg dir' => ['.gnupg/secring.gpg'];
        yield 'gh config dir' => ['.config/gh/hosts.yml'];
        yield 'ada credentials dir' => ['.config/ada/credentials.json'];
        yield 'ada state dir' => ['.local/state/ada/audit.jsonl'];
        yield 'git credentials file' => ['.git-credentials'];
        yield 'git hooks dir' => ['.git/hooks/pre-commit'];
        yield 'docker config dir' => ['.docker/config.json'];
        yield 'kube config dir' => ['.kube/config'];
        yield 'gcloud config dir' => ['.config/gcloud/credentials.db'];
        yield 'azure config dir' => ['.azure/accessTokens.json'];
        yield 'cargo credentials' => ['.cargo/credentials'];
        yield 'composer auth' => ['.composer/auth.json'];
        yield 'pgpass' => ['.pgpass'];
        yield 'mysql option file' => ['.my.cnf'];
        yield 'pfx bundle' => ['client.pfx'];
        yield 'java keystore' => ['app.jks'];
        yield 'keepass database' => ['vault.kdbx'];
        yield 'generic credentials file' => ['credentials.json'];
        yield 'bashrc' => ['.bashrc'];
        yield 'zshrc' => ['.zshrc'];
        yield 'gitconfig' => ['.gitconfig'];
        yield 'envrc' => ['.envrc'];
    }

    #[DataProvider('deniedPathsWithDifferentCasing')]
    public function testDeniesRegardlessOfCase(string $relative): void
    {
        $denyList = new DenyList();

        self::assertTrue($denyList->matches('/root/'.$relative, '/root'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedPathsWithDifferentCasing(): iterable
    {
        yield 'uppercase dotenv' => ['.ENV'];
        yield 'mixed-case dotenv variant' => ['.Env.Local'];
        yield 'uppercase pem extension' => ['certs/SERVER.PEM'];
        yield 'uppercase ssh dir' => ['.SSH/id_rsa'];
        yield 'mixed-case ssh dir nested' => ['project/.Ssh/known_hosts'];
        yield 'uppercase aws dir' => ['.AWS/credentials'];
    }

    public function testExtraPatternsAreDeniedRegardlessOfCase(): void
    {
        $denyList = new DenyList(['*.secret']);

        self::assertTrue($denyList->matches('/root/DB.SECRET', '/root'));
    }

    public function testAFileNamedLikeTheGitDirectoryIsDenied(): void
    {
        $root = sys_get_temp_dir().'/ada-denylist-'.bin2hex(random_bytes(4));
        mkdir($root.'/sub', 0o700, true);
        mkdir($root.'/.git');
        file_put_contents($root.'/sub/.git', 'gitdir: ../elsewhere');

        try {
            $denyList = new DenyList();
            self::assertTrue($denyList->matches($root.'/sub/.git', $root));
            self::assertTrue($denyList->matches($root.'/other/.git', $root), 'not there yet: it cannot be written either');
            self::assertFalse($denyList->matches($root.'/.git', $root));
        } finally {
            unlink($root.'/sub/.git');
            rmdir($root.'/sub');
            rmdir($root.'/.git');
            rmdir($root);
        }
    }

    public function testAllowsAnOrdinaryFile(): void
    {
        $denyList = new DenyList();

        self::assertFalse($denyList->matches('/root/src/App.php', '/root'));
    }

    public function testExtraPatternsAreAdditive(): void
    {
        $denyList = new DenyList(['*.secret']);

        self::assertTrue($denyList->matches('/root/db.secret', '/root'));
        self::assertTrue($denyList->matches('/root/.env', '/root')); // default still applies
    }

    public function testRootItselfIsNeverDenied(): void
    {
        $denyList = new DenyList();

        self::assertFalse($denyList->matches('/root', '/root'));
    }

    #[DataProvider('deniedRoots')]
    public function testMatchesAsRootDeniesADenyListedDirectoryUsedAsTheRoot(string $absolutePath): void
    {
        $denyList = new DenyList();

        self::assertTrue($denyList->matchesAsRoot($absolutePath));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedRoots(): iterable
    {
        yield 'ssh dir' => ['/home/alice/.ssh'];
        yield 'aws dir' => ['/home/alice/.aws'];
        yield 'ada config dir' => ['/home/alice/.config/ada'];
        yield 'gnupg dir with trailing slash' => ['/home/alice/.gnupg/'];
        yield 'different case' => ['/home/alice/.SSH'];
        yield 'under the ssh dir' => ['/home/alice/.ssh/sub/dir'];
        yield 'under the aws dir' => ['/home/alice/.aws/sso'];
        yield 'under the gh config' => ['/home/alice/.config/gh/hosts'];
    }

    public function testMatchesAsRootAllowsAnOrdinaryProjectDirectory(): void
    {
        $denyList = new DenyList();

        self::assertFalse($denyList->matchesAsRoot('/home/alice/projects/ada'));
    }

    public function testMatchesAsRootIgnoresFilePatterns(): void
    {
        $denyList = new DenyList();

        // ".env" is a file pattern, not a directory pattern — a directory that happens to be
        // named ".env" is not what this method exists to catch (matches() already refuses
        // anything read from inside it, since ".env" as a root-relative leaf still matches).
        self::assertFalse($denyList->matchesAsRoot('/home/alice/id_rsa'));
    }

    public function testAKeynotePresentationIsNotMistakenForAPrivateKey(): void
    {
        $root = sys_get_temp_dir().'/ada-denylist-'.bin2hex(random_bytes(4));
        mkdir($root.'/.ssh', 0o700, true);
        file_put_contents($root.'/Talk.key', "PK\x03\x04rest of the archive");
        file_put_contents($root.'/server.key', "-----BEGIN PRIVATE KEY-----\n");
        file_put_contents($root.'/.ssh/Talk.key', "PK\x03\x04rest of the archive");
        file_put_contents($root.'/empty.key', '');
        symlink($root.'/Talk.key', $root.'/link.key');

        try {
            $denyList = new DenyList();

            self::assertFalse($denyList->matches($root.'/Talk.key', $root));
            self::assertTrue($denyList->matches($root.'/server.key', $root));
            self::assertTrue($denyList->matches($root.'/.ssh/Talk.key', $root), 'the other patterns still apply');
            self::assertTrue($denyList->matches($root.'/empty.key', $root));
            self::assertTrue($denyList->matches($root.'/link.key', $root));
            self::assertTrue($denyList->matches($root.'/new.key', $root), 'a file that does not exist yet cannot be created');
        } finally {
            foreach (['/link.key', '/Talk.key', '/server.key', '/.ssh/Talk.key', '/empty.key'] as $file) {
                unlink($root.$file);
            }
            rmdir($root.'/.ssh');
            rmdir($root);
        }
    }

    public function testOnlyAFileNamedLikeAKeyIsInspectedForTheKeynoteSignature(): void
    {
        $root = sys_get_temp_dir().'/ada-denylist-'.bin2hex(random_bytes(4));
        mkdir($root);
        foreach (['report.pdf', 'Foo.php', 'Talk.key'] as $name) {
            file_put_contents($root.'/'.$name, "PK\x03\x04rest of the archive");
        }

        $inspected = [];
        $denyList = new DenyList(isPlaceholder: static function (string $path) use (&$inspected): bool {
            $inspected[] = $path;

            return false;
        });

        try {
            $denyList->matches($root.'/report.pdf', $root);
            $denyList->matches($root.'/Foo.php', $root);
            self::assertSame([], $inspected, 'walking a tree must not touch the content of every file');

            self::assertFalse($denyList->matches($root.'/Talk.key', $root));
            self::assertSame([$root.'/Talk.key'], $inspected);
        } finally {
            foreach (['report.pdf', 'Foo.php', 'Talk.key'] as $name) {
                unlink($root.'/'.$name);
            }
            rmdir($root);
        }
    }

    public function testAKeyFileNotDownloadedYetStaysDeniedWithoutBeingRead(): void
    {
        $root = sys_get_temp_dir().'/ada-denylist-'.bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root.'/Talk.key', "PK\x03\x04rest of the archive");

        try {
            $denyList = new DenyList(isPlaceholder: static fn (): bool => true);

            self::assertTrue($denyList->matches($root.'/Talk.key', $root));
        } finally {
            unlink($root.'/Talk.key');
            rmdir($root);
        }
    }

    public function testTheSandboxRegexMatchesProtectedPathsUnderTheRootAtAnyDepthIgnoringCase(): void
    {
        $regexes = (new DenyList())->sandboxRegexes('/work/my app');
        $matches = static function (string $path) use ($regexes): bool {
            foreach ($regexes as $regex) {
                if (1 === preg_match('#'.str_replace('#', '\\#', $regex).'#', $path)) {
                    return true;
                }
            }

            return false;
        };

        foreach (['/work/my app/.env', '/work/my app/sub/.ENV.local', '/work/my app/a/b/key.PEM', '/work/my app/.ssh/id_rsa', '/work/my app/.git/hooks/pre-commit'] as $denied) {
            self::assertTrue($matches($denied), $denied);
        }

        foreach (['/work/my app/readme.md', '/work/my app/src/environment.php', '/other/.env', '/work/my app2/.env', '/etc/ssl/cert.pem'] as $allowed) {
            self::assertFalse($matches($allowed), $allowed);
        }
    }

    public function testTheSandboxRegexCarriesNoBackslashOrQuote(): void
    {
        $regexes = implode('', (new DenyList(['we"ird\\*']))->sandboxRegexes('/wo"rk\\x'));

        self::assertStringNotContainsString('\\', $regexes);
        self::assertStringNotContainsString('"', $regexes);
    }

    public function testExistingMatchesListsProtectedFilesAndDirectoriesWithoutWalkingThem(): void
    {
        $root = sys_get_temp_dir().'/ada-deny-'.bin2hex(random_bytes(4));
        mkdir($root.'/sub', 0o777, true);
        mkdir($root.'/.ssh');
        file_put_contents($root.'/.ssh/id', 'x');
        file_put_contents($root.'/.env', 'x');
        file_put_contents($root.'/sub/cert.pem', 'x');
        file_put_contents($root.'/sub/ok.txt', 'x');

        try {
            $found = (new DenyList())->existingMatches($root);
            self::assertIsArray($found);
            sort($found);
            self::assertSame([$root.'/.env', $root.'/.ssh', $root.'/sub/cert.pem'], $found);
            self::assertNull((new DenyList())->existingMatches($root, limit: 2));
        } finally {
            foreach ([$root.'/.ssh/id', $root.'/.env', $root.'/sub/cert.pem', $root.'/sub/ok.txt'] as $file) {
                @unlink($file);
            }
            @rmdir($root.'/.ssh');
            @rmdir($root.'/sub');
            @rmdir($root);
        }
    }

    public function testTheDefaultsAlsoCoverProjectLevelCredentialsAndShellStartupFiles(): void
    {
        $denyList = new DenyList();

        foreach (['auth.json', 'sub/auth.json', 'id_ecdsa', 'id_dsa.pub', 'infra/terraform.tfstate', '.vault-token', '.s3cfg', '.boto', '.htpasswd', '.zshenv', '.zprofile', '.bash_profile', '.profile', '.git/info/exclude', '.husky/pre-commit'] as $relative) {
            self::assertTrue($denyList->matches('/work/'.$relative, '/work'), $relative);
        }

        self::assertFalse($denyList->matches('/work/src/profile.php', '/work'));
        self::assertFalse($denyList->matches('/work/docs/auth-flow.md', '/work'));
    }

    public function testTheModelsOfAnEnvFileAreNotSecrets(): void
    {
        $denyList = new DenyList();

        foreach (['.env.example', '.env.dist', '.ENV.Sample', 'api/.env.local.example', '.env.template'] as $template) {
            self::assertFalse($denyList->matches('/work/'.$template, '/work'), $template);
        }
        foreach (['.env', '.env.local', '.env.production', '.env.example.local', '.ssh/.env.example'] as $secret) {
            self::assertTrue($denyList->matches('/work/'.$secret, '/work'), $secret);
        }
        self::assertTrue((new DenyList(['.env.example']))->matches('/work/.env.example', '/work'));
    }

    public function testAProjectDockerFolderIsReadableButNotItsCredentials(): void
    {
        $denyList = new DenyList();

        self::assertFalse($denyList->matches('/work/.docker/php/Dockerfile', '/work'));
        self::assertTrue($denyList->matches('/work/.docker/config.json', '/work'));
    }

    public function testTheSandboxRulesKeepAPatternOfTheUserAmongTheOnesNothingOverrides(): void
    {
        $rules = (new DenyList(['.env.example']))->sandboxRules('/work');

        self::assertCount(3, $rules['softened']);
        self::assertContains('^/work/([^/]*/)*([.][eE][nN][vV][.][eE][xX][aA][mM][pP][lL][eE])$', $rules['templates']);
        self::assertContains('^/work/([^/]*/)*([.][eE][nN][vV][.][eE][xX][aA][mM][pP][lL][eE])(/.*)?$', $rules['hard']);
        self::assertNotContains('^/work/([^/]*/)*([.][eE][nN][vV][.][^/]*)(/.*)?$', $rules['hard']);
    }

    public function testAGitConfigIsShownOnlyWhenItHoldsNoCredential(): void
    {
        $file = sys_get_temp_dir().'/ada-gitconfig-'.bin2hex(random_bytes(4));

        try {
            foreach ([
                "[remote \"origin\"]\n\turl = git@github.com:me/repo.git\n" => true,
                "[remote \"origin\"]\n\turl = https://github.com/me/repo.git\n[user]\n\temail = me@example.com\n" => true,
                "[remote \"origin\"]\n\turl = https://me:ghp_abc@github.com/me/repo.git\n" => false,
                "[remote \"origin\"]\n\turl = https://oauth2@gitlab.com/me/repo.git\n" => false,
                "[http \"https://example.com/\"]\n\textraheader = AUTHORIZATION: basic abc\n" => false,
                "[sendemail]\n\tsmtpPass = hunter2\n" => false,
                "[imap]\n\tpass = hunter2\n" => false,
                "[http]\n\tproxy = socks5://me:hunter2@proxy.example:1080\n" => false,
                "[credential]\n\thelper = \"!f() { echo password=ghp_abc; }; f\"\n" => false,
                "[credential]\n\thelper = !/opt/homebrew/bin/gh auth git-credential\n" => true,
                "[remote \"origin\"]\n\turl = ssh://git@example.com:2222/acme/app.git\n" => true,
            ] as $content => $plain) {
                file_put_contents($file, $content);
                self::assertSame($plain, DenyList::holdsNoCredential($file), $content);
            }
        } finally {
            unlink($file);
        }

        self::assertFalse(DenyList::holdsNoCredential($file));
    }
}
