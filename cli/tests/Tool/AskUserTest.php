<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Tool\AskUser;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AskUserTest extends TestCase
{
    private PendingQuestion $pending;
    private AskUser $tool;

    protected function setUp(): void
    {
        $this->pending = new PendingQuestion();
        $handle = new ConversationHandle();
        $handle->set('conv-1');
        $this->tool = new AskUser($this->pending, $handle);
    }

    public function testItReturnsAtOnceAndKeepsTheQuestionsForTheScreen(): void
    {
        $result = json_decode($this->tool->call(['questions' => [['question' => 'Which approach?', 'options' => ['A', 'B'], 'allow_other' => false]]]), true);

        self::assertSame('asked', $result['status']);
        self::assertSame(1, $result['questions']);
        self::assertSame([['question' => 'Which approach?', 'options' => ['A', 'B'], 'allow_other' => false]], $this->pending->questions('conv-1'));
        self::assertNull($this->pending->questions('another'), 'a question belongs to its conversation');
    }

    public function testOtherIsAllowedByDefault(): void
    {
        $this->tool->call(['questions' => [['question' => 'Which?', 'options' => ['A']]]]);

        self::assertTrue($this->pending->questions('conv-1')[0]['allow_other']);
    }

    public function testAQuestionWithoutOptionsIsAFreeTextAnswer(): void
    {
        $this->tool->call(['questions' => [['question' => 'Name?', 'allow_other' => false]]]);

        $question = $this->pending->questions('conv-1')[0];
        self::assertSame([], $question['options']);
        self::assertTrue($question['allow_other'], 'otherwise nothing could be answered');
    }

    public function testTerminalControlBytesAreStripped(): void
    {
        $this->tool->call(['questions' => [['question' => "Sure?\x1b]52;c;ZXZpbA==\x07", 'options' => ["Yes\x1b[2J"]]]]);

        $question = $this->pending->questions('conv-1')[0];
        self::assertStringNotContainsString("\x1b", $question['question'].$question['options'][0]);
        self::assertStringNotContainsString("\x07", $question['question']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testItRefusesAMalformedCall(array $arguments): void
    {
        $this->expectException(ToolCallException::class);

        $this->tool->call($arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no questions' => [[]];
        yield 'an empty list' => [['questions' => []]];
        yield 'five questions' => [['questions' => array_fill(0, 5, ['question' => 'Q?'])]];
        yield 'no text' => [['questions' => [['options' => ['A']]]]];
        yield 'a blank text' => [['questions' => [['question' => '  ']]]];
        yield 'seven options' => [['questions' => [['question' => 'Q?', 'options' => ['1', '2', '3', '4', '5', '6', '7']]]]];
        yield 'an option that is not a string' => [['questions' => [['question' => 'Q?', 'options' => [1]]]]];
    }

    public function testNothingIsKeptWhenTheCallIsRefused(): void
    {
        try {
            $this->tool->call(['questions' => []]);
        } catch (ToolCallException) {
        }

        self::assertNull($this->pending->questions('conv-1'));
    }

    public function testItIsReadOnlyAndNeedsAConversation(): void
    {
        self::assertTrue($this->tool->readOnly());

        $this->expectException(\LogicException::class);
        (new AskUser(new PendingQuestion(), new ConversationHandle()))->call(['questions' => [['question' => 'Q?']]]);
    }
}
