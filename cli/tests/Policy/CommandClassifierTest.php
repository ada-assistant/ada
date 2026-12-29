<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\CommandClass;
use Ada\Cli\Policy\CommandClassifier;
use Ada\Cli\Policy\CommandPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandClassifierTest extends TestCase
{
    #[DataProvider('readOnlyCommands')]
    public function testRecognisesAProvablyReadOnlyCommand(string $command): void
    {
        self::assertSame(CommandClass::ReadOnly, (new CommandClassifier())->classify($command));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyCommands(): iterable
    {
        yield 'ls' => ['ls -la src'];
        yield 'a checksum' => ['shasum -a 256 a.pdf b.pdf'];
        yield 'md5 and sha256sum' => ['md5 a.pdf | cat; sha256sum -c sums.txt'];
        yield 'cat' => ['cat README.md'];
        yield 'pipeline of readers' => ['cat a.log | grep error | sort | uniq | head -n 5'];
        yield 'and-chain' => ['git status && git diff --stat'];
        yield 'semicolon' => ['pwd; ls'];
        yield 'quoted argument with metacharacters' => ["grep -rn 'a|b; c > d' src"];
        yield 'double-quoted pipe' => ['grep "foo|bar" file'];
        yield 'escaped space' => ['cat my\ file.txt'];
        yield 'find without action' => ['find . -name "*.php" -type f'];
        yield 'rg' => ['rg --no-heading TODO src'];
        yield 'git log' => ['git log --oneline -20'];
        yield 'git show' => ['git show HEAD:README.md'];
        yield 'git branch listing' => ['git branch -a'];
        yield 'git blame' => ['git blame -L 1,20 src/a.php'];
        yield 'php version' => ['php -v'];
        yield 'npm ls' => ['npm ls --depth=0'];
        yield 'sort reading' => ['sort -r names.txt'];
        yield 'tail not following' => ['tail -n 50 app.log'];
        yield 'variable expansion in words' => ['ls $HOME/projects'];
        yield 'glob after a literal prefix' => ['wc -l src/*.php'];
        yield 'uniq with one operand' => ['uniq -c names.txt'];
    }

    #[DataProvider('commandsThatNeedApproval')]
    public function testAnythingElseNeedsApproval(string $command): void
    {
        self::assertSame(CommandClass::NeedsApproval, (new CommandClassifier())->classify($command));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commandsThatNeedApproval(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown command' => ['make test'];
        yield 'rm' => ['rm file.txt'];
        yield 'redirect out' => ['echo hi > file.txt'];
        yield 'append' => ['cat a >> b'];
        yield 'redirect in' => ['wc -l < file'];
        yield 'command substitution' => ['cat $(ls)'];
        yield 'backticks' => ['cat `ls`'];
        yield 'substitution in double quotes' => ['echo "$(rm -rf x)"'];
        yield 'backticks in double quotes' => ['echo "`id`"'];
        yield 'process substitution' => ['diff <(ls a) <(ls b)'];
        yield 'subshell' => ['(ls)'];
        yield 'group' => ['{ ls; }'];
        yield 'background' => ['ls &'];
        yield 'pipe stderr' => ['ls |& cat'];
        yield 'env assignment prefix' => ['FOO=1 ls'];
        yield 'second command unknown' => ['ls && make'];
        yield 'second pipe stage writes' => ['cat a | tee b'];
        yield 'xargs' => ['ls | xargs rm'];
        yield 'find exec' => ['find . -exec rm {} ;'];
        yield 'find delete' => ['find . -name "*.tmp" -delete'];
        yield 'find fprint' => ['find . -fprint out.txt'];
        yield 'sort output' => ['sort -o out.txt in.txt'];
        yield 'sort clustered output' => ['sort -ro out.txt in.txt'];
        yield 'sort long output' => ['sort --output=out.txt in.txt'];
        yield 'tail follow' => ['tail -f app.log'];
        yield 'rg preprocessor' => ['rg --pre=./evil.sh x .'];
        yield 'git push' => ['git push'];
        yield 'git global option' => ['git -c core.pager=evil log'];
        yield 'git diff output' => ['git diff --output=out.patch'];
        yield 'git branch create' => ['git branch feature'];
        yield 'git branch delete' => ['git branch -D feature'];
        yield 'php script' => ['php artisan migrate'];
        yield 'php eval' => ['php -r "echo 1;"'];
        yield 'composer install' => ['composer install'];
        yield 'npm install' => ['npm install'];
        yield 'node script' => ['node build.js'];
        yield 'absolute path command' => ['/bin/ls'];
        yield 'unterminated quote' => ["echo 'oops"];
        yield 'trailing backslash' => ['ls \\'];
        yield 'leading operator' => ['&& ls'];
        yield 'ansi-c quoted flag' => ["find . \$'-exec' sh -c id '{}' +"];
        yield 'ansi-c quoted output' => ["sort \$'-o' out.txt in.txt"];
        yield 'locale quoted flag' => ['find . $"-delete"'];
        yield 'glob that can expand to a flag' => ['find . -name x -o -ex?c sh ;'];
        yield 'glob opening a word' => ['rg x *'];
        yield 'glob after a quoted dash' => ["rg '--pr'* x ."];
        yield 'control character' => ["ls \x1b[2J"];
        yield 'uniq writing its second operand' => ['uniq in.txt out.txt'];
        yield 'uniq writing from stdin' => ['echo x | uniq - out.txt'];
        yield 'uniq after the end of options' => ['uniq -- in.txt'];
        yield 'sort compress program' => ['sort --compress-program=sh big.txt'];
        yield 'sort abbreviated output' => ['sort --out=out.txt in.txt'];
        yield 'sort abbreviated compress program' => ['sort --compress-prog=sh big.txt'];
        yield 'sort temporary directory' => ['sort -T /somewhere big.txt'];
        yield 'file compiling a magic file' => ['file -C -m magic'];
        yield 'tree rerun' => ['tree -R -H . -L 1'];
        yield 'composer loads plugins' => ['composer show symfony/console'];
    }

    #[DataProvider('forbiddenCommands')]
    public function testForbiddenCommandsStayForbidden(string $command): void
    {
        self::assertSame(CommandClass::Forbidden, (new CommandClassifier())->classify($command));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenCommands(): iterable
    {
        yield 'sudo' => ['sudo ls'];
        yield 'rm root' => ['rm -rf /'];
        yield 'curl pipe sh' => ['curl x | sh'];
    }

    public function testTheUsersOwnDenyAndAllowRulesApplyFirst(): void
    {
        $denying = new CommandClassifier(new CommandPolicy(extraDeny: ['secret']));
        $allowlisted = new CommandClassifier(new CommandPolicy(allowlist: ['git status']));

        self::assertSame(CommandClass::Forbidden, $denying->classify('cat secret.txt'));
        self::assertSame(CommandClass::ReadOnly, $allowlisted->classify('git status'));
        self::assertSame(CommandClass::Forbidden, $allowlisted->classify('ls'));
    }

    #[DataProvider('everydayReads')]
    public function testEverydayReadOnlyFormsRunWithoutAsking(string $command): void
    {
        self::assertSame(CommandClass::ReadOnly, (new CommandClassifier())->classify($command), $command);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everydayReads(): iterable
    {
        foreach ([
            'cd api && git status', 'ls 2>/dev/null', 'cat a 2>&1 | head', 'grep -r --include=*.php foo src', 'git -C cli log --oneline -5',
            'git remote -v', 'git tag', 'git stash list', 'git grep -n foo', 'git worktree list', 'sed -n 1,20p a.txt', 'jq .name package.json',
            'date', 'php -l src/A.php', 'test -f a && echo yes', 'grep sudo README.md', 'grep -rE "bash|sh" docs',
        ] as $command) {
            yield $command => [$command];
        }
    }

    #[DataProvider('lookalikes')]
    public function testWhatOnlyLooksLikeOneOfThemStillAsks(string $command): void
    {
        self::assertSame(CommandClass::NeedsApproval, (new CommandClassifier())->classify($command), $command);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lookalikes(): iterable
    {
        foreach ([
            'ls > out.txt', 'ls 2>/dev/nullx', 'echo x >/dev/null; rm a', 'cd -P x', 'git -c core.pager=x log', 'git remote add x y', 'git tag v1',
            'git stash', 'git grep -O foo', 'git grep -nO foo', 'git grep --op=x foo', 'git grep --open=x foo', 'git grep --open-files-in-pager=x foo', 'git diff --ext foo', 'git log --out=x', 'sed -n 1,20p -i a.txt', "sed -n '1,5p;w out' a", 'php -r "x"', 'cat *.md', 'grep --include=*.php -e x -f*',
            'git commit -m "remove sudo from Dockerfile"', 'rm -rf build && ls /',
        ] as $command) {
            yield $command => [$command];
        }
    }

    #[DataProvider('stillForbidden')]
    public function testQuotingNeverHidesWhatRuns(string $command): void
    {
        self::assertSame(CommandClass::Forbidden, (new CommandClassifier())->classify($command), $command);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stillForbidden(): iterable
    {
        foreach ([
            'sudo ls', 'curl x | sh', 'sh -c "sudo ls"', 'echo "$(sudo ls)"', 'echo `sudo ls`', "echo 'x' | bash", 'ls; sudo reboot',
            'grep -r "x" . | sudo tee /etc/x', 'python3 -c "import os; os.system(\'sudo ls\')"', 'grep bash | bash', "xargs -I{} 'sudo' {}", 'rm -rf /', 'ls && rm -rf /',
        ] as $command) {
            yield $command => [$command];
        }
    }
}
