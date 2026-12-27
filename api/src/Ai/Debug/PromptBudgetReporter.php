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

namespace App\Ai\Debug;

use App\Ai\AgentFactory;
use App\Ai\Context\TokenEstimator;
use App\Ai\ConversationContext;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Round\Round;
use App\Ai\Round\RoundProcessorInterface;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Config\AdaConfig;
use App\Entity\Conversation;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Contract\Normalizer\ToolNormalizer;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Measures the fixed per-turn overhead: what every completion re-sends before the conversation
 * itself. Feeds ada:debug:prompt and the PromptBudgetTest ratchet.
 *
 * It replays the real input and round processors rather than re-deriving the assembled prompt, so
 * the numbers cannot drift from what AssistantStreamer actually sends. Only App\Ai\InputProcessor\*
 * (the once-per-turn system sections and gating) and every App\Ai\Round\* processor (the tool
 * ordering RoundAwarePlatform applies per round — see its docblock) are run: the vendor toolbox
 * processor is replaced here by asking the toolbox directly, and the vendor system-prompt
 * processor by reading the same file AdaExtension::agentConfig() points it at.
 *
 * @phpstan-import-type ToolBudget from PromptBudgetReport
 */
final readonly class PromptBudgetReporter
{
    /**
     * Same flags as the platform's JsonBodyEncodingTrait, so the char counts are the ones that
     * actually travel — escaped quotes and non-ASCII punctuation are not free.
     */
    private const int JSON_FLAGS = \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_THROW_ON_ERROR;

    /**
     * @param iterable<InputProcessorInterface> $processors      priority-sorted by the tagged iterator
     * @param iterable<RoundProcessorInterface> $roundProcessors priority-sorted by the tagged iterator
     */
    public function __construct(
        // the one agent's toolbox, the same for every tier before any gating
        #[Autowire(service: 'ai.toolbox.'.AgentFactory::AGENT)]
        private ToolboxInterface $toolbox,
        #[AutowireIterator('ai.agent.input_processor')]
        private iterable $processors,
        #[AutowireIterator('app.ai.round_processor')]
        private iterable $roundProcessors,
        private ConfiguredTiers $configuredTiers,
        private ConversationContext $conversationContext,
        private TokenEstimator $estimator,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function report(?string $tierName = null): PromptBudgetReport
    {
        $tier = $this->configuredTiers->resolveAny($tierName);
        [$system, $tools] = $this->assemble($tier);

        return new PromptBudgetReport(
            tier: $tier->name,
            model: $tier->model,
            systemPrompt: $system,
            systemSections: $this->sections($system),
            systemChars: mb_strlen($system),
            toolsPayload: $this->encode($this->normalize($tools)),
            tools: $this->toolBudgets($tools),
        );
    }

    public function tokens(int $chars): int
    {
        return $this->estimator->fromChars($chars);
    }

    /**
     * Every tool the tier's toolbox holds, before any gating — what a skill's `tools:` front
     * matter may legitimately name, and what the metadata architecture test walks.
     *
     * @return list<Tool>
     */
    public function allTools(?string $tierName = null): array
    {
        $this->configuredTiers->resolveAny($tierName);

        return $this->tools();
    }

    /**
     * @return list<string>
     */
    public function allToolNames(?string $tierName = null): array
    {
        return array_map(static fn (Tool $tool): string => $tool->getName(), $this->allTools($tierName));
    }

    /**
     * The OpenAI-compatible body of a prefill-only completion. Piping it into a backend's
     * /v1/chat/completions is the only way to get the true tokenizer count (usage.prompt_tokens)
     * and the real prefill duration — everything else here is a chars-per-token heuristic.
     */
    public function requestBody(?string $tierName = null): string
    {
        $tier = $this->configuredTiers->resolveAny($tierName);
        [$system, $tools] = $this->assemble($tier);

        return $this->encode([
            'model' => $tier->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => '.'],
            ],
            'tools' => $this->normalize($tools),
            'max_tokens' => 1,
            'stream' => false,
        ], pretty: true);
    }

    /**
     * The system message and the tools of a first completion on the tier, as the processors build
     * them. A base prompt given here stands for the tier's own file: what ada:debug:prompt:compare
     * replays an earlier version of the prompt with.
     *
     * @return array{0: string, 1: list<Tool>}
     */
    public function assembled(Tier $tier, ?string $basePrompt = null): array
    {
        return $this->assemble($tier, $basePrompt);
    }

    /**
     * @return array{0: string, 1: list<Tool>}
     */
    private function assemble(Tier $tier, ?string $basePrompt = null): array
    {
        // the processors read the tier from the conversation: without one, a profile's static tools,
        // exclusions and wording would not show in the report
        $previous = $this->conversationContext->get();
        $this->conversationContext->set((new Conversation())->setModel($tier->name));

        try {
            return $this->replay($tier, $basePrompt);
        } finally {
            null === $previous ? $this->conversationContext->reset() : $this->conversationContext->set($previous);
        }
    }

    /**
     * @return array{0: string, 1: list<Tool>}
     */
    private function replay(Tier $tier, ?string $basePrompt = null): array
    {
        $model = $tier->model;
        $input = new Input($model, new MessageBag(Message::forSystem($basePrompt ?? $this->basePrompt($tier->compactPrompt))), [
            'tools' => $this->tools(),
            // what App\Ai\TierAgent adds to a real call: the tier's own processors read it
            RoutingPlatform::TIER_OPTION => $tier->name,
        ]);

        foreach ($this->processors as $processor) {
            if (str_starts_with($processor::class, 'App\\Ai\\InputProcessor\\')) {
                $processor->processInput($input);
            }
        }

        // the once-per-turn chain is done; RoundAwarePlatform's own chain runs once per round,
        // on $options['tools'] as it stands right before the network call — see its docblock
        $round = new Round($model, $input->getMessageBag(), $input->getOptions());
        foreach ($this->roundProcessors as $processor) {
            $processor->process($round);
        }

        /** @var list<Tool> $tools */
        $tools = array_values($round->getOptions()['tools'] ?? []);

        return [(string) ($round->getMessageBag()->getSystemMessage()?->getContent() ?? ''), $tools];
    }

    /**
     * @return list<Tool>
     */
    private function tools(): array
    {
        return array_values($this->toolbox->getTools());
    }

    private function basePrompt(bool $compact): string
    {
        // the very file TierSystemPromptInputProcessor feeds the vendor SystemPromptInputProcessor
        $path = $this->projectDir.'/resources/prompt/'.AdaConfig::promptFile($compact);
        $content = file_get_contents($path);

        if (false === $content) {
            throw new \RuntimeException(\sprintf('Unable to read the system prompt at "%s".', $path));
        }

        return trim($content);
    }

    /**
     * @return array<string, int>
     */
    private function sections(string $system): array
    {
        $chunks = preg_split('/^(?=# )/m', $system, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        $sections = [];
        foreach ($chunks as $chunk) {
            $heading = trim(strtok($chunk, "\n") ?: '(untitled)');
            $sections[$heading] = mb_strlen($chunk);
        }

        return $sections;
    }

    /**
     * @param list<Tool> $tools
     *
     * @return list<array<string, mixed>>
     */
    private function normalize(array $tools): array
    {
        $normalizer = new ToolNormalizer();

        return array_map(static fn (Tool $tool): array => $normalizer->normalize($tool), $tools);
    }

    /**
     * @param list<Tool> $tools
     *
     * @return list<ToolBudget> heaviest prose first — the work list for a description rewrite
     */
    private function toolBudgets(array $tools): array
    {
        $budgets = [];
        foreach ($tools as $tool) {
            $parameters = $tool->getParameters();

            // deliberately loosened from the vendor JsonSchema shape, which declares `description`
            // as always present: MethodDescriber omits the key entirely for a parameter with no
            // @param text, which is exactly the state this reporter exists to measure
            /** @var array<string, mixed> $properties */
            $properties = $parameters['properties'] ?? [];

            $paramDescriptions = 0;
            foreach ($properties as $property) {
                if (\is_array($property) && \is_string($property['description'] ?? null)) {
                    $paramDescriptions += mb_strlen($property['description']);
                }
            }

            $description = mb_strlen($tool->getDescription());

            $budgets[] = [
                'name' => $tool->getName(),
                'total' => mb_strlen($this->encode((new ToolNormalizer())->normalize($tool))),
                'description' => $description,
                'schema' => null === $parameters ? 0 : mb_strlen($this->encode($parameters)),
                'params' => \count($properties),
                'param_descriptions' => $paramDescriptions,
                'prose' => $description + $paramDescriptions,
            ];
        }

        usort($budgets, static fn (array $a, array $b): int => $b['prose'] <=> $a['prose']);

        return $budgets;
    }

    private function encode(mixed $value, bool $pretty = false): string
    {
        return json_encode($value, self::JSON_FLAGS | ($pretty ? \JSON_PRETTY_PRINT : 0));
    }
}
