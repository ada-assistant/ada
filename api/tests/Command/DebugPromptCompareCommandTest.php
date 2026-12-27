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

namespace App\Tests\Command;

use App\Ai\ConversationContext;
use App\Tests\Double\FakeAgent;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DebugPromptCompareCommandTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-prompt-compare-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/baseline.md', "# System — ada agent\n\nThe earlier prompt.");
        file_put_contents($this->dir.'/questions.json', json_encode([
            ['id' => 'sky', 'question' => 'Why is the sky blue?'],
            ['id' => 'news', 'question' => 'What happened today?'],
        ], \JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testEachQuestionIsAnsweredWithBothPromptsAndAToolIsNamedNotRun(): void
    {
        self::bootKernel();
        /** @var list<array<string, mixed>> $bodies */
        $bodies = [];
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $bodies[] = $body;
            $earlier = str_contains((string) $body['messages'][0]['content'], 'The earlier prompt.');
            $message = !$earlier && str_contains((string) $body['messages'][1]['content'], 'today')
                ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"news"}']],
                    ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"headlines"}']],
                    ['id' => 'call_3', 'type' => 'function', 'function' => ['name' => 'system_datetime', 'arguments' => '{}']],
                ]]
                : ['role' => 'assistant', 'content' => $earlier ? 'Short.' : 'A developed answer.'];

            return new MockResponse(json_encode([
                'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $tester = new CommandTester((new Application(self::$kernel))->find('ada:debug:prompt:compare'));
        $status = $tester->execute(['--baseline' => $this->dir.'/baseline.md', '--questions' => $this->dir.'/questions.json', '--out' => $this->dir.'/out.md', '--tier' => 'fast']);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        // two questions, two prompts, and no second round for the tool the model asked for
        self::assertCount(4, $bodies);
        self::assertSame($bodies[0]['tools'], $bodies[1]['tools']);
        self::assertStringContainsString('# Available Skills', (string) $bodies[0]['messages'][0]['content']);
        self::assertStringContainsString('## Answering', (string) $bodies[1]['messages'][0]['content']);

        $document = (string) file_get_contents($this->dir.'/out.md');
        self::assertStringContainsString('| sky | 6 | - | 19 | - |', $document);
        self::assertStringContainsString('| news | 6 | - | 0 | web_search ×2, system_datetime |', $document);
        self::assertStringContainsString("### Baseline (6 chars)\n\nShort.", $document);
        self::assertStringContainsString('### Current (0 chars, asks for web_search ×2, system_datetime)', $document);
    }

    public function testAProviderThatRefusesEveryCallIsAFailureAndWritesNothing(): void
    {
        self::bootKernel();
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(new MockResponse('{"message":"Unauthorized"}', ['http_code' => 401])));

        $tester = new CommandTester((new Application(self::$kernel))->find('ada:debug:prompt:compare'));
        $status = $tester->execute(['--baseline' => $this->dir.'/baseline.md', '--questions' => $this->dir.'/questions.json', '--out' => $this->dir.'/out.md', '--tier' => 'fast']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('answered none of the questions', $tester->getDisplay());
        self::assertFileDoesNotExist($this->dir.'/out.md');
    }

    // the suite's agent is a double: what is checked is that a whole turn goes through it and not through one completion
    public function testWithRoundsEachAnswerIsAWholeTurnOfTheAgent(): void
    {
        self::bootKernel();
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(static fn () => throw new \LogicException('a whole turn goes through the agent')));

        $tester = new CommandTester((new Application(self::$kernel))->find('ada:debug:prompt:compare'));
        $status = $tester->execute(['--baseline' => $this->dir.'/baseline.md', '--questions' => $this->dir.'/questions.json', '--out' => $this->dir.'/out.md', '--tier' => 'fast', '--rounds' => true]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(4, substr_count((string) file_get_contents($this->dir.'/out.md'), FakeAgent::ANSWER));
        self::assertNull(self::getContainer()->get(ConversationContext::class)->get());
    }

    public function testItAsksForTheEarlierPrompt(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:debug:prompt:compare'));

        self::assertSame(Command::INVALID, $tester->execute([]));
        self::assertStringContainsString('--baseline', $tester->getDisplay());
    }
}
