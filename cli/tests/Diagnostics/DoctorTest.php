<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Diagnostics;

use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Diagnostics\Doctor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class DoctorTest extends TestCase
{
    private string|false $previousConfigHome = false;
    private string|false $previousStateHome = false;

    protected function setUp(): void
    {
        $this->previousConfigHome = getenv('XDG_CONFIG_HOME');
        $this->previousStateHome = getenv('XDG_STATE_HOME');
    }

    protected function tearDown(): void
    {
        false === $this->previousConfigHome ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME='.$this->previousConfigHome);
        false === $this->previousStateHome ? putenv('XDG_STATE_HOME') : putenv('XDG_STATE_HOME='.$this->previousStateHome);
    }

    public function testTheMarkdownReportListsEveryCheckAndNote(): void
    {
        $markdown = $this->makeDoctor()->report()->toMarkdown();

        self::assertStringContainsString('- ✓ ext-sodium loaded', $markdown);
        self::assertStringContainsString('PHP '.\PHP_VERSION.' (source)', $markdown);
        self::assertStringContainsString('Not logged in', $markdown);
        self::assertStringContainsString('Workspace root here:', $markdown);
        self::assertStringContainsString('Personal instructions: ', $markdown);
        self::assertStringContainsString('Shell sandbox:', $markdown);
    }

    /**
     * The overall verdict is not asserted here: Doctor's stty/tty check reads the
     * process's own real \STDOUT, which is a terminal or not depending on how the test runner
     * itself was invoked (an interactive `vendor/bin/phpunit` vs. a redirected `composer tests`) —
     * not something CommandTester's in-memory output buffer controls. The checks this test can
     * make deterministic (extensions, writable directories) are asserted directly on the printed
     * report lines instead.
     */
    public function testReportsEachCheckWhenTheEnvironmentIsHealthy(): void
    {
        $configHome = $this->isolatedWritableDir('config');
        $stateHome = $this->isolatedWritableDir('state');

        try {
            $output = $this->printed($this->makeDoctor());

            self::assertStringContainsString('✓ ext-sodium loaded', $output);
            self::assertStringContainsString('✓ ext-fileinfo loaded', $output);
            self::assertStringContainsString('✓ ext-mbstring loaded', $output);
            self::assertStringContainsString('✓ ext-json loaded', $output);
            self::assertStringContainsString('✓ config directory is writable', $output);
            self::assertStringContainsString('✓ state directory is writable', $output);
            self::assertStringContainsString('Not logged in', $output);
        } finally {
            $this->removeRecursively($configHome);
            $this->removeRecursively($stateHome);
        }
    }

    public function testFailsWhenTheConfigDirectoryCannotBeCreated(): void
    {
        // A regular file where the config directory should be: mkdir() cannot create anything
        // under it, so canWrite() deterministically returns false regardless of every other
        // check on this machine (including the tty one) — Command::FAILURE follows from a single
        // false in the accumulated `&&` chain.
        $blocker = sys_get_temp_dir().'/ada-cli-doctor-blocker-'.bin2hex(random_bytes(4));
        file_put_contents($blocker, 'not a directory');

        putenv('XDG_CONFIG_HOME='.$blocker);

        try {
            $doctor = $this->makeDoctor();

            self::assertFalse($doctor->report()->isHealthy());
            self::assertStringContainsString('✗', $this->printed($doctor));
        } finally {
            @unlink($blocker);
        }
    }

    public function testAMalformedPolicyFileIsReportedAsFailing(): void
    {
        $configHome = $this->isolatedWritableDir('config');
        mkdir($configHome.'/ada');
        file_put_contents($configHome.'/ada/policy.json', '{broken');
        putenv('XDG_CONFIG_HOME='.$configHome);

        try {
            $output = $this->printed($this->makeDoctor());

            self::assertStringContainsString('✗ policy.json is valid or absent', $output);
        } finally {
            $this->removeRecursively($configHome);
        }
    }

    private function makeDoctor(): Doctor
    {
        return new Doctor(new CredentialsResolver(new CredentialStore(
            pathOverride: sys_get_temp_dir().'/ada-cli-doctor-nonexistent-'.bin2hex(random_bytes(4)).'/credentials.json',
        )));
    }

    private function printed(Doctor $doctor): string
    {
        $output = new BufferedOutput();
        $doctor->printTo(new SymfonyStyle(new ArrayInput([]), $output));

        return $output->fetch();
    }

    private function isolatedWritableDir(string $label): string
    {
        $dir = sys_get_temp_dir().'/ada-cli-doctor-'.$label.'-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);

        putenv(('config' === $label ? 'XDG_CONFIG_HOME=' : 'XDG_STATE_HOME=').$dir);

        return $dir;
    }

    private function removeRecursively(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $this->removeRecursively($path.'/'.$entry);
        }

        @rmdir($path);
    }
}
