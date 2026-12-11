<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\FileMentions;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class FileMentionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private PathGuard $guard;

    protected function setUp(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/src');
        mkdir($this->root.'/my dir');
        file_put_contents($this->root.'/src/Foo.php', '<?php');
        file_put_contents($this->root.'/my dir/a b.txt', 'x');
        file_put_contents($this->root.'/.env', 'SECRET=1');
        $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
    }

    public function testResolvesExistingPathsAndSkipsTheRest(): void
    {
        self::assertSame(['src/Foo.php', 'src'], FileMentions::resolve('see @src/Foo.php and @src, not @nope.txt', $this->guard));
    }

    public function testEscapedSpacesAreOneMention(): void
    {
        self::assertSame(['my dir/a b.txt'], FileMentions::resolve('open @my\ dir/a\ b.txt now', $this->guard));
    }

    public function testAnAtInsideAWordIsNotAMention(): void
    {
        self::assertSame([], FileMentions::resolve('mail loic@src or a@src/Foo.php', $this->guard));
    }

    public function testTrailingPunctuationEndsTheSentenceNotTheName(): void
    {
        self::assertSame(['src/Foo.php'], FileMentions::resolve('look at (@src/Foo.php).', $this->guard));
        self::assertSame(['src/Foo.php'], FileMentions::resolve('look at @src/Foo.php.', $this->guard));
    }

    public function testPathsOutsideTheRootAndDeniedOnesAreRefused(): void
    {
        self::assertSame([], FileMentions::resolve('@../outside @/etc/passwd @.env', $this->guard));
    }

    public function testDuplicatesAreListedOnce(): void
    {
        self::assertSame(['src/Foo.php'], FileMentions::resolve('@src/Foo.php @src/Foo.php', $this->guard));
    }

    public function testTheNoteListsThePaths(): void
    {
        self::assertSame('Files mentioned: a, b', FileMentions::note(['a', 'b']));
        self::assertNull(FileMentions::note([]));
    }

    public function testLastTokenIsTheMentionTheLineEndsOn(): void
    {
        self::assertSame('Fo', FileMentions::lastToken('look @Fo'));
        self::assertSame('', FileMentions::lastToken('@'));
        self::assertSame('my d', FileMentions::lastToken('@my\ d'));
        self::assertNull(FileMentions::lastToken('look @Foo '));
        self::assertNull(FileMentions::lastToken('mail a@b'));
        self::assertNull(FileMentions::lastToken('hello'));
    }

    public function testReplaceLastTokenEscapesAndTerminates(): void
    {
        self::assertSame('see @my\ dir/a\ b.txt ', FileMentions::replaceLastToken('see @my', 'my dir/a b.txt', false));
        self::assertSame('see @src/', FileMentions::replaceLastToken('see @s', 'src', true));
    }
}
