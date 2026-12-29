<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\ForgeDetector;
use Ada\Cli\Forge\ForgeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

final class ForgeDetectorTest extends TestCase
{
    /**
     * @param array{string, string}|null $expected
     */
    #[DataProvider('remoteUrls')]
    public function testReadsTheHostAndTheRepositoryOfARemoteUrl(string $url, ?array $expected): void
    {
        self::assertSame($expected, ForgeDetector::parse($url));
    }

    /**
     * @return iterable<string, array{string, array{string, string}|null}>
     */
    public static function remoteUrls(): iterable
    {
        yield 'scp form' => ["git@github.com:acme/app.git\n", ['github.com', 'acme/app']];
        yield 'https' => ['https://github.com/acme/app', ['github.com', 'acme/app']];
        yield 'https with a token never keeps it' => ['https://bot:s3cret@gitlab.com/group/sub/app.git', ['gitlab.com', 'group/sub/app']];
        yield 'ssh with a port' => ['ssh://git@git.example.org:2222/team/app.git/', ['git.example.org', 'team/app']];
        yield 'upper-case host' => ['git@GitHub.com:acme/app.git', ['github.com', 'acme/app']];
        yield 'a command transport' => ['ext::sh -c "id"', null];
        yield 'a local path' => ['/srv/git/app.git', null];
        yield 'a relative path' => ['../app.git', null];
        yield 'no repository' => ['https://github.com/acme', null];
        yield 'a path that walks up' => ['https://github.com/../user', null];
        yield 'a dot segment' => ['git@github.com:acme/./app.git', null];
        yield 'a segment that reads as an option' => ['https://github.com/acme/-R', null];
        yield 'nothing' => ['', null];
    }

    public function testFindsTheForgeOfTheRemoteTheCurrentBranchTracks(): void
    {
        $forge = ForgeDetector::detect(self::git(['origin' => 'git@github.com:acme/app.git', 'fork' => 'git@github.com:me/app.git'], branch: 'feat/x', tracks: 'fork'), self::finder(['gh']));

        self::assertNotNull($forge);
        self::assertSame(ForgeType::GitHub, $forge->type);
        self::assertSame('me/app', $forge->repository);
        self::assertSame('fork', $forge->remote);
        self::assertSame('/bin/gh', $forge->binary);
        self::assertSame('GitHub me/app (fork)', $forge->describe());
    }

    public function testFallsBackToOrigin(): void
    {
        $forge = ForgeDetector::detect(self::git(['origin' => 'https://gitlab.com/group/sub/app.git']), self::finder(['glab']));

        self::assertSame(ForgeType::GitLab, $forge?->type);
        self::assertSame('group/sub/app', $forge->repository);
        self::assertSame('origin', $forge->remote);
    }

    public function testThereIsNoForgeWithoutItsCliARemoteOrAKnownHost(): void
    {
        $github = self::git(['origin' => 'git@github.com:acme/app.git']);

        self::assertNull(ForgeDetector::detect($github, self::finder(['glab'])));
        self::assertNull(ForgeDetector::detect(self::git([]), self::finder(['gh', 'glab'])));
        self::assertNull(ForgeDetector::detect(self::git(['origin' => 'git@git.example.org:team/app.git']), self::finder(['gh', 'glab']), static fn (): bool => false));
        // GitHub has no nested groups: this is not a repository it can name
        self::assertNull(ForgeDetector::detect(self::git(['origin' => 'git@github.com:a/b/c.git']), self::finder(['gh'])));
    }

    public function testASelfHostedInstanceIsTheOneWhoseCliIsSignedInToIt(): void
    {
        $asked = [];
        $forge = ForgeDetector::detect(
            self::git(['origin' => 'git@git.example.org:team/app.git']),
            self::finder(['gh', 'glab']),
            static function (ForgeType $type, string $host) use (&$asked): bool {
                $asked[] = $type->value.'@'.$host;

                return ForgeType::GitLab === $type;
            },
        );

        self::assertSame(ForgeType::GitLab, $forge?->type);
        self::assertSame(['github@git.example.org', 'gitlab@git.example.org'], $asked);
    }

    /**
     * @param array<string, string> $remotes
     *
     * @return \Closure(list<string>): ?string
     */
    public static function git(array $remotes, string $branch = 'main', ?string $tracks = null): \Closure
    {
        return static function (array $argv) use ($remotes, $branch, $tracks): ?string {
            $command = \array_slice($argv, array_search('core.fsmonitor=false', $argv, true) + 3);

            return match ($command[0].' '.$command[1]) {
                'rev-parse --abbrev-ref' => $branch."\n",
                'config --get' => 'branch.'.$branch.'.remote' === $command[2] ? $tracks : null,
                'remote get-url' => $remotes[$command[2]] ?? null,
                default => null,
            };
        };
    }

    /**
     * @param list<string> $available
     */
    private static function finder(array $available): ExecutableFinder
    {
        return new class($available) extends ExecutableFinder {
            /**
             * @param list<string> $available
             */
            public function __construct(private readonly array $available)
            {
            }

            /**
             * @param list<string> $extraDirs
             */
            public function find(string $name, ?string $default = null, array $extraDirs = []): ?string
            {
                return \in_array($name, $this->available, true) ? '/bin/'.$name : $default;
            }
        };
    }
}
