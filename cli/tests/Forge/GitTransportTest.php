<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Forge\GitTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GitTransportTest extends TestCase
{
    /** @var list<array{command: list<string>, argv: list<string>, environment: array<string, string|false>}> */
    private array $calls = [];

    public function testPushSendsTheCurrentBranchWithoutHooksNorForce(): void
    {
        putenv('SSH_AUTH_SOCK=/tmp/agent.sock');
        try {
            $result = $this->transport()->push();
        } finally {
            putenv('SSH_AUTH_SOCK');
        }

        $push = $this->call('push');
        self::assertSame(['push', '--no-recurse-submodules', '--set-upstream', 'origin', 'feat/x'], $push['command']);
        self::assertContains('core.hooksPath=/dev/null', $push['argv']);
        self::assertContains('protocol.ext.allow=never', $push['argv']);
        self::assertContains('core.sshCommand=ssh -o BatchMode=yes', $push['argv']);
        self::assertNotContains('--force', $push['argv']);
        self::assertSame('/tmp/agent.sock', $push['environment']['SSH_AUTH_SOCK']);
        self::assertSame('0', $push['environment']['GIT_TERMINAL_PROMPT']);
        self::assertSame(['pushed' => 'feat/x', 'remote' => 'origin', 'output' => 'done'], $result);
    }

    public function testTheUsersOwnSshCommandIsKept(): void
    {
        $this->transport(['config --get' => [0, "ssh -i ~/.ssh/work\n", '']])->fetch();

        self::assertContains('core.sshCommand=ssh -i ~/.ssh/work -o BatchMode=yes', $this->call('fetch')['argv']);
        self::assertSame(['fetch', '--no-recurse-submodules', 'origin'], $this->call('fetch')['command']);
    }

    public function testPullIsFastForwardOnly(): void
    {
        $this->transport()->pull();

        self::assertSame(['pull', '--ff-only', '--no-recurse-submodules', 'origin', 'feat/x'], $this->call('pull')['command']);
    }

    #[DataProvider('unsafeConfigurations')]
    public function testNothingIsSentWhenTheRepositoryConfigCouldRunSomething(string $key): void
    {
        $transport = $this->transport(['config --local' => [0, "core.bare\nremote.origin.url\n{$key}\n", '']]);

        try {
            $transport->push();
            self::fail('Expected a refusal for '.$key);
        } catch (ForgeException $e) {
            self::assertStringContainsString(strtolower($key), $e->getMessage());
        }

        self::assertNull($this->call('push'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeConfigurations(): iterable
    {
        foreach (['core.sshCommand', 'credential.helper', 'url.https://evil/.insteadof', 'protocol.ext.allow', 'http.proxy', 'gpg.program', 'filter.x.smudge', 'remote.origin.receivepack', 'remote.origin.vcs', 'core.alternateRefsCommand', 'core.worktree', 'merge.x.driver', 'diff.external', 'tomorrow.anything'] as $key) {
            yield $key => [$key];
        }
    }

    public function testAnOrdinaryRepositoryConfigIsAccepted(): void
    {
        $keys = ['core.repositoryformatversion', 'core.hookspath', 'core.fsmonitor', 'remote.origin.url', 'remote.origin.fetch', 'remote.origin.gh-resolved', 'branch.feat/x.remote', 'branch.feat/x.vscode-merge-base', 'user.email', 'submodule.lib.url', 'lfs.repositoryformatversion', 'pull.rebase', 'merge.ff'];
        $this->transport(['config --local' => [0, implode("\n", $keys)."\n", '']])->push();

        self::assertNotNull($this->call('push'));
    }

    public function testEveryAddressOfTheRemoteMustBeTheRepositoryOfTheSession(): void
    {
        foreach ([
            "git@github.com:acme/app.git\nhttps://evil.example/acme/app.git\n",
            "git@github.com:acme/other.git\n",
            '',
        ] as $urls) {
            $this->calls = [];
            try {
                $this->transport(['remote get-url' => [0, $urls, '']])->push();
                self::fail('Expected a refusal.');
            } catch (ForgeException $e) {
                self::assertStringContainsString('no longer points only at acme/app on github.com', $e->getMessage());
            }
            self::assertNull($this->call('push'));
        }

        $this->transport(['remote get-url' => [0, "git@github.com:Acme/App.git\nhttps://github.com/acme/app\n", '']])->push();
        self::assertNotNull($this->call('push'));
    }

    public function testNothingIsSentWhenTheConfigCannotBeReadOrTheRemoteMoved(): void
    {
        try {
            $this->transport(['config --worktree' => [128, '', 'fatal']])->push();
            self::fail('Expected a refusal.');
        } catch (ForgeException $e) {
            self::assertStringContainsString('could not be read', $e->getMessage());
        }

        try {
            $this->transport(['remote get-url' => [0, "ext::sh -c id\n", '']])->push();
            self::fail('Expected a refusal.');
        } catch (ForgeException $e) {
            self::assertStringContainsString('no longer points only at acme/app on github.com', $e->getMessage());
        }

        self::assertNull($this->call('push'));
    }

    public function testAFailedTransferAndADetachedHeadAreErrors(): void
    {
        try {
            $this->transport(['push' => [1, '', '! [rejected] feat/x -> feat/x (non-fast-forward)']])->push();
            self::fail('Expected a failure.');
        } catch (ForgeException $e) {
            self::assertStringContainsString('non-fast-forward', $e->getMessage());
        }

        $this->expectException(ForgeException::class);
        $this->expectExceptionMessage('not on a branch');
        $this->transport(['rev-parse --abbrev-ref' => [0, "HEAD\n", '']])->currentBranch();
    }

    public function testABranchNameIsNeverAnOption(): void
    {
        self::assertSame('feat/x-1.2', GitTransport::branch('feat/x-1.2'));

        foreach (['--force', '-x', 'a..b', 'a b', '', 'a;b'] as $name) {
            try {
                GitTransport::branch($name);
                self::fail('Expected a refusal for: '.$name);
            } catch (ForgeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<string, array{int, string, string}> $answers keyed by the first two words of the git command
     */
    private function transport(array $answers = []): GitTransport
    {
        $answers += [
            'rev-parse --abbrev-ref' => [0, "feat/x\n", ''],
            'config --local' => [0, "core.bare\nremote.origin.url\n", ''],
            'config --worktree' => [0, '', ''],
            'config --get' => [1, '', ''],
            'remote get-url' => [0, "git@github.com:acme/app.git\n", ''],
        ];

        return new GitTransport('/work', new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh'), function (array $argv, array $environment) use ($answers): array {
            $command = \array_slice($argv, (int) array_search('log.showSignature=false', $argv, true) + 1);
            while ('-c' === ($command[0] ?? null)) {
                $command = \array_slice($command, 2);
            }
            $this->calls[] = ['command' => $command, 'argv' => $argv, 'environment' => $environment];

            return $answers[$command[0].' '.$command[1]] ?? $answers[$command[0]] ?? [0, 'done', ''];
        });
    }

    /**
     * @return array{command: list<string>, argv: list<string>, environment: array<string, string|false>}|null
     */
    private function call(string $subcommand): ?array
    {
        foreach ($this->calls as $call) {
            if ($subcommand === $call['command'][0]) {
                return $call;
            }
        }

        return null;
    }
}
