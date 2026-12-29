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

namespace App\Config;

use App\Enum\PrivacyLevel;
use App\Enum\ProviderType;
use Cron\CronExpression;

/**
 * Reads and validates the configuration of the instance (the document App\Config\InstanceConfigStore
 * keeps). A plain value object with no dependencies: a section is validated when it is read.
 *
 * @phpstan-type ReasoningModeConfig array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}
 * @phpstan-type ReasoningConfig array<string, ReasoningModeConfig>
 * @phpstan-type ModelConfig array{platform: string, model: string, options: array<string, mixed>,
 *   reasoning: ReasoningConfig|null, privacy: string, inline_memory: bool, static_tools: bool, compact_prompt: bool, exclude_tools: list<string>, output: string, path: string|null, vision: bool, quota_cost: int, quota_multiplier: float, context_budget_tokens?: int|null, name: string, price: array<string, float>|null}
 * @phpstan-type AgentTier array{platform: string, model: string, options: array<string, mixed>,
 *   reasoning: ReasoningConfig|null, label: string, description: string, quota_multiplier: float, model_ref?: string,
 *   is_default: bool, surfaces?: list<string>, privacy: string, inline_memory: bool, static_tools?: bool, compact_prompt?: bool, exclude_tools?: list<string>, vision: bool, context_budget_tokens?: int|null}
 */
final class AdaConfig
{
    // the plain numbers of "advanced": section ("" is advanced itself) => key => [variable, default, kind, minimum]
    private const NUMBERS = [
        '' => [
            'max_tool_calls' => ['ADA_MAX_TOOL_CALLS', '20', 'whole', 1],
            'max_output_tokens' => ['ADA_MAX_OUTPUT_TOKENS', '8192', 'whole', 1],
            'http_timeout' => ['ADA_HTTP_TIMEOUT', '90', 'number', 1],
            'streaming_flush_interval' => ['ADA_STREAMING_FLUSH_INTERVAL', '0.08', 'number', 0],
            'context_budget_tokens' => ['ADA_CONTEXT_BUDGET_TOKENS', '128000', 'whole', 0],
            'context_keep_tool_results' => ['ADA_CONTEXT_KEEP_TOOL_RESULTS', '3', 'whole', 0],
        ],
        'memory' => [
            'keep_recent' => ['ADA_MEMORY_KEEP_RECENT', '5', 'whole', 0],
            'buffer_threshold' => ['ADA_MEMORY_BUFFER_THRESHOLD', '10', 'whole', 0],
            'buffer_tokens' => ['ADA_MEMORY_BUFFER_TOKENS', '0', 'whole', 0],
            'fold_chars' => ['ADA_MEMORY_FOLD_CHARS', '40000', 'whole', 1000],
            'max_souvenirs' => ['ADA_MEMORY_MAX_SOUVENIRS', '40', 'whole', 0],
            'max_chars' => ['ADA_MEMORY_MAX_CHARS', '4000', 'whole', 0],
            'max_themes' => ['ADA_MEMORY_MAX_THEMES', '30', 'whole', 0],
            'min_facts_per_theme' => ['ADA_MEMORY_MIN_FACTS_PER_THEME', '2', 'whole', 0],
            'min_facts_per_subject' => ['ADA_MEMORY_MIN_FACTS_PER_SUBJECT', '3', 'whole', 0],
            'min_days_per_subject' => ['ADA_MEMORY_MIN_DAYS_PER_SUBJECT', '2', 'whole', 0],
            'subject_labels_per_pass' => ['ADA_MEMORY_SUBJECT_LABELS_PER_PASS', '60', 'whole', 0],
            'inline_summary_chars' => ['ADA_MEMORY_INLINE_SUMMARY_CHARS', '300', 'whole', 0],
            'extractions_per_night' => ['ADA_MEMORY_EXTRACTIONS_PER_NIGHT', '5', 'whole', 0],
            'archive_days' => ['ADA_MEMORY_ARCHIVE_DAYS', '30', 'whole', 0],
            'synthesis_chars' => ['ADA_MEMORY_SYNTHESIS_CHARS', '1500', 'whole', 0],
        ],
        'device' => [
            'call_timeout' => ['ADA_DEVICE_CALL_TIMEOUT', '60', 'whole', 1],
            // a terminal turn runs builds and test suites; it still has to end before the queue hands it out again (1200 s)
            'turn_budget' => ['ADA_DEVICE_TURN_BUDGET', '900', 'whole', 1],
            'online_grace' => ['ADA_DEVICE_ONLINE_GRACE', '45', 'whole', 1],
            // a terminal turn reads, edits and checks: it needs far more rounds than a chat answer
            'max_tool_calls' => ['ADA_DEVICE_MAX_TOOL_CALLS', '60', 'whole', 1],
            // a sub-task of a terminal explores a code base: three times what a sub-task of a scheduled run needs
            'subtask_tool_calls' => ['ADA_DEVICE_SUBTASK_TOOL_CALLS', '30', 'whole', 1],
            // days without activity after which a terminal conversation is deleted, shared with the web app or not
            'conversation_retention_days' => ['ADA_DEVICE_CONVERSATION_RETENTION_DAYS', '30', 'whole', 1],
        ],
        'attachments' => [
            'max_file_size_mb' => ['ADA_ATTACHMENT_MAX_FILE_MB', '10', 'whole', 1],
            'max_per_message' => ['ADA_ATTACHMENT_MAX_PER_MESSAGE', '5', 'whole', 1],
            'max_total_mb' => ['ADA_ATTACHMENT_MAX_TOTAL_MB', '30', 'whole', 1],
            'max_extracted_chars' => ['ADA_ATTACHMENT_MAX_TEXT_CHARS', '24000', 'whole', 1],
        ],
    ];

    // everything else an env variable carries
    private const ENV_DEFAULTS = [
        'ADA_MEMORY_DREAM_ENABLED' => '0',
        'ADA_MEMORY_DREAM_EVERY_DAYS' => '7',
        'ADA_MEMORY_DREAM_CONVERSATIONS' => '15',
        'ADA_MEMORY_OPTIONS' => '{"temperature":0.1}',
        'ADA_SUBAGENT_MAX_DELEGATIONS' => '3',
        'ADA_SUBAGENT_MAX_TOOL_CALLS' => '10',
        'ADA_SUBAGENT_MAX_OUTPUT_TOKENS' => '4096',
        'ADA_SUBAGENT_MAX_DURATION' => '600',
        'ADA_SUBAGENT_DIRECT_READS' => '3',
        'ADA_TRIGGERS_MAX_RUNS_PER_DAY' => '24',
        'ADA_BACKUP_SCHEDULE' => '',
        'ADA_BACKUP_KEEP' => '7',
        'ADA_ARTIFACT_MAX_CONTENT_KB' => '512',
        'ADA_ARTIFACT_MAX_VERSIONS' => '50',
        'ADA_ARTIFACT_MAX_FILE_CHARS' => '400000',
        'ADA_STORAGE_MAX_MB' => '500',
        'ADA_AUDIT_RETENTION_DAYS' => '365',
        'ADA_AUDIT_STORE_IP' => '1',
        'ADA_USAGE_ALERT_THRESHOLD' => '80',
        'ADA_USAGE_RETENTION_MONTHS' => '24',
        'ADA_WEB_SEARCH_API_KEY' => '',
        // derived: no model configured is the fail-closed default, no tier named runs sub-tasks on the default one
        'ADA_MEMORY_MODEL_PRIVACY' => 'public',
        'ADA_SUBAGENT_TIER' => '',
    ];

    // what a profile sets for the keys a model leaves out; a key written in the model always wins,
    // "exclude_tools" included (it replaces the profile's list, [] keeps every tool)
    public const array PROFILES = [
        'standard' => ['static_tools' => false, 'inline_memory' => true, 'compact_prompt' => false, 'exclude_tools' => []],
        // whole groups, never part of one: the files skill, artifacts, notifications, news
        'small' => ['static_tools' => true, 'inline_memory' => false, 'compact_prompt' => true, 'exclude_tools' => [
            'csv_create', 'xlsx_create', 'docx_create', 'pdf_create', 'file_create',
            'artifact_create', 'artifact_update', 'artifact_rewrite', 'artifact_read', 'artifact_list', 'artifact_search',
            'notify_user',
            'news_headlines', 'news_search',
        ]],
    ];

    // the system prompt file a model reads, by its compact_prompt flag (resources/prompt/)
    public static function promptFile(bool $compact): string
    {
        return $compact ? 'assistant.compact.md' : 'assistant.md';
    }

    public const string NAME_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    private const TIER_SURFACES = ['web', 'cli'];
    public const array SECTIONS = ['platforms', 'models', 'agents', 'sso', 'channels', 'web_search', 'advanced'];

    private const ADVANCED_KEYS = ['max_tool_calls', 'max_output_tokens', 'http_timeout', 'streaming_flush_interval', 'context_budget_tokens', 'context_keep_tool_results', 'memory', 'subagent', 'device', 'attachments', 'artifacts', 'triggers', 'backup', 'audit', 'usage', 'quota', 'voice'];

    // the chat transport's redelivery timeout is 1200s and the whole turn has to fit in it, not only the delegations
    private const SUBAGENT_MAX_DURATION_CEILING = 900;

    public const OUTPUT_TEXT = 'text';
    public const OUTPUT_IMAGE = 'image';
    public const OUTPUT_AUDIO = 'audio';
    public const OUTPUT_VIDEO = 'video';
    // not a value of "modalities.output": what a model that reads audio and writes text is, {"input": ["audio"]}
    public const OUTPUT_TRANSCRIPTION = 'transcription';

    private const OUTPUTS = [self::OUTPUT_TEXT, self::OUTPUT_IMAGE, self::OUTPUT_AUDIO, self::OUTPUT_VIDEO];

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(#[\SensitiveParameter] private readonly array $data)
    {
    }

    /**
     * @param array<array-key, mixed> $data the document as stored (empty for an instance never configured)
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        if (\array_key_exists('plugins', $data)) {
            throw new InvalidConfigException('Ada config: the "plugins" section was removed along with the plugin system. Weather, news and web search are built in: the web search key is "web_search": {"api_key": "…"} and an SSO provider goes under "sso".');
        }

        self::assertKnownKeys($data, self::SECTIONS, '');
        if (\is_array($data['advanced'] ?? null)) {
            if (\array_key_exists('utility', $data['advanced'])) {
                throw new InvalidConfigException('Ada config: "advanced.utility" was removed. Titles and task drafts now run on the conversation\'s own model; the memory pipeline runs on "advanced.memory.model" (the default tier\'s model when unset).');
            }
            self::assertKnownKeys($data['advanced'], self::ADVANCED_KEYS, 'advanced.');
        }

        /* @var array<string, mixed> $data */
        return new self($data);
    }

    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidConfigException(\sprintf('Ada config: invalid JSON: %s', $e->getMessage()), 0, $e);
        }

        if (!\is_array($data)) {
            throw new InvalidConfigException('Ada config: the document must be a JSON object.');
        }

        return self::fromArray($data);
    }

    /**
     * @return array<string, mixed> the document as it was given, secrets included
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Every accessor validates its own section when it is read: reading them all is the whole check,
     * references across sections included.
     *
     * @throws InvalidConfigException
     */
    public function validate(): void
    {
        try {
            $this->platforms();
            $this->models();
            $this->agentTiers();
            $this->memoryModel();
            foreach ([self::OUTPUT_IMAGE, self::OUTPUT_AUDIO, self::OUTPUT_VIDEO] as $output) {
                $this->mediaModel($output);
            }
            $this->voice();
            $this->subagentTier();
            $this->assertNumbers();
            $this->webSearchApiKey();
            $this->defaultQuota();
            $this->ssoProviders();
            $this->channels();
            $this->toEnvVars();
        } catch (InvalidConfigException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new InvalidConfigException($e->getMessage(), 0, $e);
        }
    }

    /**
     * A misspelt key would otherwise be ignored and its default applied in silence.
     *
     * @param array<array-key, mixed> $section
     * @param list<string>            $known
     */
    private static function assertKnownKeys(array $section, array $known, string $prefix): void
    {
        $unknown = array_diff(array_map(strval(...), array_keys($section)), $known);
        if ([] !== $unknown) {
            throw new \RuntimeException(\sprintf('Ada config: unknown key "%s%s". Accepted here: "%s".', $prefix, array_first($unknown), implode('", "', $known)));
        }
    }

    /**
     * Agent tiers, in the configuration's declaration order (= UI order). Exactly one row carries
     * is_default once the list is non-empty, so no consumer re-implements the fallback rule
     * (see App\Ai\Tier\ConfiguredTiers).
     *
     * @return array<string, AgentTier>
     */
    public function agentTiers(): array
    {
        $agents = \is_array($this->data['agents'] ?? null) ? $this->data['agents'] : [];

        $models = $this->models();

        $tiers = [];
        $defaultName = null;

        foreach ($agents as $name => $entry) {
            // the name becomes a service id segment (ai.agent.<name>)
            if (!\is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                throw new \RuntimeException(\sprintf('Ada config: invalid agent tier name "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $name));
            }

            if (\is_string($entry)) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" must be a JSON object. The "%s": "%s" shorthand is gone — use {"model": "%s", "label": "…"} instead.', $name, $name, $entry, $entry));
            }

            if (!\is_array($entry)) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" must be a JSON object.', $name));
            }

            $modelRef = $this->str($entry['model'] ?? null);
            if ('' === $modelRef) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" is missing a "model".', $name));
            }

            if (!isset($models[$modelRef])) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" references unknown model "%s" (not defined in "models").', $name, $modelRef));
            }

            if (self::OUTPUT_TEXT !== $models[$modelRef]['output']) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" references model "%s" whose %s: a tier chats, so it needs a text model.', $name, $modelRef, self::modality($models[$modelRef]['output'], ' is ')));
            }

            $multiplier = $entry['quota_multiplier'] ?? 1;
            if (!\is_int($multiplier) && !\is_float($multiplier)) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" key "quota_multiplier" must be a number.', $name));
            }
            // 0 is legitimate: a self-hosted model costs nothing, so its tier never eats into a quota
            if ($multiplier < 0) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" key "quota_multiplier" must not be negative.', $name));
            }

            // a leftover "internal": false is just as stale as a true one, so key presence — not its
            // value — is what we reject
            if (\array_key_exists('internal', $entry)) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" carries the removed "internal" flag. Titles now run on the model of their conversation and the memory on the "models" entry named by "advanced.memory.model" — drop "internal" here, set "advanced": {"memory": {"model": "…"}} instead.', $name));
            }

            if (isset($entry['default']) && !\is_bool($entry['default'])) {
                throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" key "default" must be a boolean.', $name));
            }

            if (true === ($entry['default'] ?? false)) {
                if (null !== $defaultName) {
                    throw new \RuntimeException(\sprintf('Ada config: agent tiers "%s" and "%s" are both marked "default": true. At most one tier may be the default.', $defaultName, $name));
                }
                $defaultName = $name;
            }

            $label = $this->str($entry['label'] ?? null);
            $surfaces = $this->tierSurfaces($name, $entry['surfaces'] ?? null);

            $tiers[$name] = [
                'model_ref' => $modelRef,
                'platform' => $models[$modelRef]['platform'],
                'model' => $models[$modelRef]['model'],
                'options' => $models[$modelRef]['options'],
                'reasoning' => $models[$modelRef]['reasoning'],
                'privacy' => $models[$modelRef]['privacy'],
                'label' => '' !== $label ? $label : $name,
                'description' => $this->str($entry['description'] ?? null),
                'quota_multiplier' => (float) $multiplier,
                'is_default' => false,
                'surfaces' => $surfaces,
                'inline_memory' => $models[$modelRef]['inline_memory'],
                'vision' => $models[$modelRef]['vision'],
                'context_budget_tokens' => $models[$modelRef]['context_budget_tokens'] ?? null,
                'static_tools' => $models[$modelRef]['static_tools'],
                'compact_prompt' => $models[$modelRef]['compact_prompt'],
                'exclude_tools' => $models[$modelRef]['exclude_tools'],
            ];
        }

        if ([] === $tiers) {
            return [];
        }

        foreach (self::TIER_SURFACES as $surface) {
            $offered = array_filter($tiers, static fn (array $tier): bool => \in_array($surface, $tier['surfaces'], true));
            if ([] === $offered) {
                throw new \RuntimeException(\sprintf('Ada config: no agent tier is available on "%s". Add "%s" to the "surfaces" of at least one tier in "agents".', $surface, $surface));
            }
        }

        // no explicit flag: the first declared tier is the default
        $defaultName ??= array_key_first($tiers);

        $tiers[$defaultName]['is_default'] = true;

        return $tiers;
    }

    /**
     * Where a tier is offered: "web" is everything but the CLI (composer, scheduled tasks, messaging
     * apps), "cli" is the terminal app. Absent means both, so an existing the configuration is unchanged.
     *
     * @return list<string>
     */
    private function tierSurfaces(string $tier, mixed $value): array
    {
        if (null === $value) {
            return self::TIER_SURFACES;
        }

        $valid = \is_array($value) && array_is_list($value) && [] !== $value;
        foreach ($valid ? $value : [] as $surface) {
            $valid = $valid && \is_string($surface) && \in_array($surface, self::TIER_SURFACES, true);
        }
        if (!$valid || \count($value) !== \count(array_unique($value))) {
            throw new \RuntimeException(\sprintf('Ada config: agent tier "%s" key "surfaces" must be a non-empty list without duplicates of "%s".', $tier, implode('", "', self::TIER_SURFACES)));
        }

        /* @var list<string> $value */
        return $value;
    }

    /**
     * Named models: a platform reference, the provider-side model name, and a free-form
     * option bag flattened into the inference request body (temperature, reasoning_effort, …).
     *
     * Unlike agent tiers, no row is flagged by default: "no memory model" is the nominal case,
     * and memoryModel() falls back to the default tier's own model.
     *
     * @return array<string, ModelConfig>
     */
    public function models(): array
    {
        $raw = \is_array($this->data['models'] ?? null) ? $this->data['models'] : [];

        $platforms = $this->platforms();

        $models = [];
        $memoryName = $this->memoryModelName();
        // the one model of each non-text output (image, audio, video)
        $outputNames = [];

        foreach ($raw as $name => $entry) {
            if (!\is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                throw new \RuntimeException(\sprintf('Ada config: invalid model name "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $name));
            }

            if (!\is_array($entry)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" must be a JSON object.', $name));
            }

            $platform = $this->str($entry['platform'] ?? null);
            if ('' === $platform) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" is missing a "platform".', $name));
            }

            if (!isset($platforms[$platform])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" references unknown platform "%s" (not defined in "platforms").', $name, $platform));
            }

            $modelName = $this->str($entry['model'] ?? null);
            if ('' === $modelName) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" is missing a "model".', $name));
            }

            $options = $entry['options'] ?? [];
            if (!\is_array($options)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "options" must be a JSON object.', $name));
            }

            $removed = ['utility' => '"advanced": {"memory": {"model": "'.$name.'"}}', 'output' => '"modalities": {"output": ["image"]} ("audio" or "video" likewise)', 'vision' => '"modalities": {"input": ["text", "image"]}'];
            foreach ($removed as $key => $replacement) {
                if (\array_key_exists($key, $entry)) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" carries the removed "%s" key. Declare %s instead.', $name, $key, $replacement));
                }
            }

            ['input' => $inputs, 'output' => $output] = $this->modalities($name, $entry['modalities'] ?? null);

            if (self::OUTPUT_TEXT !== $output && isset($entry['reasoning'])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" has %s, so it cannot declare "reasoning".', $name, self::modality($output)));
            }

            if (self::OUTPUT_TEXT !== $output) {
                if (!$platforms[$platform]['type']->servesMedia()) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" has %s, which a platform of type "%s" does not serve. Declare its server as a "generic" platform, with the model\'s "path".', $name, self::modality($output), $platforms[$platform]['type']->value));
                }
                if (isset($outputNames[$output])) {
                    throw new \RuntimeException(\sprintf('Ada config: models "%s" and "%s" both have %s. At most one model may %s.', $outputNames[$output], $name, self::modality($output), self::OUTPUT_TRANSCRIPTION === $output ? 'transcribe' : 'produce each kind of output'));
                }
                $outputNames[$output] = $name;
            }

            $path = $entry['path'] ?? null;
            if (null !== $path) {
                if (self::OUTPUT_TEXT === $output) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" key "path" only applies to a model with a non-text "modalities.output".', $name));
                }

                // it is appended to the platform's base_url: no query, fragment, space or parent segment
                if (!\is_string($path) || 1 !== preg_match('#^/[A-Za-z0-9._~/-]*$#', $path) || str_contains($path, '..')) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" key "path" must be an absolute path such as "/v1/images/generations", "/v1/audio/speech", "/v1/audio/transcriptions" or "/v1/videos".', $name));
                }
            }

            // absent means "public" (fail-closed: a model we cannot vouch for is a third party),
            // but a present, misspelled value ("prviate") must not silently read as "public" —
            // only PrivacyLevel::PUBLIC/PRIVATE's own values are accepted here
            $privacy = $entry['privacy'] ?? PrivacyLevel::PUBLIC->value;
            if (!\is_string($privacy) || null === PrivacyLevel::tryFrom($privacy)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "privacy" must be "public" or "private".', $name));
            }

            $profile = $entry['profile'] ?? 'standard';
            if (!\is_string($profile) || !isset(self::PROFILES[$profile])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "profile" must be "%s".', $name, implode('" or "', array_keys(self::PROFILES))));
            }
            $preset = self::PROFILES[$profile];

            // absent takes the profile's value (true for "standard": memory inlined in the system
            // prompt, the historical behaviour); false keeps the `# Memory` section byte-identical
            // across conversations and days for a backend whose prompt cache cannot afford it changing
            if (isset($entry['inline_memory']) && !\is_bool($entry['inline_memory'])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "inline_memory" must be a boolean.', $name));
            }

            // "static" sends every tool schema from the first round, so the block never changes
            // mid-conversation (a skill read no longer appends to it); "progressive" withholds a
            // skill's tools until it was read
            $toolDisclosure = $entry['tool_disclosure'] ?? ($preset['static_tools'] ? 'static' : 'progressive');
            if (!\in_array($toolDisclosure, ['progressive', 'static'], true)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "tool_disclosure" must be "progressive" or "static".', $name));
            }

            if (isset($entry['compact_prompt']) && !\is_bool($entry['compact_prompt'])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "compact_prompt" must be a boolean.', $name));
            }

            // names are not checked against the registered tools (unknown ones are ignored, like a
            // skill's `tools:`): the container is not built yet while the config is read
            $excludeTools = $entry['exclude_tools'] ?? $preset['exclude_tools'];
            if (!\is_array($excludeTools) || !array_is_list($excludeTools) || array_any($excludeTools, static fn (mixed $tool): bool => !\is_string($tool) || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $tool))) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "exclude_tools" must be a list of tool names.', $name));
            }

            // overrides advanced.context_budget_tokens for this model (0 turns the guard off for it):
            // the global value has to fit the smallest window, which starves a model with a large one
            $contextBudget = $entry['context_budget_tokens'] ?? null;
            if (null !== $contextBudget && (!\is_int($contextBudget) || $contextBudget < 0)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "context_budget_tokens" must be a whole number of tokens, 0 or more.', $name));
            }

            [$quotaCost, $quotaMultiplier] = $this->mediaQuota($name, $entry, $output);

            $models[$name] = [
                'name' => $name,
                'price' => $this->price($name, $entry['price'] ?? null, $output),
                'platform' => $platform,
                'model' => $modelName,
                'options' => $options,
                'reasoning' => $this->reasoningModes($name, $entry['reasoning'] ?? null),
                'privacy' => $privacy,
                'inline_memory' => (bool) ($entry['inline_memory'] ?? $preset['inline_memory']),
                'static_tools' => 'static' === $toolDisclosure,
                'compact_prompt' => (bool) ($entry['compact_prompt'] ?? $preset['compact_prompt']),
                'exclude_tools' => array_values(array_unique($excludeTools)),
                'output' => $output,
                'path' => $path,
                'vision' => \in_array('image', $inputs, true),
                'quota_cost' => $quotaCost,
                'quota_multiplier' => $quotaMultiplier,
                'context_budget_tokens' => $contextBudget,
            ];
        }

        if (null !== $memoryName) {
            if (!isset($models[$memoryName])) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.memory.model" references unknown model "%s" (not defined in "models").', $memoryName));
            }

            if (self::OUTPUT_TEXT !== $models[$memoryName]['output']) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.memory.model" references "%s" whose %s: memory tasks write text.', $memoryName, self::modality($models[$memoryName]['output'], ' is ')));
            }
        }

        return $models;
    }

    /**
     * What a generation bills the quota: "quota_cost" output tokens when the provider reports no usage,
     * "quota_multiplier" times the usage it does report. A chat tier has its own "quota_multiplier".
     *
     * @param array<array-key, mixed> $entry
     *
     * @return array{int, float}
     */
    private function mediaQuota(string $model, array $entry, string $output): array
    {
        foreach (['quota_cost', 'quota_multiplier'] as $key) {
            if (\array_key_exists($key, $entry) && self::OUTPUT_TEXT === $output) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "%s" only applies to a model with a non-text "modalities.output"; a chat tier sets "quota_multiplier" under "agents".', $model, $key));
            }
        }

        $cost = $entry['quota_cost'] ?? 0;
        if (!\is_int($cost) || $cost < 0) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "quota_cost" must be a whole number of tokens, 0 or more.', $model));
        }

        $multiplier = $entry['quota_multiplier'] ?? 1;
        if ((!\is_int($multiplier) && !\is_float($multiplier)) || $multiplier < 0) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "quota_multiplier" must be a number, 0 or more.', $model));
        }

        return [$cost, (float) $multiplier];
    }

    /**
     * What the provider charges, per million tokens for a text model and per generation for a media one:
     * only the estimated cost of the usage history reads it.
     *
     * @return array<string, float>|null
     */
    private function price(string $model, mixed $price, string $output): ?array
    {
        if (null === $price) {
            return null;
        }

        [$required, $optional] = self::OUTPUT_TEXT === $output ? [['input', 'output'], ['cached_input']] : [['unit'], []];
        if (!\is_array($price) || array_is_list($price)) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "price" must be a JSON object such as {"%s": 1}.', $model, implode('": 1, "', $required)));
        }
        self::assertKnownKeys($price, [...$required, ...$optional], 'models.'.$model.'.price.');

        $numbers = [];
        foreach ([...$required, ...$optional] as $key) {
            if (!\array_key_exists($key, $price)) {
                if (\in_array($key, $required, true)) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" key "price" is missing "%s".', $model, $key));
                }

                continue;
            }
            if ((!\is_int($price[$key]) && !\is_float($price[$key])) || $price[$key] < 0) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "price.%s" must be a number, 0 or more.', $model, $key));
            }
            $numbers[$key] = (float) $price[$key];
        }

        return $numbers;
    }

    /**
     * @return array<string, array<string, float>> the prices of the models that declare one, by name
     */
    public function modelPrices(): array
    {
        return array_filter(array_map(static fn (array $model): ?array => $model['price'], $this->models()));
    }

    /**
     * @return array{currency: string, alert_threshold: int, retention_months: int}
     */
    public function usage(): array
    {
        $usage = $this->advancedSection('usage', '{"currency": "EUR", "alert_threshold": 80}');
        self::assertKnownKeys($usage, ['currency', 'alert_threshold', 'retention_months'], 'advanced.usage.');

        $currency = $usage['currency'] ?? 'EUR';
        if (!\is_string($currency) || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new \RuntimeException('Ada config: "advanced.usage.currency" must be a three-letter currency code such as "EUR".');
        }
        $threshold = $usage['alert_threshold'] ?? 80;
        if (!\is_int($threshold) || $threshold < 0 || $threshold > 100) {
            throw new \RuntimeException('Ada config: "advanced.usage.alert_threshold" must be a whole percentage between 0 (no alert) and 100.');
        }
        $months = $usage['retention_months'] ?? 24;
        if (!\is_int($months) || $months < 3 || $months > 120) {
            throw new \RuntimeException('Ada config: "advanced.usage.retention_months" must be a whole number of months between 3 and 120.');
        }

        return ['currency' => $currency, 'alert_threshold' => $threshold, 'retention_months' => $months];
    }

    /**
     * The quota a new account starts with, null to keep the application's own.
     *
     * @return array{input: int|null, output: int|null}
     */
    public function defaultQuota(): array
    {
        $quota = $this->advancedSection('quota', '{"default_input": 5000000, "default_output": 1000000}');
        self::assertKnownKeys($quota, ['default_input', 'default_output'], 'advanced.quota.');

        foreach (['default_input', 'default_output'] as $key) {
            // the column of an account is a 32-bit integer
            if (isset($quota[$key]) && (!\is_int($quota[$key]) || $quota[$key] < 0 || $quota[$key] > 2_147_483_647)) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.quota.%s" must be a whole number of tokens between 0 and 2147483647.', $key));
            }
        }

        return ['input' => $quota['default_input'] ?? null, 'output' => $quota['default_output'] ?? null];
    }

    /**
     * The reflection pass's settings: off unless asked for, because what it writes can only be judged
     * on a real account (ada:memory:dream --dry-run) before it runs by itself.
     *
     * @return array<string, mixed>
     */
    private function memoryDream(): array
    {
        $advanced = $this->advanced();
        $memory = \is_array($advanced['memory'] ?? null) ? $advanced['memory'] : [];

        if (!\array_key_exists('dream', $memory)) {
            return [];
        }

        $dream = $memory['dream'];
        if (!\is_array($dream) || ($dream && array_is_list($dream))) {
            throw new \RuntimeException('Ada config: "advanced.memory.dream" must be a JSON object such as {"enabled": true, "every_days": 7}.');
        }

        if (\array_key_exists('enabled', $dream) && !\is_bool($dream['enabled'])) {
            throw new \RuntimeException('Ada config: "advanced.memory.dream.enabled" must be true or false.');
        }

        foreach (['every_days', 'conversations'] as $key) {
            if (\array_key_exists($key, $dream) && (!\is_int($dream[$key]) || $dream[$key] < 1)) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.memory.dream.%s" must be a whole number, 1 or more.', $key));
            }
        }

        return $dream;
    }

    private function memoryModelName(): ?string
    {
        $advanced = $this->advanced();
        $memory = $advanced['memory'] ?? null;

        if (!\is_array($memory) || !\array_key_exists('model', $memory)) {
            return null;
        }

        if (!\is_string($memory['model']) || '' === $memory['model']) {
            throw new \RuntimeException('Ada config: "advanced.memory.model" must name an entry of "models".');
        }

        return $memory['model'];
    }

    /**
     * The default tier's own model as a models row: a tier carries a label, a description and a quota
     * weighting a background task has no use for.
     *
     * @return ModelConfig|null null when no agent tier exists
     */
    private function defaultTierModel(): ?array
    {
        foreach ($this->agentTiers() as $tier) {
            if ($tier['is_default']) {
                return [
                    'name' => $tier['model_ref'] ?? '',
                    'price' => null,
                    'platform' => $tier['platform'],
                    'model' => $tier['model'],
                    'options' => $tier['options'],
                    'reasoning' => $tier['reasoning'],
                    'privacy' => $tier['privacy'],
                    'inline_memory' => $tier['inline_memory'],
                    'static_tools' => $tier['static_tools'] ?? false,
                    'compact_prompt' => $tier['compact_prompt'] ?? false,
                    'exclude_tools' => $tier['exclude_tools'] ?? [],
                    'output' => self::OUTPUT_TEXT,
                    'path' => null,
                    'vision' => $tier['vision'],
                    'quota_cost' => 0,
                    'quota_multiplier' => 1.0,
                    'context_budget_tokens' => $tier['context_budget_tokens'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * The model the memory pipeline runs on — extraction, integration, the written notes, the working
     * summary: the one named by "advanced.memory.model", else the default tier's own model.
     *
     * @return ModelConfig|null null only when neither a memory model nor any agent tier exists
     */
    public function memoryModel(): ?array
    {
        $name = $this->memoryModelName();

        return null === $name ? $this->defaultTierModel() : ($this->models()[$name] ?? null);
    }

    /**
     * The model a generation tool (image_generate, audio_generate, video_generate) calls: the one
     * "models" entry with that "output". Declared once, not per tier — the user never picks it,
     * the assistant just makes the file.
     *
     * The transcription model (dictation) is found the same way: the one entry that reads audio.
     *
     * @param self::OUTPUT_IMAGE|self::OUTPUT_AUDIO|self::OUTPUT_VIDEO|self::OUTPUT_TRANSCRIPTION $output
     *
     * @return ModelConfig|null null when none is configured (the tool is then gated out)
     */
    public function mediaModel(string $output): ?array
    {
        foreach ($this->models() as $model) {
            if ($output === $model['output']) {
                return $model;
            }
        }

        return null;
    }

    /**
     * Dictation and reading an answer aloud: how long a recording may be, and whether the audio model is
     * a voice (a music model would otherwise read the answers).
     *
     * @return array{max_seconds: int, read_aloud: bool, read_aloud_max_chars: int}
     */
    public function voice(): array
    {
        $voice = $this->advancedSection('voice', '{"max_seconds": 120, "read_aloud": true}');
        self::assertKnownKeys($voice, ['max_seconds', 'read_aloud', 'read_aloud_max_chars'], 'advanced.voice.');

        $numbers = [];
        foreach (['max_seconds' => [120, 5, 600], 'read_aloud_max_chars' => [4000, 200, 20_000]] as $key => [$default, $min, $max]) {
            $numbers[$key] = $voice[$key] ?? $default;
            if (!\is_int($numbers[$key]) || $numbers[$key] < $min || $numbers[$key] > $max) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.voice.%s" must be a whole number between %d and %d.', $key, $min, $max));
            }
        }

        $readAloud = $voice['read_aloud'] ?? false;
        if (!\is_bool($readAloud)) {
            throw new \RuntimeException('Ada config: "advanced.voice.read_aloud" must be true or false.');
        }
        if ($readAloud && null === $this->mediaModel(self::OUTPUT_AUDIO)) {
            throw new \RuntimeException('Ada config: "advanced.voice.read_aloud" needs a model whose "modalities.output" is "audio": the voice that reads the answers.');
        }

        return ['max_seconds' => $numbers['max_seconds'], 'read_aloud' => $readAloud, 'read_aloud_max_chars' => $numbers['read_aloud_max_chars']];
    }

    private static function modality(string $output, string $link = ': '): string
    {
        return self::OUTPUT_TRANSCRIPTION === $output ? '"modalities.input"'.$link.'"audio"' : '"modalities.output"'.$link.'"'.$output.'"';
    }

    /**
     * What a model reads and what it makes, as on a model card: "input" (text, plus image for a
     * vision model, or audio alone for a transcription model) and a single "output" kind. Absent
     * means text in, text out.
     *
     * @return array{input: list<string>, output: string}
     */
    private function modalities(string $model, mixed $raw): array
    {
        if (null === $raw) {
            return ['input' => [self::OUTPUT_TEXT], 'output' => self::OUTPUT_TEXT];
        }

        if (!\is_array($raw) || ($raw && array_is_list($raw))) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities" must be a JSON object such as {"input": ["text", "image"], "output": ["text"]}.', $model));
        }

        if ([] !== $unknown = array_diff(array_keys($raw), ['input', 'output'])) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities" has an unknown key "%s". Only "input" and "output" are accepted.', $model, (string) array_first($unknown)));
        }

        $lists = [];
        foreach (['input' => [self::OUTPUT_TEXT, 'image', 'audio'], 'output' => self::OUTPUTS] as $side => $allowed) {
            $values = $raw[$side] ?? [self::OUTPUT_TEXT];

            if (!\is_array($values) || !array_is_list($values) || [] === $values || \count($values) !== \count(array_unique($values, \SORT_REGULAR))) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities.%s" must be a non-empty list of distinct values among "%s".', $model, $side, implode('", "', $allowed)));
            }

            foreach ($values as $value) {
                if (!\in_array($value, $allowed, true)) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities.%s" must be a non-empty list of distinct values among "%s".', $model, $side, implode('", "', $allowed)));
                }
            }

            $lists[$side] = $values;
        }

        if (\in_array('audio', $lists['input'], true)) {
            if (['audio'] !== $lists['input'] || [self::OUTPUT_TEXT] !== $lists['output']) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" reads audio ("modalities.input") only as a transcription model: {"input": ["audio"], "output": ["text"]}.', $model));
            }

            return ['input' => ['audio'], 'output' => self::OUTPUT_TRANSCRIPTION];
        }

        if (!\in_array(self::OUTPUT_TEXT, $lists['input'], true)) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities.input" must include "text".', $model));
        }

        if (1 !== \count($lists['output'])) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "modalities.output" must hold exactly one value: a model chats or makes one kind of file, not several.', $model));
        }

        $output = $lists['output'][0];
        if (self::OUTPUT_TEXT !== $output && \in_array('image', $lists['input'], true)) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" reads images ("modalities.input") only when its "modalities.output" is "text".', $model));
        }

        return ['input' => $lists['input'], 'output' => $output];
    }

    /**
     * A model's reasoning modes — **arbitrarily many, freely named**, each carrying the option
     * payload it sends (the knob's name and its accepted values vary by provider, so every mode
     * is spelled out). Declaration order is UI order; the default is the mode flagged
     * `"default": true`, else the **first** one. A
     * model that declares nothing simply never offers the choice.
     *
     * @return ReasoningConfig|null
     */
    private function reasoningModes(string $model, mixed $raw): ?array
    {
        if (null === $raw) {
            return null;
        }

        if (!\is_array($raw)) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" key "reasoning" must be a JSON object mapping mode names to their settings.', $model));
        }

        $modes = [];
        $internalName = null;
        $defaultName = null;

        foreach ($raw as $name => $entry) {
            if (!\is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" has an invalid reasoning mode name "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $model, $name));
            }

            if (!\is_array($entry)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning mode "%s" must be a JSON object, e.g. {"label": "Deep", "options": {…}}.', $model, $name));
            }

            $options = $entry['options'] ?? [];
            if (!\is_array($options)) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning mode "%s" key "options" must be a JSON object.', $model, $name));
            }

            if (isset($entry['internal']) && !\is_bool($entry['internal'])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning mode "%s" key "internal" must be a boolean.', $model, $name));
            }

            if (true === ($entry['internal'] ?? false)) {
                if (null !== $internalName) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning modes "%s" and "%s" are both marked "internal": true. At most one mode may run internal tasks.', $model, $internalName, $name));
                }
                $internalName = $name;
            }

            if (isset($entry['default']) && !\is_bool($entry['default'])) {
                throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning mode "%s" key "default" must be a boolean.', $model, $name));
            }

            if (true === ($entry['default'] ?? false)) {
                if (null !== $defaultName) {
                    throw new \RuntimeException(\sprintf('Ada config: model "%s" reasoning modes "%s" and "%s" are both marked "default": true. At most one mode may be the default.', $model, $defaultName, $name));
                }
                $defaultName = $name;
            }

            $label = $this->str($entry['label'] ?? null);

            $modes[$name] = [
                'label' => '' !== $label ? $label : $name,
                'description' => $this->str($entry['description'] ?? null),
                'options' => $options,
                'is_internal' => false,
                'is_default' => false,
            ];
        }

        if ([] === $modes) {
            throw new \RuntimeException(\sprintf('Ada config: model "%s" declares an empty "reasoning" object. Remove the key, or declare at least one mode.', $model));
        }

        $defaultName ??= array_key_first($modes);
        $modes[$defaultName]['is_default'] = true;

        // no explicit flag: the default mode also runs internal tasks
        $internalName ??= $defaultName;
        $modes[$internalName]['is_internal'] = true;

        return $modes;
    }

    /**
     * The named providers: one of the four with a bridge of its own ("type", an address only to go through a
     * proxy), or any OpenAI-compatible server ("base_url", the host root).
     *
     * @return array<string, array{type: ProviderType, base_url: string, api_key: string, region: string|null, cache_retention: string|null}>
     */
    public function platforms(): array
    {
        $raw = \is_array($this->data['platforms'] ?? null) ? $this->data['platforms'] : [];

        $platforms = [];
        foreach ($raw as $name => $entry) {
            if (!\is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                throw new \RuntimeException(\sprintf('Ada config: invalid platform name "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $name));
            }

            if (!\is_array($entry)) {
                throw new \RuntimeException(\sprintf('Ada config: platform "%s" must be a JSON object.', $name));
            }

            $type = \is_string($entry['type'] ?? ProviderType::GENERIC->value) ? ProviderType::tryFrom($entry['type'] ?? ProviderType::GENERIC->value) : null;
            if (null === $type) {
                throw new \RuntimeException(\sprintf('Ada config: the "type" of platform "%s" must be one of "%s".', $name, implode('", "', array_column(ProviderType::cases(), 'value'))));
            }

            $baseUrl = $this->str($entry['base_url'] ?? null);
            if ('' !== $baseUrl && !$type->acceptsBaseUrl()) {
                throw new \RuntimeException(\sprintf('Ada config: platform "%s" is of type "%s", which takes no "base_url". Use the type "generic" for another server speaking its API.', $name, $type->value));
            }

            // where OpenAI keeps and processes the data: the bridge has an address of its own per region
            $region = $this->str($entry['region'] ?? null);
            if ('' !== $region && (ProviderType::OPENAI !== $type || !\in_array($region, ProviderType::REGIONS, true))) {
                throw new \RuntimeException(\sprintf('Ada config: the "region" of platform "%s" must be one of "%s", on a platform of type "openai".', $name, implode('", "', ProviderType::REGIONS)));
            }

            // how long Anthropic keeps what it cached: five minutes, an hour (written at twice the price), or nothing
            $cacheRetention = $this->str($entry['cache_retention'] ?? null);
            if ('' !== $cacheRetention && (ProviderType::ANTHROPIC !== $type || !\in_array($cacheRetention, ProviderType::CACHE_RETENTIONS, true))) {
                throw new \RuntimeException(\sprintf('Ada config: the "cache_retention" of platform "%s" must be one of "%s", on a platform of type "anthropic".', $name, implode('", "', ProviderType::CACHE_RETENTIONS)));
            }

            $baseUrl = '' !== $baseUrl ? $baseUrl : ($type->defaultBaseUrl('' !== $region ? $region : null) ?? '');
            if ('' === $baseUrl) {
                throw new \RuntimeException(\sprintf('Ada config: platform "%s" is missing a "base_url".', $name));
            }
            if (!preg_match('#^https?://[^\s/]+#i', $baseUrl)) {
                throw new \RuntimeException(\sprintf('Ada config: the "base_url" of platform "%s" must be an http(s) address.', $name));
            }

            // a bridge of its own refuses to be built without its key: said here, not on someone's first message
            $apiKey = $this->str($entry['api_key'] ?? null);
            if (ProviderType::GENERIC !== $type && '' === $apiKey) {
                throw new \RuntimeException(\sprintf('Ada config: platform "%s" is of type "%s" and needs an "api_key".', $name, $type->value));
            }
            if (ProviderType::OPENAI === $type && !str_starts_with($apiKey, 'sk-')) {
                throw new \RuntimeException(\sprintf('Ada config: the "api_key" of platform "%s" must start with "sk-", as every OpenAI key does. Use the type "generic" for another server speaking its API.', $name));
            }

            $platforms[$name] = [
                'type' => $type,
                'base_url' => $baseUrl,
                'api_key' => $apiKey,
                'region' => '' !== $region ? $region : null,
                'cache_retention' => '' !== $cacheRetention ? $cacheRetention : null,
            ];
        }

        return $platforms;
    }

    /**
     * The OpenID Connect providers users may sign in with ("sso": {"<id>": {…}}), keyed by the id that names
     * them in the URLs and in the stored identities.
     *
     * @return array<string, array{label: string, issuer: string, client_id: string, client_secret: string, link_by_email: bool, auto_create: bool, allow_private_network: bool}>
     */
    public function ssoProviders(): array
    {
        $sso = $this->data['sso'] ?? [];
        if (!\is_array($sso) || ([] !== $sso && array_is_list($sso))) {
            throw new \RuntimeException('Ada config: "sso" must be a JSON object keyed by provider id, such as {"authelia": {"issuer": "https://auth.example.com", "client_id": "ada", "client_secret": "…"}}.');
        }

        $strings = ['label', 'issuer', 'client_id', 'client_secret'];
        $flags = ['link_by_email' => true, 'auto_create' => false, 'allow_private_network' => false];

        $providers = [];
        foreach ($sso as $id => $entry) {
            if (!\is_string($id) || !preg_match(self::NAME_PATTERN, $id)) {
                throw new \RuntimeException(\sprintf('Ada config: invalid SSO provider id "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $id));
            }
            if (!\is_array($entry) || ([] !== $entry && array_is_list($entry))) {
                throw new \RuntimeException(\sprintf('Ada config: "sso.%s" must be a JSON object.', $id));
            }
            self::assertKnownKeys($entry, [...$strings, ...array_keys($flags)], 'sso.'.$id.'.');

            $provider = [];
            foreach ($strings as $key) {
                $value = $entry[$key] ?? '';
                if (!\is_string($value)) {
                    throw new \RuntimeException(\sprintf('Ada config: "sso.%s.%s" must be a string.', $id, $key));
                }
                $provider[$key] = trim($value);
            }
            foreach ($flags as $key => $default) {
                $value = $entry[$key] ?? $default;
                if (!\is_bool($value)) {
                    throw new \RuntimeException(\sprintf('Ada config: "sso.%s.%s" must be true or false.', $id, $key));
                }
                $provider[$key] = $value;
            }

            $provider['issuer'] = rtrim($provider['issuer'], '/');
            if ('' === $provider['label']) {
                $provider['label'] = ucfirst(str_replace('-', ' ', $id));
            }

            $providers[$id] = $provider;
        }

        return $providers;
    }

    /**
     * The messaging apps Ada answers in ("channels": {"mattermost": {…}}), keyed by the platform's name. Only the
     * shape and the shared "privacy" key are checked here; a platform checks its own keys when it reads them.
     *
     * @return array<string, array{privacy: string, options: array<string, mixed>}>
     */
    public function channels(): array
    {
        $channels = $this->data['channels'] ?? [];
        if (!\is_array($channels) || ([] !== $channels && array_is_list($channels))) {
            throw new \RuntimeException('Ada config: "channels" must be a JSON object keyed by platform, such as {"mattermost": {"base_url": "https://chat.example.com", "bot_token": "…"}}.');
        }

        $entries = [];
        foreach ($channels as $name => $entry) {
            if (!\is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                throw new \RuntimeException(\sprintf('Ada config: invalid channel name "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $name));
            }
            if (!\is_array($entry) || ([] !== $entry && array_is_list($entry))) {
                throw new \RuntimeException(\sprintf('Ada config: "channels.%s" must be a JSON object.', $name));
            }

            $privacy = $entry['privacy'] ?? 'public';
            if (!\in_array($privacy, ['public', 'private'], true)) {
                throw new \RuntimeException(\sprintf('Ada config: "channels.%s.privacy" must be "public" or "private".', $name));
            }
            unset($entry['privacy']);

            $entries[$name] = ['privacy' => $privacy, 'options' => $entry];
        }

        return $entries;
    }

    /**
     * The Tavily key of the web_search tool ("web_search": {"api_key": "…"}), empty when the tool is not set up.
     */
    public function webSearchApiKey(): string
    {
        if (!\array_key_exists('web_search', $this->data)) {
            return '';
        }

        $webSearch = $this->data['web_search'];
        if (!\is_array($webSearch) || ([] !== $webSearch && array_is_list($webSearch))) {
            throw new \RuntimeException('Ada config: "web_search" must be a JSON object such as {"api_key": "…"}.');
        }
        self::assertKnownKeys($webSearch, ['api_key'], 'web_search.');

        $apiKey = $webSearch['api_key'] ?? '';
        if (!\is_string($apiKey)) {
            throw new \RuntimeException('Ada config: "web_search.api_key" must be a string.');
        }

        return trim($apiKey);
    }

    /**
     * The tier delegated sub-tasks run on ("advanced.subagent.tier"), null for the default tier.
     */
    public function subagentTier(): ?string
    {
        $tier = $this->subagent()['tier'] ?? null;
        if (null === $tier) {
            return null;
        }

        if (!\is_string($tier) || '' === $tier) {
            throw new \RuntimeException('Ada config: "advanced.subagent.tier" must name an agent tier.');
        }

        if (!isset($this->agentTiers()[$tier])) {
            throw new \RuntimeException(\sprintf('Ada config: "advanced.subagent.tier" references unknown agent tier "%s" (not defined in "agents").', $tier));
        }

        return $tier;
    }

    /**
     * @return array<string, mixed>
     */
    private function artifacts(): array
    {
        $artifacts = $this->advancedSection('artifacts', '{"max_storage_mb": 500}');

        // zero would refuse every write; the ceilings keep the bytes of one artifact (versions x content) inside a 32-bit column
        foreach (['max_content_kb' => [1, 4096], 'max_versions' => [1, 500], 'max_file_chars' => [1000, 2_000_000], 'max_storage_mb' => [1, 1_000_000]] as $key => [$min, $max]) {
            if (\array_key_exists($key, $artifacts) && (!\is_int($artifacts[$key]) || $artifacts[$key] < $min || $artifacts[$key] > $max)) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.artifacts.%s" must be a whole number between %d and %d.', $key, $min, $max));
            }
        }

        return $artifacts;
    }

    /**
     * @return array<string, mixed>
     */
    private function subagent(): array
    {
        $subagent = $this->advancedSection('subagent', '{"tier": "fast"}');

        // direct_reads may be 0: the main turn then never reads for itself
        foreach (['max_delegations' => [1, 10], 'max_tool_calls' => [1, 20], 'max_output_tokens' => [1, 32_768], 'max_duration' => [1, self::SUBAGENT_MAX_DURATION_CEILING], 'direct_reads' => [0, 20]] as $key => [$min, $max]) {
            if (!\array_key_exists($key, $subagent)) {
                continue;
            }

            if (!\is_int($subagent[$key]) || $subagent[$key] < $min || $subagent[$key] > $max) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.subagent.%s" must be a whole number between %d and %d.', $key, $min, $max));
            }
        }

        return $subagent;
    }

    /**
     * @return array{retention_days: int, store_ip: bool}
     */
    public function audit(): array
    {
        $audit = $this->advancedSection('audit', '{"retention_days": 365, "store_ip": true}');
        self::assertKnownKeys($audit, ['retention_days', 'store_ip'], 'advanced.audit.');

        $days = $audit['retention_days'] ?? 365;
        if (!\is_int($days) || $days < 30 || $days > 3650) {
            throw new \RuntimeException('Ada config: "advanced.audit.retention_days" must be a whole number of days between 30 and 3650.');
        }
        $storeIp = $audit['store_ip'] ?? true;
        if (!\is_bool($storeIp)) {
            throw new \RuntimeException('Ada config: "advanced.audit.store_ip" must be true or false.');
        }

        return ['retention_days' => $days, 'store_ip' => $storeIp];
    }

    /**
     * @return array{schedule: string, keep: int}
     */
    private function backup(): array
    {
        $backup = $this->advancedSection('backup', '{"schedule": "0 2 * * *", "keep": 7}');
        self::assertKnownKeys($backup, ['schedule', 'keep'], 'advanced.backup.');

        $schedule = $backup['schedule'] ?? '';
        if (!\is_string($schedule) || ('' !== $schedule && !CronExpression::isValidExpression($schedule))) {
            throw new \RuntimeException('Ada config: "advanced.backup.schedule" must be a cron expression such as "0 2 * * *" (empty or absent: no automatic backup).');
        }

        $keep = $backup['keep'] ?? 7;
        if (!\is_int($keep) || $keep < 1 || $keep > 365) {
            throw new \RuntimeException('Ada config: "advanced.backup.keep" must be a whole number of archives between 1 and 365.');
        }

        return ['schedule' => $schedule, 'keep' => $keep];
    }

    /**
     * @return array<string, mixed>
     */
    private function triggers(): array
    {
        $triggers = $this->advancedSection('triggers', '{"max_runs_per_day": 24}');

        $max = $triggers['max_runs_per_day'] ?? 24;
        if (!\is_int($max) || $max < 1 || $max > 1000) {
            throw new \RuntimeException('Ada config: "advanced.triggers.max_runs_per_day" must be a whole number between 1 and 1000.');
        }

        return $triggers;
    }

    /**
     * @return array<string, string>
     */
    public function toEnvVars(): array
    {
        $advanced = $this->advanced();
        $memory = \is_array($advanced['memory'] ?? null) ? $advanced['memory'] : [];
        $dream = $this->memoryDream();
        $subagent = $this->subagent();
        $artifacts = $this->artifacts();

        $values = [
            'ADA_MEMORY_DREAM_ENABLED' => true === ($dream['enabled'] ?? null) ? '1' : '',
            'ADA_MEMORY_DREAM_EVERY_DAYS' => $this->str($dream['every_days'] ?? null),
            'ADA_MEMORY_DREAM_CONVERSATIONS' => $this->str($dream['conversations'] ?? null),
            'ADA_MEMORY_OPTIONS' => $this->json($memory['options'] ?? null),
            'ADA_SUBAGENT_MAX_DELEGATIONS' => $this->str($subagent['max_delegations'] ?? null),
            'ADA_SUBAGENT_MAX_TOOL_CALLS' => $this->str($subagent['max_tool_calls'] ?? null),
            'ADA_SUBAGENT_MAX_OUTPUT_TOKENS' => $this->str($subagent['max_output_tokens'] ?? null),
            'ADA_SUBAGENT_MAX_DURATION' => $this->str($subagent['max_duration'] ?? null),
            'ADA_SUBAGENT_DIRECT_READS' => $this->str($subagent['direct_reads'] ?? null),
            'ADA_BACKUP_SCHEDULE' => $this->backup()['schedule'],
            'ADA_BACKUP_KEEP' => (string) $this->backup()['keep'],
            'ADA_TRIGGERS_MAX_RUNS_PER_DAY' => $this->str($this->triggers()['max_runs_per_day'] ?? null),
            'ADA_ARTIFACT_MAX_CONTENT_KB' => $this->str($artifacts['max_content_kb'] ?? null),
            'ADA_ARTIFACT_MAX_VERSIONS' => $this->str($artifacts['max_versions'] ?? null),
            'ADA_ARTIFACT_MAX_FILE_CHARS' => $this->str($artifacts['max_file_chars'] ?? null),
            'ADA_STORAGE_MAX_MB' => $this->str($artifacts['max_storage_mb'] ?? null),
            'ADA_AUDIT_RETENTION_DAYS' => (string) $this->audit()['retention_days'],
            'ADA_AUDIT_STORE_IP' => $this->audit()['store_ip'] ? '1' : '0',
            'ADA_USAGE_ALERT_THRESHOLD' => (string) $this->usage()['alert_threshold'],
            'ADA_USAGE_RETENTION_MONTHS' => (string) $this->usage()['retention_months'],
            'ADA_WEB_SEARCH_API_KEY' => $this->webSearchApiKey(),
            'ADA_MEMORY_MODEL_PRIVACY' => $this->memoryModel()['privacy'] ?? '',
            'ADA_SUBAGENT_TIER' => $this->subagentTier() ?? '',
        ];

        $result = [];
        foreach (self::NUMBERS as $section => $keys) {
            $given = '' === $section ? $advanced : $advanced[$section] ?? null;
            foreach ($keys as $key => [$name, $default]) {
                $value = $this->str(\is_array($given) ? $given[$key] ?? null : null);
                $result[$name] = '' !== $value ? $value : $default;
            }
        }
        foreach (self::ENV_DEFAULTS as $name => $default) {
            $result[$name] = '' !== $values[$name] ? $values[$name] : $default;
        }

        // the one compiled agent serves every surface: its own limit is the widest, each surface's is FinalRoundRoundProcessor's
        $result['ADA_RUNNER_MAX_TOOL_CALLS'] = (string) max((int) $result['ADA_MAX_TOOL_CALLS'], (int) $result['ADA_DEVICE_MAX_TOOL_CALLS'], (int) $result['ADA_DEVICE_SUBTASK_TOOL_CALLS']);

        return $result;
    }

    /**
     * The plain limits of "advanced": read leniently everywhere else (a wrong type falls back to the
     * default), refused here so that what an administrator typed is what runs.
     */
    private function assertNumbers(): void
    {
        $advanced = $this->advanced();

        foreach (self::NUMBERS as $section => $keys) {
            $values = '' === $section ? $advanced : $advanced[$section] ?? [];
            if (!\is_array($values) || ($values && array_is_list($values))) {
                throw new \RuntimeException(\sprintf('Ada config: "advanced.%s" must be a JSON object.', $section));
            }

            foreach ($keys as $key => [, , $kind, $min]) {
                if (!\array_key_exists($key, $values)) {
                    continue;
                }

                $value = $values[$key];
                $path = 'advanced.'.('' === $section ? '' : $section.'.').$key;
                if ('whole' === $kind ? !\is_int($value) : !\is_int($value) && !\is_float($value)) {
                    throw new \RuntimeException(\sprintf('Ada config: "%s" must be a %s.', $path, 'whole' === $kind ? 'whole number' : 'number'));
                }
                if ($value < $min) {
                    throw new \RuntimeException(\sprintf('Ada config: "%s" must be %d or more.', $path, $min));
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function advanced(): array
    {
        return \is_array($this->data['advanced'] ?? null) ? $this->data['advanced'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function advancedSection(string $key, string $example): array
    {
        $section = $this->advanced()[$key] ?? [];
        if (!\is_array($section) || ($section && array_is_list($section))) {
            throw new \RuntimeException(\sprintf('Ada config: "advanced.%s" must be a JSON object such as %s.', $key, $example));
        }

        return $section;
    }

    private function json(mixed $value): string
    {
        if (!\is_array($value) || [] === $value || array_is_list($value)) {
            return '';
        }

        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private function str(mixed $value): string
    {
        if (\is_string($value)) {
            return $value;
        }

        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
