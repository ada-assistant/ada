<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Command;

use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Command\AdaCommand;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Runner\PrintRunner;
use Ada\Cli\Runner\TuiRunner;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Update\ReleaseChecker;
use Ada\Cli\Update\Runtime;
use Ada\Cli\Update\SelfUpdater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\MockHttpClient;

final class AdaCommandTest extends TestCase
{
    public function testHelpDescribesTheSingleCommandAndItsUsages(): void
    {
        $tester = $this->tester();
        $tester->run(['--help' => true]);
        $display = $tester->getDisplay();

        self::assertStringContainsString('ada [options] [--] [<prompt>]', $display);
        self::assertStringContainsString('ada -p "summarize" < diff.patch', $display);
        self::assertStringContainsString('--continue', $display);
        self::assertStringContainsString('--resume', $display);
        self::assertStringContainsString('--doctor', $display);
        self::assertStringNotContainsString('Available commands', $display);
        self::assertStringNotContainsString("\n  ask ", $display);
    }

    public function testReportsItsVersion(): void
    {
        $tester = $this->tester();
        $tester->run(['--version' => true]);

        self::assertStringContainsString('ada ', $tester->getDisplay());
        self::assertSame(0, $tester->getStatusCode());
    }

    public function testWordsAfterTheNameAreAPromptNotACommand(): void
    {
        $tester = $this->tester();

        // the former sub-commands are plain prompts now: `ada ask` is "ask"
        $tester->run(['prompt' => 'ask', '-p' => true]);

        self::assertStringNotContainsString('not defined', $tester->getDisplay());
    }

    /**
     * @param non-empty-string $word
     */
    #[DataProvider('builtInCommandNames')]
    public function testAPromptNamedLikeABuiltInCommandStaysAPrompt(string $word): void
    {
        $tester = $this->tester();

        // no credentials: the single command fails with its JSON report, a built-in command would print its own text
        $tester->run(['prompt' => $word, '-p' => true, '--output' => 'json'], ['capture_stderr_separately' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('error', json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function builtInCommandNames(): iterable
    {
        yield 'list' => ['list'];
        yield 'help' => ['help'];
        yield 'completion' => ['completion'];
    }

    public function testContradictoryOptionsExitWithUsageError(): void
    {
        $tester = $this->tester();

        $tester->run(['--continue' => true, '--resume' => 'abc']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('--continue and --resume', $tester->getDisplay());
    }

    public function testToolsWithoutPrintIsAUsageError(): void
    {
        $tester = $this->tester();

        $tester->run(['--tools' => true]);

        self::assertSame(2, $tester->getStatusCode());
    }

    public function testPrintModeWithoutAnyMessageIsAUsageError(): void
    {
        $tester = $this->tester();

        $tester->run(['-p' => true]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('No message given', $tester->getDisplay());
    }

    public function testAUsageErrorGoesToStderr(): void
    {
        $tester = $this->tester();

        $tester->run(['-p' => true], ['capture_stderr_separately' => true]);

        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('No message given', $tester->getErrorOutput());
    }

    public function testAFailedPrintRunKeepsStdoutForTheJsonAlone(): void
    {
        $tester = $this->tester();

        // no credentials in the temporary store: the run fails before any network call
        $tester->run(['prompt' => 'hello', '-p' => true, '--output' => 'json'], ['capture_stderr_separately' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('error', json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['status']);
        self::assertNotSame('', $tester->getErrorOutput());
    }

    public function testTheChatRefusesANonInteractiveTerminal(): void
    {
        $tester = $this->tester();

        $tester->run([]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('ada -p "prompt"', $tester->getDisplay());
    }

    public function testDoctorPrintsTheReportWithoutNeedingATerminal(): void
    {
        $tester = $this->tester();

        $tester->run(['--doctor' => true]);

        self::assertStringContainsString('ext-sodium loaded', $tester->getDisplay());
        self::assertStringContainsString('Workspace root here:', $tester->getDisplay());
    }

    public function testUpdateCannotBeCombinedWithAnythingElse(): void
    {
        $tester = $this->tester($this->updater());

        self::assertSame(2, $tester->run(['--update' => true, 'prompt' => 'hello']));
        self::assertSame(2, $tester->run(['--update' => true, '--print' => true]));
        self::assertStringContainsString('cannot be combined', $tester->getDisplay());
    }

    public function testUpdateExplainsWhyItCannotRunFromASource(): void
    {
        $tester = $this->tester($this->updater());

        self::assertSame(1, $tester->run(['--update' => true]));
        self::assertStringContainsString('source checkout', $tester->getDisplay());
    }

    public function testUpdateWithoutAnUpdaterFails(): void
    {
        self::assertSame(1, $this->tester()->run(['--update' => true]));
    }

    private function tester(?SelfUpdater $updater = null): ApplicationTester
    {
        $dir = sys_get_temp_dir().'/ada-cli-command-'.bin2hex(random_bytes(4));
        $store = new CredentialStore(pathOverride: $dir.'/credentials.json');
        $resolver = new CredentialsResolver($store);
        $settings = Settings::defaults();

        $application = new Application('ada', '0.0.0-test');
        $application->setAutoExit(false);
        $doctor = new Doctor($resolver);
        $application->addCommand(new AdaCommand(
            new TuiRunner($resolver, $store, $settings, new SettingsStore(pathOverride: $dir.'/config.json'), $doctor, isInteractive: static fn (): bool => false),
            new PrintRunner($resolver, $settings, readStdin: static fn (): ?string => null),
            $doctor,
            $updater,
        ));
        $application->setDefaultCommand('ada', true);

        return new ApplicationTester($application);
    }

    private function updater(): SelfUpdater
    {
        $client = new MockHttpClient();

        return new SelfUpdater($client, new ReleaseChecker($client, new FrozenClock(), sys_get_temp_dir().'/ada-command-check.json'), '/tmp/ada', Runtime::Source, 'Linux', 'x86_64', '1.0.0');
    }
}
