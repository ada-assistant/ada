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

namespace App\Command;

use App\Ai\AgentFactory;
use App\Ai\ConversationContext;
use App\Ai\Debug\PromptBudgetReporter;
use App\Ai\History\ToolRounds;
use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Config\AdaConfig;
use App\Entity\Conversation;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Answers a set of questions twice on one tier, with an earlier system prompt and with the current
 * one, and writes both side by side. One completion per answer, on the real tools schema: a tool
 * the model asks for is named, never run, so nothing is searched, saved or sent.
 *
 * With --rounds the whole turn runs on the real agent, limited to the tools that only look
 * something up in public: what a turn looks like when it searches and reads before answering.
 */
#[AsCommand(
    name: 'ada:debug:prompt:compare',
    description: 'Answer a set of questions with an earlier system prompt and the current one, side by side',
)]
final readonly class DebugPromptCompareCommand
{
    // nothing here reads the owner's data, writes, sends or needs an approval
    private const array LOOKUP_TOOLS = ['web_search', 'web_fetch', 'news_search', 'news_headlines', 'weather_forecast', 'system_datetime'];

    public function __construct(
        private PromptBudgetReporter $reporter,
        private ConfiguredTiers $tiers,
        private ConfiguredPlatforms $platforms,
        private AgentFactory $agents,
        private ConversationContext $conversationContext,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'The system prompt to compare against, e.g. one written by `git show main:api/resources/prompt/assistant.md`')]
        ?string $baseline = null,
        #[Option(description: 'Agent tier that answers (defaults to the configured default tier)')]
        ?string $tier = null,
        #[Option(description: 'JSON list of {"id", "question"} (defaults to resources/prompt/eval/questions.json)')]
        ?string $questions = null,
        #[Option(description: 'Markdown file to write (defaults to var/prompt-compare-<tier>.md)')]
        ?string $out = null,
        #[Option(description: 'Output cap of each answer, in tokens')]
        int $maxTokens = 2000,
        #[Option(description: 'Run whole turns: the model really searches and reads the web before it answers')]
        bool $rounds = false,
    ): int {
        if (null === $baseline || !is_file($baseline)) {
            $io->error('Give the earlier prompt with --baseline=<file>.');

            return Command::INVALID;
        }

        $resolved = $this->tiers->resolveAny($tier);
        $set = $this->questions($questions ?? $this->projectDir.'/resources/prompt/eval/questions.json');
        $earlier = trim((string) file_get_contents($baseline));
        $variants = [
            'Baseline' => $this->reporter->assembled($resolved, $earlier),
            'Current' => $this->reporter->assembled($resolved),
        ];
        // a whole turn starts from the prompt file alone: the agent's own processors add the rest
        $prompts = ['Baseline' => $earlier, 'Current' => trim((string) file_get_contents($this->projectDir.'/resources/prompt/'.AdaConfig::promptFile($resolved->compactPrompt)))];

        $rows = [];
        $sections = [];
        $failures = [];
        foreach ($io->progressIterate($set) as $entry) {
            $row = [$entry['id']];
            $section = \sprintf("## %s\n\n> %s\n", $entry['id'], str_replace("\n", "\n> ", $entry['question']));

            foreach ($variants as $name => [$system, $tools]) {
                [$text, $called, $failure, $roundCount] = $rounds
                    ? $this->turn($resolved, $prompts[$name], $entry['question'], $maxTokens)
                    : $this->answer($resolved, $system, $tools, $entry['question'], $maxTokens);
                if (null !== $failure) {
                    $failures[] = $failure;
                }
                $row[] = mb_strlen($text);
                $tools = $this->tally($called, $roundCount);
                $row[] = $tools ?? '-';
                $section .= \sprintf("\n### %s (%d chars%s)\n\n%s\n", $name, mb_strlen($text), null === $tools ? '' : ', asks for '.$tools, '' === $text ? '_No text._' : $text);
            }

            $rows[] = $row;
            $sections[] = $section;
        }

        // a provider that refuses every call (a missing key, an unknown model) leaves nothing to read
        if (\count($failures) === 2 * \count($set) && [] !== $failures) {
            $io->error(\sprintf('The "%s" tier answered none of the questions: %s', $resolved->name, $failures[0]));

            return Command::FAILURE;
        }

        $path = $out ?? \sprintf('%s/var/prompt-compare-%s.md', $this->projectDir, $resolved->name);
        file_put_contents($path, $this->document($resolved, $rows, $sections));

        $io->table(['Question', 'Baseline chars', 'Baseline tools', 'Current chars', 'Current tools'], $rows);
        if ([] !== $failures) {
            $io->warning(\sprintf('%d of %d calls failed, the first with: %s', \count($failures), 2 * \count($set), $failures[0]));
        }
        $io->success(\sprintf('%d questions answered twice on "%s" (%s): %s', \count($set), $resolved->name, $resolved->model, $path));

        return Command::SUCCESS;
    }

    /**
     * @param list<Tool> $tools
     *
     * @return array{0: string, 1: list<string>, 2: ?string, 3: null} the text of the answer, the tools it asked for, and why the call failed
     */
    private function answer(Tier $tier, string $system, array $tools, string $question, int $maxTokens): array
    {
        $options = $tier->callOptions(['max_tokens' => $maxTokens]);
        $options['stream'] = false;
        if ([] !== $tools) {
            $options['tools'] = $tools;
        }

        try {
            $result = $this->platforms->get($tier->platform)
                ->invoke($tier->model, new MessageBag(Message::forSystem($system), Message::ofUser($question)), $options)
                ->getResult();
        } catch (\Throwable $e) {
            return ['', [], $e->getMessage(), null];
        }

        if ($result instanceof ToolCallResult) {
            return ['', array_map(static fn (ToolCall $call): string => $call->getName(), $result->getContent()), null, null];
        }

        return [$result instanceof TextResult ? trim($result->getContent()) : \sprintf('_Unreadable result (%s)._', $result::class), [], null, null];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: ?string, 3: ?int} the answer of the whole turn, the tools it ran, why it failed, and its tool rounds
     */
    private function turn(Tier $tier, string $prompt, string $question, int $maxTokens): array
    {
        $asked = Message::ofUser($question);
        $transcript = new MessageBag(Message::forSystem($prompt), $asked);
        $options = $tier->callOptions(['max_tokens' => $maxTokens]);
        $options['stream'] = false;
        $options['tools'] = array_values(array_intersect(self::LOOKUP_TOOLS, $this->reporter->allToolNames($tier->name)));

        // the processors read the tier of the conversation, as in ada:ai:warmup
        $previous = $this->conversationContext->get();
        $this->conversationContext->set((new Conversation())->setModel($tier->name));

        try {
            $result = $this->agents->agentFor($tier)->call($transcript, $options)->getResult();
        } catch (\Throwable $e) {
            return ['', [], $e->getMessage(), null];
        } finally {
            null === $previous ? $this->conversationContext->reset() : $this->conversationContext->set($previous);
        }

        $called = [];
        $toolRounds = ToolRounds::fromTranscript($transcript, $asked);
        foreach ($toolRounds as $round) {
            array_push($called, ...array_column($round['calls'], 'name'));
        }

        return [$result instanceof TextResult ? trim($result->getContent()) : '', $called, null, \count($toolRounds)];
    }

    /**
     * @param list<string> $called
     */
    private function tally(array $called, ?int $rounds): ?string
    {
        if ([] === $called) {
            return null;
        }

        $names = [];
        foreach (array_count_values($called) as $name => $count) {
            $names[] = 1 === $count ? $name : \sprintf('%s ×%d', $name, $count);
        }

        return implode(', ', $names).(null === $rounds ? '' : \sprintf(' in %d rounds', $rounds));
    }

    /**
     * @return list<array{id: string, question: string}>
     */
    private function questions(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!\is_array($decoded)) {
            throw new \RuntimeException(\sprintf('"%s" is not a JSON list of questions.', $path));
        }

        $set = [];
        foreach ($decoded as $index => $entry) {
            if (\is_array($entry) && \is_string($entry['question'] ?? null) && '' !== trim($entry['question'])) {
                $set[] = ['id' => (string) ($entry['id'] ?? $index), 'question' => $entry['question']];
            }
        }

        return $set;
    }

    /**
     * @param list<list<int|string>> $rows
     * @param list<string>           $sections
     */
    private function document(Tier $tier, array $rows, array $sections): string
    {
        $table = "| Question | Baseline chars | Baseline tools | Current chars | Current tools |\n|---|---|---|---|---|\n";
        foreach ($rows as $row) {
            $table .= '| '.implode(' | ', $row)." |\n";
        }

        return \sprintf("# Prompt comparison: tier \"%s\" (%s)\n\n%s\n%s", $tier->name, $tier->model, $table, implode("\n", $sections));
    }
}
