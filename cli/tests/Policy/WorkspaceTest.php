<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Policy\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkspaceTest extends TestCase
{
    public function testOpenResolvesARealDirectory(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-workspace-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $workspace = Workspace::open($dir);

            self::assertSame(realpath($dir), $workspace->root);
        } finally {
            rmdir($dir);
        }
    }

    public function testOpenRejectsANonDirectory(): void
    {
        $this->expectException(PolicyException::class);

        Workspace::open(sys_get_temp_dir().'/ada-cli-does-not-exist-'.bin2hex(random_bytes(4)));
    }

    public function testOpenRejectsHomeByDefault(): void
    {
        $home = getenv('HOME');
        self::assertIsString($home, 'This test requires HOME to be set.');

        $this->expectException(PolicyException::class);

        Workspace::open($home);
    }

    public function testOpenRejectsTheRealPathOfAHomeThatIsASymlink(): void
    {
        $base = sys_get_temp_dir().'/ada-home-'.bin2hex(random_bytes(4));
        mkdir($base.'/real', 0o777, true);
        symlink($base.'/real', $base.'/link');
        $previous = getenv('HOME');
        putenv('HOME='.$base.'/link');

        try {
            $this->expectException(PolicyException::class);
            Workspace::open($base.'/real');
        } finally {
            false === $previous ? putenv('HOME') : putenv('HOME='.$previous);
            unlink($base.'/link');
            rmdir($base.'/real');
            rmdir($base);
        }
    }

    public function testOpenAllowsHomeWithFlag(): void
    {
        $home = getenv('HOME');
        self::assertIsString($home);
        if ('/root' === $home) {
            self::markTestSkipped('The home of root is a system directory, refused whatever the flag.');
        }

        $workspace = Workspace::open($home, allowHome: true);

        self::assertSame(realpath($home), $workspace->root);
    }

    public function testOpenRejectsFilesystemRoot(): void
    {
        $this->expectException(PolicyException::class);

        Workspace::open('/');
    }

    #[DataProvider('systemDirectories')]
    public function testOpenRejectsSystemDirectoriesEvenWithAllowHome(string $path): void
    {
        if (!is_dir($path)) {
            self::markTestSkipped(\sprintf('"%s" does not exist on this machine.', $path));
        }

        $this->expectException(PolicyException::class);

        Workspace::open($path, allowHome: true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function systemDirectories(): iterable
    {
        yield 'etc' => ['/etc'];
        yield 'var' => ['/var'];
        yield 'usr' => ['/usr'];
    }

    public function testOpenRejectsADenyListedDirectoryUsedAsRootEvenWithAllowHome(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-workspace-'.bin2hex(random_bytes(4)).'/.ssh';
        mkdir($dir, recursive: true);

        try {
            $this->expectException(PolicyException::class);

            Workspace::open($dir, allowHome: true, denyList: new DenyList());
        } finally {
            rmdir($dir);
            rmdir(\dirname($dir));
        }
    }

    public function testOpenAllowsAnOrdinaryDirectoryWithADenyListPassed(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-workspace-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $workspace = Workspace::open($dir, denyList: new DenyList());

            self::assertSame(realpath($dir), $workspace->root);
        } finally {
            rmdir($dir);
        }
    }

    public function testOpenReadOnlyMakesTheWholeFilesystemThePerimeterAndTheGivenPathTheBase(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-workspace-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $workspace = Workspace::openReadOnly($dir, new DenyList());

            self::assertSame('/', $workspace->root);
            self::assertSame(realpath($dir), $workspace->base);
            self::assertTrue($workspace->readOnly);
        } finally {
            rmdir($dir);
        }
    }

    public function testOpenReadOnlyAcceptsTheFilesystemRootAndHome(): void
    {
        self::assertSame('/', Workspace::openReadOnly('/', new DenyList())->base);
        self::assertSame(rtrim((string) realpath((string) getenv('HOME')), '/'), Workspace::openReadOnly((string) getenv('HOME'), new DenyList())->base);
    }

    public function testOpenReadOnlyStillRefusesACredentialDirectory(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-workspace-'.bin2hex(random_bytes(4)).'/.ssh';
        mkdir($dir, recursive: true);

        try {
            $this->expectException(PolicyException::class);

            Workspace::openReadOnly($dir, new DenyList());
        } finally {
            rmdir($dir);
            rmdir(\dirname($dir));
        }
    }

    public function testOpenReadOnlyRejectsANonDirectory(): void
    {
        $this->expectException(PolicyException::class);

        Workspace::openReadOnly(sys_get_temp_dir().'/ada-cli-does-not-exist-'.bin2hex(random_bytes(4)));
    }
}
