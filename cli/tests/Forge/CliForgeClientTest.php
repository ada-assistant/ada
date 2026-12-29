<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\CliForgeClient;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\ForgeType;
use PHPUnit\Framework\TestCase;

final class CliForgeClientTest extends TestCase
{
    public function testARequestIsAnArgvOfFixedFlagsAndTheBodyTravelsOnStandardInput(): void
    {
        $calls = [];
        $client = $this->client($calls);

        $client->request('GET', 'repos/acme/app/pulls', ['head' => 'acme:feat/x', 'state' => 'all']);
        $client->request('POST', 'repos/acme/app/issues', [], ['title' => '--repo evil/other', 'body' => "a\n-b"]);
        $client->request('GET', 'repos/acme/app/pulls/3', [], null, 'application/vnd.github.diff');

        self::assertSame(['/bin/gh', 'api', '--hostname', 'github.com', '--method', 'GET', 'repos/acme/app/pulls?head=acme%3Afeat%2Fx&state=all'], $calls[0]['argv']);
        self::assertNull($calls[0]['input']);

        self::assertSame(['/bin/gh', 'api', '--hostname', 'github.com', '--method', 'POST', '--input', '-', 'repos/acme/app/issues'], $calls[1]['argv']);
        self::assertSame(['title' => '--repo evil/other', 'body' => "a\n-b"], json_decode((string) $calls[1]['input'], true));

        self::assertSame(['--header', 'Accept: application/vnd.github.diff'], \array_slice($calls[2]['argv'], 6, 2));
    }

    public function testOnlyTheForgeClientGetsTheTokenVariables(): void
    {
        putenv('GH_TOKEN=ghp_test');
        putenv('ADA_TOKEN=ada_test');
        try {
            $environment = CliForgeClient::environment('github.com');
        } finally {
            putenv('GH_TOKEN');
            putenv('ADA_TOKEN');
        }

        self::assertSame('ghp_test', $environment['GH_TOKEN']);
        self::assertFalse($environment['ADA_TOKEN']);
        self::assertSame('1', $environment['GH_PROMPT_DISABLED']);
    }

    public function testATokenOfTheEnvironmentOnlyGoesToTheHostItWasMadeFor(): void
    {
        putenv('GH_TOKEN=ghp_test');
        putenv('GH_ENTERPRISE_TOKEN=ghe_test');
        putenv('GITLAB_TOKEN=glpat_test');
        putenv('GITLAB_HOST=https://gitlab.acme.example');
        putenv('GH_HOST=github.acme.example');
        try {
            $public = CliForgeClient::environment('gitlab.com');
            $own = CliForgeClient::environment('gitlab.acme.example');
            $foreign = CliForgeClient::environment('gitlab.some-vendor.example');
            $enterprise = CliForgeClient::environment('github.acme.example');
            $lookalike = CliForgeClient::environment('github.evil.example');
        } finally {
            foreach (['GH_TOKEN', 'GH_ENTERPRISE_TOKEN', 'GITLAB_TOKEN', 'GITLAB_HOST', 'GH_HOST'] as $name) {
                putenv($name);
            }
        }

        self::assertSame('glpat_test', $public['GITLAB_TOKEN']);
        self::assertSame('glpat_test', $own['GITLAB_TOKEN']);
        self::assertSame('ghe_test', $enterprise['GH_ENTERPRISE_TOKEN']);
        foreach ([$foreign, $lookalike] as $environment) {
            foreach (['GH_TOKEN', 'GH_ENTERPRISE_TOKEN', 'GITLAB_TOKEN'] as $name) {
                self::assertEmpty($environment[$name] ?? false, $name);
            }
        }
    }

    public function testAFailureSaysWhatTheForgeAnsweredAndHowToSignIn(): void
    {
        $calls = [];
        $notFound = $this->client($calls, [1, '{"message":"Not Found"}', "gh: Not Found (HTTP 404)\nmore"]);
        $signedOut = $this->client($calls, [4, '', 'To get started with GitHub CLI, please run:  gh auth login']);

        try {
            $notFound->request('GET', 'repos/acme/app/pulls/9');
            self::fail('Expected a failure.');
        } catch (ForgeException $e) {
            self::assertSame('GitHub: gh: Not Found (HTTP 404)', $e->getMessage());
        }

        try {
            $signedOut->request('GET', 'repos/acme/app/pulls');
            self::fail('Expected a failure.');
        } catch (ForgeException $e) {
            self::assertStringContainsString('`gh auth login --hostname github.com`', $e->getMessage());
        }

        $gitlab = new CliForgeClient(
            new Forge(ForgeType::GitLab, 'gitlab.com', 'group/app', 'origin', '/bin/glab'),
            static fn (): array => [1, '', "          \n   ERROR  \n          \n  Unauthenticated.      \n"],
        );

        $this->expectException(ForgeException::class);
        $this->expectExceptionMessage('GitLab: Unauthenticated. — the user must sign in first, in their own terminal: `glab auth login --hostname gitlab.com`.');
        $gitlab->request('GET', 'projects/group%2Fapp/issues');
    }

    /**
     * @param list<array{argv: list<string>, input: ?string}> $calls
     * @param array{int, string, string}                      $answer
     */
    private function client(array &$calls, array $answer = [0, '[]', '']): CliForgeClient
    {
        return new CliForgeClient(
            new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh'),
            static function (array $argv, ?string $input) use (&$calls, $answer): array {
                $calls[] = ['argv' => $argv, 'input' => $input];

                return $answer;
            },
        );
    }
}
