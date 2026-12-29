<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Runner;

use Ada\Cli\Api\Dto\ConversationMessage;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Config\Settings;
use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Runner\OutputFormat;
use Ada\Cli\Runner\PrintRunner;
use Ada\Cli\Runner\RunOptions;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Session\ChatSessionBundle;
use Ada\Cli\Session\ChatSessionFactory;
use Ada\Cli\Session\PrintToolOptions;
use Ada\Cli\Tests\Session\FakeChatSession;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class PrintRunnerTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private FakeChatSession $session;
    private BufferedOutput $stdout;
    private BufferedOutput $stderr;
    private FrozenClock $clock;
    private ?string $stdin = null;
    private ?bool $stdinOptional = null;
    private ?\Closure $beforeWorkspace = null;

    /** @var list<array{0: bool, 1: bool}> the withTools / insecure flags each session was built with */
    private array $built = [];

    protected function setUp(): void
    {
        putenv('ADA_TOKEN=ada_test-token');
        putenv('ADA_SERVER=https://ada.example.test');
        $this->session = new FakeChatSession();
        $this->clock = new FrozenClock();
        $this->stdin = null;
        $this->built = [];
    }

    protected function tearDown(): void
    {
        putenv('ADA_TOKEN');
        putenv('ADA_SERVER');
    }

    public function testPrintsTheAnswerOfASingleTurn(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Four.']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'what is 2+2?', print: true));

        self::assertSame(0, $exit);
        self::assertSame("Four.\n", $this->stdout->fetch());
        self::assertSame([['what is 2+2?', null]], $this->session->calls('startConversation'));
        self::assertCount(1, $this->session->calls('close'));
    }

    public function testTheAnswerIsPrintedAsIsAndNeverReadAsConsoleMarkup(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => "Use <info>this</info> tag\x1b[2J"]);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'which tag?', print: true));

        // not a terminal: the bytes are the result, left untouched
        self::assertSame("Use <info>this</info> tag\x1b[2J\n", $this->stdout->fetch());
    }

    public function testTheModelOptionPicksTheTierOfTheConversation(): void
    {
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'hi', print: true, model: 'fast'));

        self::assertSame([['hi', 'fast']], $this->session->calls('startConversation'));
    }

    public function testTheModelOptionWinsOverTheStoredDefaultTier(): void
    {
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'hi', print: true, model: 'expert'), new Settings([], 'fast'));

        self::assertSame([['hi', 'expert']], $this->session->calls('startConversation'));
    }

    public function testAMentionedFileIsListedInTheMessageAndASecretOneIsNot(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => 'ok']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->beforeWorkspace = static function (string $root): void {
            file_put_contents($root.'/README.md', '# hi');
            file_put_contents($root.'/.env', 'SECRET=1');
        };

        $this->runPrint(new RunOptions(prompt: 'explain @README.md and @.env', print: true));

        self::assertSame([["Files mentioned: README.md\n\nexplain @README.md and @.env", null]], $this->session->calls('startConversation'));
    }

    public function testAttachedFilesGoWithTheFirstMessage(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => 'seen']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->beforeWorkspace = static function (string $root): void {
            file_put_contents($root.'/notes.csv', "a,b\n1,2");
            file_put_contents($root.'/shot.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg=='));
        };

        $code = $this->runPrint(new RunOptions(prompt: 'what is this?', print: true, attach: ['notes.csv', 'shot.png']));

        self::assertSame(0, $code);
        self::assertSame([['what is this?', null]], $this->session->calls('startConversation'));
        self::assertSame(['notes.csv', 'shot.png'], array_map(static fn ($a): string => $a->name, $this->session->attachmentsSent[0]));
    }

    public function testAMessageMadeOfFilesAloneIsSent(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => 'read']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->beforeWorkspace = static fn (string $root) => file_put_contents($root.'/notes.txt', 'hello');

        $code = $this->runPrint(new RunOptions(print: true, attach: ['notes.txt']));

        self::assertSame(0, $code);
        self::assertSame([['', null]], $this->session->calls('startConversation'));
    }

    public function testASecretIsNeverAttachedAndNothingIsSent(): void
    {
        $this->beforeWorkspace = static fn (string $root) => file_put_contents($root.'/.env', 'SECRET=1');

        $code = $this->runPrint(new RunOptions(prompt: 'read it', print: true, attach: ['.env']));

        self::assertNotSame(0, $code);
        self::assertStringContainsString('refused by local policy', $this->stderr->fetch());
        self::assertSame([], $this->session->calls('startConversation'));
    }

    public function testFilesStayHereWhenTheTierIsNotPrivate(): void
    {
        $this->session->tiers = [new Tier('open', 'Open', '', true, 'public', [], true)];
        $this->beforeWorkspace = static fn (string $root) => file_put_contents($root.'/notes.txt', 'hello');

        $code = $this->runPrint(new RunOptions(prompt: 'go', print: true, attach: ['notes.txt']));

        self::assertNotSame(0, $code);
        self::assertStringContainsString('not private', $this->stderr->fetch());
        self::assertSame([], $this->session->calls('startConversation'));
    }

    public function testATierTheServerNoLongerOffersFallsBackToItsDefault(): void
    {
        $this->session->tiers = [new Tier('open', 'Open', '', true, 'public', [], true)];
        $this->beforeWorkspace = static fn (string $root) => file_put_contents($root.'/notes.txt', 'hello');

        $code = $this->runPrint(new RunOptions(prompt: 'go', print: true, model: 'gone', attach: ['notes.txt']));

        self::assertNotSame(0, $code);
        self::assertStringContainsString('not private', $this->stderr->fetch());
        self::assertSame([], $this->session->calls('startConversation'));
    }

    public function testAnImageIsRefusedForATierThatCannotSee(): void
    {
        $this->session->tiers = [new Tier('blind', 'Blind', '', true, 'private', [], false)];
        $this->beforeWorkspace = static fn (string $root) => file_put_contents($root.'/shot.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg=='));

        $code = $this->runPrint(new RunOptions(prompt: 'look', print: true, attach: ['shot.png']));

        self::assertNotSame(0, $code);
        self::assertStringContainsString('cannot read images', $this->stderr->fetch());
        self::assertSame([], $this->session->calls('startConversation'));
    }

    public function testThePipedInputFollowsTheArgument(): void
    {
        $this->stdin = "diff --git a b\n";
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'summarize', print: true));

        self::assertSame([["summarize\n\ndiff --git a b", null]], $this->session->calls('startConversation'));
        self::assertTrue($this->stdinOptional);
    }

    public function testThePipedInputAloneIsAMessage(): void
    {
        $this->stdin = 'just piped';
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(print: true));

        self::assertSame([['just piped', null]], $this->session->calls('startConversation'));
        // with no argument the input is the message: waited for as long as it takes
        self::assertFalse($this->stdinOptional);
    }

    public function testNoMessageIsAUsageError(): void
    {
        self::assertSame(2, $this->runPrint(new RunOptions(print: true)));
        self::assertStringContainsString('No message given', $this->stderr->fetch());
    }

    public function testNotLoggedInFails(): void
    {
        putenv('ADA_TOKEN');

        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'hi', print: true)));
        self::assertStringContainsString('Not logged in', $this->stderr->fetch());
    }

    public function testAServerThatDoesNotAnswerFailsWithAMessage(): void
    {
        $this->session->throwOn('announce', new \RuntimeException('Connection refused'));

        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'hi', print: true)));
        self::assertStringContainsString('Cannot reach https://ada.example.test: Connection refused', $this->stderr->fetch());
    }

    public function testAnAssistantErrorFails(): void
    {
        $this->session->emit(['type' => 'error', 'message' => 'boom']);

        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'hi', print: true)));
        self::assertSame('', $this->stdout->fetch());
    }

    public function testTheReasonOfAnErrorIsShown(): void
    {
        $this->session->emit(['type' => 'error', 'message' => 'Apple Intelligence: the model is not available']);

        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'hi', print: true)));
        self::assertStringContainsString('Apple Intelligence: the model is not available', $this->stderr->fetch());
    }

    public function testATurnThatNeverEndsTimesOut(): void
    {
        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'hi', print: true)));
        self::assertStringContainsString('Timed out', $this->stderr->fetch());
        self::assertGreaterThanOrEqual(180.0, $this->clock->now() - 1_000_000.0);
    }

    public function testResumeSendsTheMessageIntoThatConversation(): void
    {
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'and then?', print: true, resume: 'conv-uuid'));

        self::assertSame([['conv-uuid']], $this->session->calls('resumeConversation'));
        self::assertSame([['and then?', null]], $this->session->calls('sendMessage'));
        self::assertSame([], $this->session->calls('startConversation'));
    }

    public function testContinueSendsTheMessageIntoTheLatestConversation(): void
    {
        $this->session->conversations = [new ConversationSummary('latest-uuid', 1, 'Chat', false, 'fast', null, null)];
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'more', print: true, continue: true));

        self::assertCount(1, $this->session->calls('resumeLatestConversation'));
        self::assertSame([['more', null]], $this->session->calls('sendMessage'));
    }

    public function testContinueWithoutAnyConversationFails(): void
    {
        self::assertSame(1, $this->runPrint(new RunOptions(prompt: 'more', print: true, continue: true)));
        self::assertStringContainsString('No conversation to continue in this folder.', $this->stderr->fetch());
        self::assertSame([], $this->session->calls('sendMessage'));
    }

    public function testVeryVerboseTracesLocalToolCallsOnStderrNotInTheAnswer(): void
    {
        $this->session->emitToolCall('fs_read', ['path' => 'a.txt'], json_encode(['total_lines' => 4], \JSON_THROW_ON_ERROR));
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Done.']);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'look', print: true), verbosity: OutputInterface::VERBOSITY_VERY_VERBOSE);

        self::assertSame("Done.\n", $this->stdout->fetch());
        $trace = $this->stderr->fetch();
        self::assertStringContainsString('fs_read(a.txt)', $trace);
        self::assertStringContainsString('4 lines', $trace);
    }

    public function testNoTraceWithoutVeryVerbose(): void
    {
        $this->session->emitToolCall('fs_read', ['path' => 'a.txt'], '{}');
        $this->session->emit(['type' => 'assistant_final', 'content' => 'seen']);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'look', print: true));

        self::assertSame('', $this->stderr->fetch());
    }

    public function testAStalledTurnTheServerAlreadyFinishedPrintsItsAnswer(): void
    {
        $this->session->nextConversation = new ConversationSnapshot('u', 1, null, null, null, 'private', 'j', [], [new ConversationMessage(1, 'user', 'hi', null), new ConversationMessage(2, 'assistant', 'the lost answer', null)], []);
        $this->session->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        $exit = $this->runPrint(new RunOptions(prompt: 'hi', print: true));

        self::assertSame(0, $exit);
        self::assertSame("the lost answer\n", $this->stdout->fetch());
        self::assertCount(1, $this->session->calls('refreshConversation'));
    }

    public function testAStalledTurnStillRunningKeepsWaitingUntilTheTimeout(): void
    {
        $this->session->nextConversation = new ConversationSnapshot('u', 1, null, null, null, 'private', 'j', [], [new ConversationMessage(1, 'user', 'hi', null)], [], true);
        $this->session->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        $exit = $this->runPrint(new RunOptions(prompt: 'hi', print: true));

        self::assertSame(1, $exit);
        self::assertStringContainsString('Timed out', $this->stderr->fetch());
    }

    public function testToolsAreOnlyAnnouncedOnRequest(): void
    {
        $this->session->emit(['type' => 'turn_complete']);
        $this->runPrint(new RunOptions(prompt: 'hi', print: true));
        self::assertFalse($this->built[0][0]);

        $this->session->emit(['type' => 'turn_complete']);
        $this->runPrint(new RunOptions(prompt: 'hi', print: true, tools: true));
        self::assertTrue($this->built[1][0]);
    }

    public function testAnApprovalAFlagCoversIsGrantedAndTheSecondTurnIsPrinted(): void
    {
        $this->twoTurns(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_shell_run', 'tool_label' => 'l', 'arguments_summary' => 'composer test', 'arguments' => ['command' => 'composer test']], 'Tests pass.');

        $exit = $this->runPrint(new RunOptions(prompt: 'run the tests', print: true, allow: [['composer', 'test']]));

        self::assertSame(0, $exit);
        self::assertSame("Tests pass.\n", $this->stdout->fetch());
        self::assertSame([[5, 'shell_run', ['command' => 'composer test'], true, false, true]], $this->session->calls('decideApproval'));
    }

    public function testACallNoFlagCoversIsRefusedWithTheFlagThatWouldAllowIt(): void
    {
        $this->twoTurns(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_shell_run', 'tool_label' => 'l', 'arguments_summary' => 'composer install', 'arguments' => ['command' => 'composer install']], 'I could not install.');

        $exit = $this->runPrint(new RunOptions(prompt: 'install', print: true, allow: [['composer', 'test']]));

        self::assertSame(0, $exit);
        self::assertSame("I could not install.\n", $this->stdout->fetch());
        self::assertSame([[5, 'shell_run', ['command' => 'composer install'], false, false, true]], $this->session->calls('decideApproval'));
        self::assertStringContainsString('needs approval; pass --allow "composer install"', $this->stderr->fetch());
    }

    public function testACommandThePolicyForbidsIsRefusedWhateverTheFlags(): void
    {
        $this->twoTurns(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_shell_run', 'tool_label' => 'l', 'arguments_summary' => 'sudo make install', 'arguments' => ['command' => 'sudo make install']], 'Refused.');

        $this->runPrint(new RunOptions(prompt: 'install', print: true, allow: [['make', 'install']]));

        self::assertFalse($this->session->calls('decideApproval')[0][3]);
        self::assertStringContainsString('refused by policy', $this->stderr->fetch());
    }

    public function testAllowEditsCoversEditsButNeverMovesOrDeletions(): void
    {
        $this->session->emit(['type' => 'approval_request', 'id' => 1, 'tool_name' => 'device_macbook_fs_edit', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a.php']]);
        $this->session->emit(['type' => 'approval_request', 'id' => 2, 'tool_name' => 'device_macbook_fs_delete', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a.php']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Edited.']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'tidy', print: true, allowEdits: true));

        self::assertSame(0, $exit);
        self::assertSame([[1, 'fs_edit', true], [2, 'fs_delete', false]], array_map(static fn (array $call): array => [$call[0], $call[1], $call[3]], $this->session->calls('decideApproval')));
        self::assertStringContainsString('cannot be approved from -p', $this->stderr->fetch());
    }

    public function testAllowMovesApprovesAMoveButNotAnOverwriteAndSaysHowToAllowIt(): void
    {
        $this->session->emit(['type' => 'approval_request', 'id' => 1, 'tool_name' => 'device_macbook_fs_move', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['moves' => [['from' => 'a', 'into' => 'd']]]]);
        $this->session->emit(['type' => 'approval_request', 'id' => 2, 'tool_name' => 'device_macbook_fs_move', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['from' => 'a', 'to' => 'b', 'overwrite' => true]]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Done.']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'tidy', print: true, allowMoves: true));

        self::assertSame(0, $exit);
        self::assertSame([[1, 'fs_move', true], [2, 'fs_move', false]], array_map(static fn (array $call): array => [$call[0], $call[1], $call[3]], $this->session->calls('decideApproval')));
    }

    public function testWithoutAllowMovesAMoveIsDeniedAndTheMessageSaysWhichFlag(): void
    {
        $this->session->emit(['type' => 'approval_request', 'id' => 1, 'tool_name' => 'device_macbook_fs_move', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['from' => 'a', 'to' => 'b']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Denied.']);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'tidy', print: true, allowEdits: true));

        self::assertSame([[1, 'fs_move', false]], array_map(static fn (array $call): array => [$call[0], $call[1], $call[3]], $this->session->calls('decideApproval')));
        self::assertStringContainsString('pass --allow-moves', $this->stderr->fetch());
    }

    public function testEveryDecisionAddsATurnToWaitFor(): void
    {
        $this->session->emit(['type' => 'approval_request', 'id' => 1, 'tool_name' => 'fs_write', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'second']);
        $this->session->emit(['type' => 'approval_request', 'id' => 2, 'tool_name' => 'fs_write', 'tool_label' => 'l', 'arguments_summary' => 'b', 'arguments' => ['path' => 'b']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_start']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'third']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, allowEdits: true));

        self::assertSame(0, $exit);
        self::assertSame("third\n", $this->stdout->fetch());
        self::assertCount(2, $this->session->calls('decideApproval'));
    }

    public function testARunThatKeepsAskingForWhatNoFlagAllowsStopsInsteadOfLooping(): void
    {
        for ($id = 1; $id <= 12; ++$id) {
            $this->session->emit(['type' => 'approval_request', 'id' => $id, 'tool_name' => 'fs_write', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a']]);
        }

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true));

        self::assertSame(1, $exit);
        self::assertStringContainsString('More than 10 refused calls', $this->stderr->fetch());
        self::assertCount(10, $this->session->calls('decideApproval'));
    }

    public function testALongRunOfCallsAFlagCoversIsNotALoop(): void
    {
        for ($id = 1; $id <= 25; ++$id) {
            $this->session->emit(['type' => 'approval_request', 'id' => $id, 'tool_name' => 'fs_write', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a'.$id]]);
            $this->session->emit(['type' => 'turn_complete']);
        }
        $this->session->emit(['type' => 'assistant_final', 'content' => 'all written']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, allowEdits: true));

        self::assertSame(0, $exit);
        self::assertSame("all written\n", $this->stdout->fetch());
        self::assertCount(25, $this->session->calls('decideApproval'));
    }

    public function testAnErrorThatFollowsTheEndOfTheTurnStillFailsTheRun(): void
    {
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'error', 'message' => 'An error occurred while communicating with the AI service.']);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame(['error', 'An error occurred while communicating with the AI service.'], [$result['status'], $result['error']]);
    }

    public function testATurnThatEndedOnAnErrorNobodyAnnouncedFailsWithWhatTheServerRecorded(): void
    {
        $this->session->nextConversation = new ConversationSnapshot('u', 1, null, null, null, 'private', 'j', [], [new ConversationMessage(1, 'user', 'hi', null), new ConversationMessage(2, 'assistant', 'The AI service is overloaded.', null, true)], []);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'hi', print: true));

        self::assertSame(1, $exit);
        self::assertSame('', $this->stdout->fetch());
        self::assertStringContainsString('The AI service is overloaded.', $this->stderr->fetch());
    }

    public function testATurnWithoutAnyAnswerIsAFailureNotAnEmptySuccess(): void
    {
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'hi', print: true));

        self::assertSame(1, $exit);
        self::assertStringContainsString('returned no answer', $this->stderr->fetch());
    }

    public function testAFailureWhileWaitingEndsOnAResultAndClosesTheSession(): void
    {
        $this->session->failNextPumpWith(new \RuntimeException('Ada server returned HTTP 502'));

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame(['error', 'Ada server returned HTTP 502'], [$result['status'], $result['error']]);
        self::assertCount(1, $this->session->calls('close'));
    }

    public function testATimeoutStopsTheTurnOnTheServer(): void
    {
        $this->runPrint(new RunOptions(prompt: 'go', print: true));

        self::assertCount(1, $this->session->calls('stopStreaming'));
    }

    public function testAFinishedRunStopsNothing(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'content' => 'done']);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true));

        self::assertSame([], $this->session->calls('stopStreaming'));
    }

    public function testADecisionTheServerRefusesEndsTheRunWithItsReason(): void
    {
        $this->session->throwOn('decideApproval', new \RuntimeException('Approval already resolved.'));
        $this->session->emit(['type' => 'approval_request', 'id' => 1, 'tool_name' => 'fs_write', 'tool_label' => 'l', 'arguments_summary' => 'a', 'arguments' => ['path' => 'a']]);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, allowEdits: true));

        self::assertSame(1, $exit);
        self::assertStringContainsString('Approval already resolved.', $this->stderr->fetch());
    }

    public function testJsonOutputCarriesTheAnswerTheStepsAndTheApprovals(): void
    {
        $this->session->emitToolCall('fs_read', ['path' => 'a.txt'], json_encode(['total_lines' => 4], \JSON_THROW_ON_ERROR));
        $this->session->emit(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_shell_run', 'tool_label' => 'l', 'arguments_summary' => 'composer test', 'arguments' => ['command' => 'composer test']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'Tests pass.']);
        $this->session->emit(['type' => 'turn_complete']);

        $exit = $this->runPrint(new RunOptions(prompt: 'run the tests', print: true, allow: [['composer', 'test']], output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertSame(['status', 'answer', 'error', 'conversation', 'steps', 'approvals', 'usage'], array_keys($result));
        self::assertNull($result['usage'], 'no turn reported any');
        self::assertSame('ok', $result['status']);
        self::assertSame('Tests pass.', $result['answer']);
        self::assertNull($result['error']);
        self::assertSame(['fs_read', 'a.txt', true, '4 lines'], [$result['steps'][0]['tool'], $result['steps'][0]['target'], $result['steps'][0]['ok'], $result['steps'][0]['summary']]);
        self::assertSame([['tool' => 'shell_run', 'target' => 'composer test', 'decision' => 'approved', 'reason' => 'pre-approved by `composer test …`']], $result['approvals']);
        self::assertNotNull($result['conversation']['uuid']);
    }

    public function testJsonOutputAddsUpTheUsageOfEveryTurnAndKeepsTheLastRequestsSize(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'I need your approval first.', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 20, 'cached_tokens' => 0, 'context_tokens' => 1020]]);
        $this->session->emit(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_shell_run', 'tool_label' => 'l', 'arguments_summary' => 'composer test', 'arguments' => ['command' => 'composer test']]);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's2', 'content' => 'Tests pass.', 'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 30, 'cached_tokens' => 1000, 'context_tokens' => 1530]]);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'run the tests', print: true, allow: [['composer', 'test']], output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['prompt_tokens' => 2500, 'completion_tokens' => 50, 'cached_tokens' => 1000, 'context_tokens' => 1530], $result['usage']);
    }

    public function testAFrameReplayedAfterAReconnectionIsCountedOnce(): void
    {
        $final = ['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Done.', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 5, 'cached_tokens' => 0, 'context_tokens' => 105]];
        $this->session->emit($final);
        $this->session->emit($final);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        self::assertSame(100, json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR)['usage']['prompt_tokens']);
    }

    public function testNonsenseUsageIsIgnoredNotTrusted(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Done.', 'usage' => ['prompt_tokens' => '9; DROP', 'completion_tokens' => -4, 'context_tokens' => 7.5]]);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        self::assertSame(['prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0, 'context_tokens' => 0], json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR)['usage']);
    }

    public function testAFailedRunStillReportsWhatWasUsed(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Partial.', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 5, 'cached_tokens' => 0, 'context_tokens' => 105]]);
        $this->session->emit(['type' => 'error', 'message' => 'The model is unreachable.']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('error', $result['status']);
        self::assertSame(105, $result['usage']['context_tokens']);
    }

    public function testThePlainTextOutputIsUntouchedByUsage(): void
    {
        $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Done.', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 5, 'cached_tokens' => 0, 'context_tokens' => 105]]);
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true));

        self::assertSame("Done.\n", $this->stdout->fetch());
    }

    public function testStreamJsonFollowsTheTurnLineByLineAndEndsOnTheSameResultAsJson(): void
    {
        $script = function (): void {
            $this->session->emit(['type' => 'assistant_start', 'stream_id' => 's1']);
            $this->session->emitToolCall('fs_read', ['path' => 'a.txt'], json_encode(['total_lines' => 4], \JSON_THROW_ON_ERROR));
            $this->session->emit(['type' => 'assistant_steps', 'stream_id' => 's1', 'steps' => [['tool' => 'web_search', 'label' => 'Searching', 'detail' => 'trains', 'ok' => true, 'arguments' => [['name' => 'q', 'value' => 'secret']]]]]);
            $this->session->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'Tests ']);
            $this->session->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'Tests pass.']);
            $this->session->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Tests pass.']);
            $this->session->emit(['type' => 'turn_complete']);
        };

        $script();
        $exit = $this->runPrint(new RunOptions(prompt: 'run the tests', print: true, output: OutputFormat::StreamJson));
        $lines = array_map(static fn (string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR), explode("\n", trim($this->stdout->fetch())));

        self::assertSame(0, $exit);
        self::assertSame(['init', 'tool', 'tool', 'step', 'text', 'text', 'result'], array_column($lines, 'type'));
        self::assertNotNull($lines[0]['conversation']['uuid']);
        self::assertSame(['started', 'ended'], [$lines[1]['phase'], $lines[2]['phase']]);
        self::assertSame(['fs_read', 'a.txt', true, '4 lines'], [$lines[2]['tool'], $lines[2]['target'], $lines[2]['ok'], $lines[2]['summary']]);
        // a step is named, never detailed down to its arguments
        self::assertSame([['tool' => 'web_search', 'label' => 'Searching', 'detail' => 'trains', 'ok' => true]], $lines[3]['steps']);
        self::assertSame(['Tests ', 'pass.'], [$lines[4]['text'], $lines[5]['text']]);

        $this->session = new FakeChatSession();
        $script();
        $this->runPrint(new RunOptions(prompt: 'run the tests', print: true, output: OutputFormat::Json));
        $json = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        $result = $lines[6];
        unset($result['type'], $result['ts'], $result['conversation'], $json['conversation']);
        self::assertSame($json, $result);
    }

    public function testStreamJsonSaysWhatItDecidedForAnApprovalAndReportsAFailureAsItsLastLine(): void
    {
        $this->session->emit(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'device_macbook_fs_write', 'tool_label' => 'l', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']]);
        $this->session->emit(['type' => 'error', 'message' => 'The model is unreachable.']);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::StreamJson));
        $lines = array_map(static fn (string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR), explode("\n", trim($this->stdout->fetch())));

        self::assertSame(1, $exit);
        self::assertSame(['init', 'approval', 'error', 'result'], array_column($lines, 'type'));
        self::assertSame(['fs_write', 'denied'], [$lines[1]['tool'], $lines[1]['decision']]);
        self::assertSame(['error', 'The model is unreachable.'], [$lines[3]['status'], $lines[3]['error']]);
    }

    public function testATurnMayBeGivenLongerThanTheDefaultBeforeTimingOut(): void
    {
        $this->runPrint(new RunOptions(prompt: 'go', print: true));
        $default = $this->clock->now();

        $this->clock = new FrozenClock();
        $start = $this->clock->now();
        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, maxTurnSeconds: 600));

        self::assertSame(1, $exit);
        self::assertEqualsWithDelta(600.0, $this->clock->now() - $start, 0.5);
        self::assertLessThan(200.0, $default - $start);
    }

    public function testJsonOutputReportsAFailureOnStdoutToo(): void
    {
        $this->session->emit(['type' => 'error', 'message' => 'The model is unreachable.']);

        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        $result = json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame(['error', 'The model is unreachable.'], [$result['status'], $result['error']]);
    }

    public function testJsonOutputReportsATimeout(): void
    {
        $exit = $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json));

        self::assertSame(1, $exit);
        self::assertSame('timeout', json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR)['status']);
    }

    public function testJsonOutputReportsAMissingMessage(): void
    {
        $exit = $this->runPrint(new RunOptions(print: true, output: OutputFormat::Json));

        self::assertSame(2, $exit);
        self::assertSame('error', json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR)['status']);
    }

    public function testVeryVerboseAndJsonShareTheToolListener(): void
    {
        $this->session->emitToolCall('fs_read', ['path' => 'a.txt'], '{}');
        $this->session->emit(['type' => 'turn_complete']);

        $this->runPrint(new RunOptions(prompt: 'go', print: true, output: OutputFormat::Json), verbosity: OutputInterface::VERBOSITY_VERY_VERBOSE);

        self::assertStringContainsString('fs_read', $this->stderr->fetch());
        self::assertCount(1, json_decode($this->stdout->fetch(), true, flags: \JSON_THROW_ON_ERROR)['steps']);
    }

    /**
     * The first turn asks for an approval and ends; the decision starts a second turn that answers.
     *
     * @param array<string, mixed> $approval
     */
    private function twoTurns(array $approval, string $answer): void
    {
        $this->session->emit(['type' => 'assistant_start']);
        $this->session->emit($approval);
        $this->session->emit(['type' => 'assistant_final', 'content' => 'I need your approval first.']);
        $this->session->emit(['type' => 'turn_complete']);
        $this->session->emit(['type' => 'assistant_start']);
        $this->session->emit(['type' => 'assistant_final', 'content' => $answer]);
        $this->session->emit(['type' => 'turn_complete']);
    }

    private function runPrint(RunOptions $options, ?Settings $settings = null, int $verbosity = OutputInterface::VERBOSITY_NORMAL): int
    {
        $this->createWorkspace();
        if (null !== $this->beforeWorkspace) {
            ($this->beforeWorkspace)($this->root);
        }
        $this->stdout = new BufferedOutput();
        $this->stderr = new BufferedOutput($verbosity);

        $runner = new PrintRunner(
            new CredentialsResolver(new CredentialStore(pathOverride: $this->root.'/credentials.json')),
            $settings ?? Settings::defaults(),
            function ($credentials, string $root, bool $allowHome, PrintToolOptions $tools, bool $insecure) {
                $this->built[] = [$tools->enabled(), $insecure];
                $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, sandbox: new NoSandbox(), permissionStore: new PermissionStore(null), interactive: false);

                return new ChatSessionBundle($this->session, $runtime->workspace, $runtime->pathGuard, $runtime->registry, $runtime->permissions);
            },
            function (bool $optional): ?string {
                $this->stdinOptional = $optional;

                return $this->stdin;
            },
            $this->clock,
            fn (float $seconds) => $this->clock->advance($seconds),
        );

        return $runner->run($options, new SymfonyStyle(new ArrayInput([]), $this->stderr), $this->stdout);
    }
}
