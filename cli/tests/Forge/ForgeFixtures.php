<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Forge\GitTransport;

final class ForgeFixtures
{
    public static function github(): Forge
    {
        return new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh');
    }

    /**
     * A transport on a healthy repository whose current branch is `$branch`.
     *
     * @param list<list<string>> $commands filled with every git command run, without its options
     */
    public static function transport(array &$commands, string $branch = 'feat/x'): GitTransport
    {
        return new GitTransport('/work', self::github(), static function (array $argv) use (&$commands, $branch): array {
            $command = \array_slice($argv, (int) array_search('log.showSignature=false', $argv, true) + 1);
            while ('-c' === ($command[0] ?? null)) {
                $command = \array_slice($command, 2);
            }
            $commands[] = $command;

            return match ($command[0].' '.$command[1]) {
                'rev-parse --abbrev-ref' => [0, $branch."\n", ''],
                'config --get' => [1, '', ''],
                'config --local', 'config --worktree' => [0, "core.bare\n", ''],
                'remote get-url' => [0, "git@github.com:acme/app.git\n", ''],
                default => [0, 'done', ''],
            };
        });
    }
}
