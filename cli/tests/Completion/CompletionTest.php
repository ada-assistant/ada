<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Completion;

use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Command\AdaCommand;
use Ada\Cli\Completion\CompletionApplication;
use Ada\Cli\Completion\Scripts;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Runner\PrintRunner;
use Ada\Cli\Runner\TuiRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class CompletionTest extends TestCase
{
    #[DataProvider('shells')]
    public function testTheEmbeddedScriptIsTheOneSymfonyShips(string $shell): void
    {
        self::assertSame(
            file_get_contents(\dirname(__DIR__, 2).'/vendor/symfony/console/Resources/completion.'.$shell),
            Scripts::template($shell),
            'Symfony changed its completion script: copy it again into Completion\Scripts.',
        );
    }

    #[DataProvider('shells')]
    public function testTheScriptNamesTheCommandAndNoPathOfTheBuildMachine(string $shell): void
    {
        $script = (string) Scripts::for($shell);

        self::assertStringNotContainsString('{{', $script);
        self::assertStringContainsString('ada', $script);
        self::assertStringNotContainsString(\dirname(__DIR__, 2), $script);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shells(): iterable
    {
        foreach (Scripts::SHELLS as $shell) {
            yield $shell => [$shell];
        }
    }

    public function testEveryOptionOfTheCommandIsSuggested(): void
    {
        $suggested = $this->complete(['ada', '--']);

        foreach ($this->command()->getNativeDefinition()->getOptions() as $option) {
            self::assertContains('--'.$option->getName(), $suggested);
        }
    }

    public function testOptionsAreSuggestedAfterAPromptToo(): void
    {
        self::assertContains('--allow-edits', $this->complete(['ada', 'explain this repo', '--al']));
    }

    public function testTheValuesOfOutputAndCompletionAreSuggested(): void
    {
        self::assertSame(['text', 'json', 'stream-json'], $this->complete(['ada', '--output=']));
        self::assertSame(['bash', 'zsh', 'fish'], $this->complete(['ada', '--completion', '']));
    }

    public function testRootAsksTheShellForDirectories(): void
    {
        self::assertSame([':directories'], $this->complete(['ada', '--root', '']));
    }

    public function testThePromptAndTheNetworkBackedOptionsSuggestNothing(): void
    {
        self::assertSame([], $this->complete(['ada', '']));
        self::assertSame([], $this->complete(['ada', '--model', '']));
        self::assertSame([], $this->complete(['ada', '--resume', '']));
    }

    public function testCompletionPrintsTheScript(): void
    {
        $tester = new CommandTester($this->command());

        self::assertSame(Command::SUCCESS, $tester->execute(['--completion' => 'zsh']));
        self::assertSame(Scripts::for('zsh'), $tester->getDisplay());
    }

    public function testAnUnknownShellIsAUsageError(): void
    {
        self::assertSame(Command::INVALID, (new CommandTester($this->command()))->execute(['--completion' => 'powershell']));
    }

    public function testCompletionCannotBeCombinedWithAnythingElse(): void
    {
        self::assertSame(Command::INVALID, (new CommandTester($this->command()))->execute(['--completion' => 'bash', '--print' => true]));
        self::assertSame(Command::INVALID, (new CommandTester($this->command()))->execute(['--completion' => 'bash', 'prompt' => 'hello']));
    }

    /**
     * @param list<string> $words the command line, the cursor on the last word
     *
     * @return list<string>
     */
    private function complete(array $words): array
    {
        $application = new CompletionApplication($this->command());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $tester->run(['command' => '_complete', '--shell' => 'bash', '--current' => (string) (\count($words) - 1), '--api-version' => '2', '--input' => $words]);

        return array_values(array_filter(explode("\n", $tester->getDisplay()), static fn (string $line): bool => '' !== $line));
    }

    private function command(): AdaCommand
    {
        $store = new CredentialStore(pathOverride: sys_get_temp_dir().'/ada-completion-test-credentials.json');
        $resolver = new CredentialsResolver($store);
        $settings = Settings::defaults();
        $doctor = new Doctor($resolver);

        return new AdaCommand(new TuiRunner($resolver, $store, $settings, new SettingsStore(sys_get_temp_dir().'/ada-completion-test-config.json'), $doctor), new PrintRunner($resolver, $settings), $doctor);
    }
}
