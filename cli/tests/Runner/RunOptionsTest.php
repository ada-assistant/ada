<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Runner;

use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Runner\OutputFormat;
use Ada\Cli\Runner\RunOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

final class RunOptionsTest extends TestCase
{
    public function testReadsEveryOption(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--root', '/work', '--allow-home', '--tools', '--read-only', 'summarize this']));

        self::assertSame('summarize this', $options->prompt);
        self::assertTrue($options->print);
        self::assertSame('/work', $options->root);
        self::assertTrue($options->allowHome);
        self::assertTrue($options->tools);
        self::assertTrue($options->readOnly);
        self::assertFalse($options->continue);
        self::assertNull($options->resume);
    }

    public function testNothingGivenMeansTheDefaults(): void
    {
        $options = RunOptions::fromInput($this->input([]));

        self::assertNull($options->prompt);
        self::assertFalse($options->print);
        self::assertNull($options->readOnly);
        self::assertNull($options->root);
        self::assertSame(getcwd(), $options->rootPath());
    }

    public function testABlankPromptIsNoPrompt(): void
    {
        self::assertNull(RunOptions::fromInput($this->input(['   ']))->prompt);
    }

    public function testTheModelOfANewConversationIsRead(): void
    {
        self::assertSame('fast', RunOptions::fromInput($this->input(['--model', ' fast ']))->model);
        self::assertSame('fast', RunOptions::fromInput($this->input(['-m', 'fast']))->model);
        self::assertNull(RunOptions::fromInput($this->input([]))->model);
        self::assertNull(RunOptions::fromInput($this->input(['--model', '  ']))->model);
    }

    public function testThePreApprovalFlagsBecomeSessionRulesAndOfferTheirTools(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--allow', 'composer test', '--allow', ' git  status ', '--allow-network', '--allow-edits', 'go']));

        self::assertSame([['composer', 'test'], ['git', 'status']], $options->allow);
        $rules = $options->sessionRules();
        self::assertCount(3, $rules);
        self::assertSame(['shell_run', ['composer', 'test'], true, false], [$rules[0]->tool, $rules[0]->prefix, $rules[0]->network, $rules[0]->persistent]);
        self::assertSame(['fs_write', [], false, false], [$rules[2]->tool, $rules[2]->prefix, $rules[2]->network, $rules[2]->persistent]);

        $tools = $options->printTools();
        self::assertTrue($tools->shell);
        self::assertTrue($tools->writes);
        self::assertTrue($tools->enabled());
    }

    public function testWithoutAFlagPrintOffersNoTool(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', 'go']));

        self::assertSame([], $options->sessionRules());
        self::assertFalse($options->printTools()->enabled());
        self::assertTrue(RunOptions::fromInput($this->input(['-p', '--tools', 'go']))->printTools()->enabled());
    }

    public function testJsonOutputIsRead(): void
    {
        self::assertTrue(RunOptions::fromInput($this->input(['-p', '--output', 'json', 'go']))->json());
        self::assertFalse(RunOptions::fromInput($this->input(['-p', 'go']))->json());
    }

    public function testStreamJsonAndALongerTurnBelongToPrintMode(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--output', 'stream-json', '--max-turn-seconds', '900', 'go']));

        self::assertSame(OutputFormat::StreamJson, $options->output);
        self::assertTrue($options->json());
        self::assertSame(900, $options->maxTurnSeconds);
        self::assertNull(RunOptions::fromInput($this->input(['-p', 'go']))->maxTurnSeconds);
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('badTurnLimits')]
    public function testRejectsATurnLimitThatIsNotAReasonableNumberOfSeconds(array $argv, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        RunOptions::fromInput($this->input($argv));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function badTurnLimits(): iterable
    {
        yield 'zero' => [['-p', '--max-turn-seconds', '0', 'go'], 'between 1 and 3600'];
        yield 'too long' => [['-p', '--max-turn-seconds', '3601', 'go'], 'between 1 and 3600'];
        yield 'not a number' => [['-p', '--max-turn-seconds', 'ten', 'go'], 'between 1 and 3600'];
        yield 'in the chat' => [['--max-turn-seconds', '300'], 'only applies to print mode'];
        yield 'stream-json in the chat' => [['--output', 'stream-json'], '--output only applies to print mode'];
    }

    public function testAttachIsRepeatableAndBelongsToANewConversation(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--attach', 'a.png', '--attach', 'docs/b.pdf', 'look']));

        self::assertSame(['a.png', 'docs/b.pdf'], $options->attach);
        self::assertSame([], RunOptions::fromInput($this->input(['-p', 'look']))->attach);
        self::assertSame(['a.png'], RunOptions::fromInput($this->input(['--attach', 'a.png']))->attach);
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('badAttachments')]
    public function testRejectsAnAttachmentThatCannotBeRead(array $argv, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        RunOptions::fromInput($this->input($argv));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function badAttachments(): iterable
    {
        yield 'blank path' => [['-p', '--attach', ' ', 'go'], '--attach needs the path of a file'];
        yield 'continued' => [['-p', '-c', '--attach', 'a.png', 'go'], 'first message of a new conversation'];
        yield 'resumed' => [['-p', '-r', 'abc', '--attach', 'a.png', 'go'], 'first message of a new conversation'];
    }

    public function testNoReadOnlyIsAllowedInTheChat(): void
    {
        self::assertFalse(RunOptions::fromInput($this->input(['--no-read-only']))->readOnly);
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('contradictions')]
    public function testRejectsContradictoryOptions(array $argv, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        RunOptions::fromInput($this->input($argv));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function contradictions(): iterable
    {
        yield 'continue and resume' => [['--continue', '--resume', 'abc'], '--continue and --resume'];
        yield 'model on a continued conversation' => [['--continue', '--model', 'fast'], '--model picks the model of a new conversation'];
        yield 'model on a resumed conversation' => [['--resume', 'abc', '--model', 'fast'], '--model picks the model of a new conversation'];
        yield 'tools without print' => [['--tools'], '--tools only applies'];
        yield 'write tools in print mode' => [['-p', '--no-read-only', 'hi'], '--no-read-only cannot be combined'];
        yield 'network without a command' => [['-p', '--allow-network', 'hi'], '--allow-network only widens'];
        yield 'a prefix that needs a subcommand' => [['-p', '--allow', 'composer', 'hi'], 'cannot be pre-approved'];
        yield 'a prefix that deletes' => [['-p', '--allow', 'rm build', 'hi'], 'cannot be pre-approved'];
        yield 'an unknown output' => [['-p', '--output', 'xml', 'hi'], '--output must be'];
        yield 'json without print' => [['--output', 'json'], '--output only applies'];
    }

    /**
     * @param list<string> $argv
     */
    private function input(array $argv): ArgvInput
    {
        return new ArgvInput(['ada', ...$argv], new InputDefinition([
            new InputArgument('prompt', InputArgument::OPTIONAL),
            new InputOption('print', 'p', InputOption::VALUE_NONE),
            new InputOption('continue', 'c', InputOption::VALUE_NONE),
            new InputOption('resume', 'r', InputOption::VALUE_REQUIRED),
            new InputOption('root', null, InputOption::VALUE_REQUIRED),
            new InputOption('allow-home', null, InputOption::VALUE_NONE),
            new InputOption('read-only', null, InputOption::VALUE_NEGATABLE, '', null),
            new InputOption('tools', null, InputOption::VALUE_NONE),
            new InputOption('force', null, InputOption::VALUE_NONE),
            new InputOption('no-sandbox', null, InputOption::VALUE_NONE),
            new InputOption('model', 'm', InputOption::VALUE_REQUIRED),
            new InputOption('allow', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('allow-edits', null, InputOption::VALUE_NONE),
            new InputOption('allow-moves', null, InputOption::VALUE_NONE),
            new InputOption('allow-network', null, InputOption::VALUE_NONE),
            new InputOption('output', null, InputOption::VALUE_REQUIRED, '', 'text'),
            new InputOption('max-turn-seconds', null, InputOption::VALUE_REQUIRED),
            new InputOption('attach', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
        ]));
    }

    public function testAllowMovesAnnouncesTheWriteToolsAndStandsForAMoveRule(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--allow-moves', 'tidy']));

        self::assertTrue($options->printTools()->writes);
        self::assertSame([PermissionRule::FS_MOVE], array_map(static fn (PermissionRule $rule): string => $rule->tool, $options->sessionRules()));
        self::assertFalse($options->sessionRules()[0]->persistent);
        self::assertSame([], RunOptions::fromInput($this->input(['-p', 'hi']))->sessionRules());
    }

    public function testReadOnlyInPrintModeAnnouncesTheReadingToolsAnywhere(): void
    {
        $options = RunOptions::fromInput($this->input(['-p', '--read-only', 'hi']));

        self::assertTrue($options->printTools()->readAnywhere);
        self::assertTrue($options->printTools()->enabled());
        self::assertFalse($options->printTools()->writes);
    }

    /**
     * @param list<string> $flags
     */
    #[DataProvider('readOnlyConflicts')]
    public function testReadOnlyCannotBeCombinedWithAnythingThatWrites(array $flags): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--read-only cannot be combined');

        RunOptions::fromInput($this->input(['-p', '--read-only', ...$flags, 'hi']));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function readOnlyConflicts(): iterable
    {
        yield 'allow' => [['--allow', 'composer test']];
        yield 'allow-edits' => [['--allow-edits']];
        yield 'allow-moves' => [['--allow-moves']];
        yield 'no-sandbox' => [['--no-sandbox']];
    }
}
