<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Ai\Toolbox;

use App\Ai\Toolbox\ExplainingToolbox;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ExplainingToolboxTest extends TestCase
{
    private function toolCall(): ToolCall
    {
        return new ToolCall('call_1', 'web_fetch', ['url' => 'https://example.com/']);
    }

    /**
     * @param list<Tool> $tools
     */
    private function makeToolbox(\Throwable $failure, array $tools = []): ExplainingToolbox
    {
        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('getTools')->willReturn($tools);
        $inner->method('execute')->willThrowException($failure);

        return new ExplainingToolbox($inner);
    }

    public function testSuccessfulCallIsPassedThrough(): void
    {
        $toolCall = $this->toolCall();
        $expected = new ToolResult($toolCall, 'ok');

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($expected);

        $this->assertSame($expected, (new ExplainingToolbox($inner))->execute($toolCall));
    }

    public function testFailureReportsTheActualReasonToTheModel(): void
    {
        $toolbox = $this->makeToolbox(ToolExecutionException::executionFailed(
            $this->toolCall(),
            new \InvalidArgumentException('Parameter "method" is mandatory for tool "web_fetch".'),
        ));

        $result = $toolbox->execute($this->toolCall())->getResult();

        $this->assertIsString($result);
        $this->assertStringContainsString('Parameter "method" is mandatory', $result);
        $this->assertStringContainsString('Do not repeat the identical call', $result);
    }

    public function testLongReasonIsTruncated(): void
    {
        $toolbox = $this->makeToolbox(ToolExecutionException::executionFailed(
            $this->toolCall(),
            new \RuntimeException(str_repeat('a', 900)),
        ));

        $result = $toolbox->execute($this->toolCall())->getResult();

        $this->assertIsString($result);
        $this->assertStringContainsString('…', $result);
        $this->assertLessThan(700, mb_strlen($result));
    }

    public function testExceptionWithoutCauseStillYieldsAMessage(): void
    {
        $toolbox = $this->makeToolbox(ToolExecutionException::executionFailed($this->toolCall(), new \RuntimeException('')));

        $result = $toolbox->execute($this->toolCall())->getResult();

        $this->assertIsString($result);
        $this->assertStringContainsString('web_fetch', $result);
    }

    public function testToolChosenMessageIsKeptVerbatim(): void
    {
        $failure = new class('boom') extends \RuntimeException implements ToolExecutionExceptionInterface {
            public function getToolCallResult(): mixed
            {
                return 'The document is too large, ask for a page range.';
            }
        };

        $result = $this->makeToolbox($failure)->execute($this->toolCall())->getResult();

        $this->assertSame('The document is too large, ask for a page range.', $result);
    }

    public function testUnknownToolListsTheAvailableOnes(): void
    {
        $tools = [new Tool(new ExecutionReference('App\\Tool\\Web\\WebFetchTool'), 'web_fetch', 'Fetch a URL')];
        $toolbox = $this->makeToolbox(ToolNotFoundException::notFoundForToolCall($this->toolCall()), $tools);

        $result = $toolbox->execute($this->toolCall())->getResult();

        $this->assertIsString($result);
        $this->assertStringContainsString('was not found', $result);
        $this->assertStringContainsString('web_fetch', $result);
    }

    public function testAnUnknownToolAndATruncationAreLogged(): void
    {
        $logger = new RecordingLogger();

        $missing = $this->createStub(ToolboxInterface::class);
        $missing->method('getTools')->willReturn([]);
        $missing->method('execute')->willThrowException(ToolNotFoundException::notFoundForToolCall($this->toolCall()));
        (new ExplainingToolbox($missing, logger: $logger))->execute($this->toolCall());

        $huge = $this->createStub(ToolboxInterface::class);
        $huge->method('execute')->willReturn(new ToolResult($this->toolCall(), str_repeat('a', 25_000)));
        (new ExplainingToolbox($huge, logger: $logger))->execute($this->toolCall());

        $this->assertSame(['The model called a tool that does not exist.', 'A tool result was truncated.'], array_column($logger->records, 'message'));
        $this->assertSame('web_fetch', $logger->records[0]['context']['tool']);
        $this->assertSame(25_000, $logger->records[1]['context']['length']);
    }

    public function testOversizedSuccessfulResultIsTruncated(): void
    {
        $toolCall = $this->toolCall();
        $huge = new ToolResult($toolCall, str_repeat('a', 25_000));

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($huge);

        $result = (new ExplainingToolbox($inner))->execute($toolCall);

        $this->assertIsString($result->getResult());
        $this->assertLessThan(25_000, mb_strlen($result->getResult()));
        $this->assertStringContainsString('Truncated', $result->getResult());
        $this->assertStringContainsString('web_fetch', $result->getResult());
        $this->assertStringContainsString('Do not re-issue the identical call', $result->getResult());
    }

    public function testTruncationPreservesSources(): void
    {
        $toolCall = $this->toolCall();
        $sources = new SourceCollection([new Source('example.com', 'https://example.com/', '')]);
        $huge = new ToolResult($toolCall, str_repeat('a', 25_000), $sources);

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($huge);

        $result = (new ExplainingToolbox($inner))->execute($toolCall);

        $this->assertSame($sources, $result->getSources());
    }

    public function testResultUnderTheCapIsUntouched(): void
    {
        $toolCall = $this->toolCall();
        $expected = new ToolResult($toolCall, str_repeat('a', 19_000));

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($expected);

        $this->assertSame($expected, (new ExplainingToolbox($inner))->execute($toolCall));
    }

    public function testNullResultIsUntouched(): void
    {
        $toolCall = $this->toolCall();
        $expected = new ToolResult($toolCall, null);

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($expected);

        $this->assertSame($expected, (new ExplainingToolbox($inner))->execute($toolCall));
    }

    public function testOversizedArrayResultIsSerializedThenTruncated(): void
    {
        $toolCall = $this->toolCall();
        $expected = new ToolResult($toolCall, ['items' => array_fill(0, 5_000, 'x')]);

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($expected);

        $result = (new ExplainingToolbox($inner))->execute($toolCall);

        $this->assertIsString($result->getResult());
        $this->assertStringContainsString('Truncated', $result->getResult());
    }
}
