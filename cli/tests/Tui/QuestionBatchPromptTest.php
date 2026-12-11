<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\Prompt\QuestionBatchPrompt;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Input\KeyParser;

final class QuestionBatchPromptTest extends TestCase
{
    /** @var list<array{answer: string, other: bool}>|null */
    private ?array $finished = null;
    private bool $cancelled = false;

    public function testALoneQuestionHasNoTabBarAndFinishesOnItsAnswer(): void
    {
        $prompt = $this->prompt([$this->question('Which one?', ['a', 'b'])]);

        self::assertNull($prompt->tabBar());
        self::assertStringContainsString('Which one?', $prompt->header());
        self::assertSame([['value' => 'a', 'label' => 'a'], ['value' => 'b', 'label' => 'b']], $prompt->items());

        $step = $prompt->onSelect('b', 'b');

        self::assertTrue($step->finished);
        self::assertSame([['answer' => 'b', 'other' => false]], $this->finished);
    }

    public function testSeveralQuestionsAdvanceToTheNextUnansweredTab(): void
    {
        $prompt = $this->prompt([$this->question('First?', ['x']), $this->question('Second?', ['y']), $this->question('Third?', ['z'])]);

        self::assertNotNull($prompt->tabBar());
        self::assertFalse($prompt->onSelect('x', 'x')->finished);
        self::assertStringContainsString('Second?', $prompt->header());

        // jump back to the first tab, then answer out of order: the third is still waiting
        self::assertTrue($prompt->onKey("\x1b[D", new KeyParser()));
        self::assertTrue($prompt->onKey("\x1b[D", new KeyParser()));
        self::assertStringContainsString('Third?', $prompt->header());
        self::assertFalse($prompt->onSelect('z', 'z')->finished);
        self::assertStringContainsString('Second?', $prompt->header());

        self::assertTrue($prompt->onSelect('y', 'y')->finished);
        self::assertSame(['x', 'y', 'z'], array_column($this->finished ?? [], 'answer'));
    }

    public function testRevisitingATabReselectsItsAnswer(): void
    {
        $prompt = $this->prompt([$this->question('First?', ['x', 'y']), $this->question('Second?', ['z'])]);
        $prompt->onSelect('y', 'y');

        $prompt->onKey("\x1b[D", new KeyParser());

        self::assertSame(1, $prompt->selectedIndex());
    }

    public function testLeftAndRightAreLeftToTheListWithASingleQuestion(): void
    {
        $prompt = $this->prompt([$this->question('Which one?', ['a'])]);

        self::assertFalse($prompt->onKey("\x1b[D", new KeyParser()));
        self::assertFalse($prompt->onKey("\x1b[C", new KeyParser()));
    }

    public function testOtherAsksForAFreeTextAnswer(): void
    {
        $prompt = $this->prompt([$this->question('Which one?', ['a'], allowOther: true)]);

        self::assertSame('Other…', $prompt->items()[1]['label']);
        $step = $prompt->onSelect($prompt->items()[1]['value'], 'Other…');

        self::assertFalse($step->finished);
        self::assertSame('Type your answer', $step->freeTextPlaceholder);

        self::assertTrue($prompt->onFreeText('something else')->finished);
        self::assertSame([['answer' => 'something else', 'other' => true]], $this->finished);
    }

    public function testEscapeCanDismissAQuestionAndSaysSo(): void
    {
        $prompt = $this->prompt([$this->question('Q?', ['a'])]);

        self::assertTrue($prompt->isCancellable());
        $prompt->onCancel();

        self::assertTrue($this->cancelled);
        self::assertNull($this->finished);
    }

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     */
    private function prompt(array $questions): QuestionBatchPrompt
    {
        $this->finished = null;
        $this->cancelled = false;

        return new QuestionBatchPrompt($questions, function (array $answers): void {
            $this->finished = $answers;
        }, function (): void {
            $this->cancelled = true;
        });
    }

    /**
     * @param list<string> $options
     *
     * @return array{question: string, options: list<string>, allow_other: bool}
     */
    private function question(string $text, array $options, bool $allowOther = false): array
    {
        return ['question' => $text, 'options' => $options, 'allow_other' => $allowOther];
    }
}
