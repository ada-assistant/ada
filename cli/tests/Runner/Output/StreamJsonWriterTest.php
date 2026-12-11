<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Runner\Output;

use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Runner\Output\StreamJsonWriter;
use Ada\Cli\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

final class StreamJsonWriterTest extends TestCase
{
    /** @var list<string> */
    private array $lines = [];

    public function testOnlyWhatIsNewInAnAccumulatedTextGoesOut(): void
    {
        $writer = $this->writer();

        $writer->text(['stream_id' => 's1', 'content' => '']);
        $writer->text(['stream_id' => 's1', 'content' => 'Hel']);
        $writer->text(['stream_id' => 's1', 'content' => 'Hello — é']);
        $writer->text(['stream_id' => 's2', 'content' => 'Other']);

        self::assertSame([['s1', 'Hel'], ['s1', 'lo — é'], ['s2', 'Other']], array_map(static fn (array $l): array => [$l['stream_id'], $l['text']], $this->decoded()));
    }

    public function testACallOfASubTaskIsFlagged(): void
    {
        $writer = $this->writer();

        $writer->tool(new ToolCallReport('fs_read', 'a.txt', ToolCallPhase::Started, inSubtask: true));
        $writer->tool(new ToolCallReport('fs_read', 'a.txt', ToolCallPhase::Started));

        $lines = $this->decoded();
        self::assertTrue($lines[0]['in_subtask']);
        self::assertArrayNotHasKey('in_subtask', $lines[1]);
    }

    public function testAFrameReplayedAfterAReconnectionSaysNothing(): void
    {
        $writer = $this->writer();

        $writer->text(['stream_id' => 's1', 'content' => 'Hello']);
        $writer->text(['stream_id' => 's1', 'content' => 'Hello']);

        self::assertCount(1, $this->lines);
    }

    public function testARewrittenTextIsSentWholeAndFlagged(): void
    {
        $writer = $this->writer();

        $writer->text(['stream_id' => 's1', 'content' => 'I will look.']);
        $writer->text(['stream_id' => 's1', 'content' => 'Here it is.']);

        self::assertEquals(['type' => 'text', 'ts' => 1000000.0, 'stream_id' => 's1', 'text' => 'Here it is.', 'replace' => true], $this->decoded()[1]);
    }

    public function testEveryLineIsOneJsonObjectWhateverTheBytes(): void
    {
        $writer = $this->writer();

        $writer->text(['stream_id' => 's1', 'content' => "line one\nbroken \xB1 byte"]);
        $writer->line('error', ['message' => "a\r\nb"]);

        foreach ($this->lines as $line) {
            self::assertStringNotContainsString("\n", $line);
            self::assertIsArray(json_decode($line, true, flags: \JSON_THROW_ON_ERROR));
        }
        self::assertStringContainsString("\u{FFFD}", $this->decoded()[0]['text']);
    }

    private function writer(): StreamJsonWriter
    {
        return new StreamJsonWriter(function (string $line): void {
            $this->lines[] = $line;
        }, new FrozenClock());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decoded(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR), $this->lines);
    }
}
