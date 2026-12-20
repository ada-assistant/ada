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

namespace App\Tool\Support;

use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Everything Ada knows about a tool beyond its name, description and schema: how it is presented,
 * whether it needs a human, and when its schema reaches the model.
 *
 * Declared inside the tool's own #[AsTool] attribute, which carries it to Tool::getMetadata():
 *
 *     #[AsTool('schedule_delete', description: '…', method: 'delete',
 *         metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.schedule_delete', 'lucide:calendar-clock',
 *             PolicyDecision::ASK_USER, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY)])]
 *
 * The five fields carrying a security or budget decision have no default on purpose: "every
 * shipped tool declares its policy" is enforced by the constructor rather than by a test. Only
 * code that declares no metadata at all falls back, and it falls back
 * closed (see self::fallback()).
 *
 * @phpstan-type MetadataArray array{label: string, icon: string, approval: string,
 *   disclosure: string, surfaces: list<string>, sticky: bool, subagent: bool|null, bulkRead: bool, temporary: bool, capability: string|null}
 */
final readonly class ToolMetadata
{
    /**
     * #[AsTool]'s metadata is a shared free-form bag — namespace ours so a vendor key can never
     * collide with it.
     */
    public const string KEY = 'ada';

    /** a tool that reads nothing of the owner's: even a thread shared with other people gets it */
    public const array EVERYWHERE = [ConversationSurface::WEB, ConversationSurface::CLI, ConversationSurface::DIRECT, ConversationSurface::SHARED];

    /** a tool acting with what belongs to the owner: every conversation but a shared thread */
    public const array UNSHARED = [ConversationSurface::WEB, ConversationSurface::CLI, ConversationSurface::DIRECT];

    /** an assistant tool that reads nothing of the owner's: everywhere but the terminal */
    public const array ASSISTANT = [ConversationSurface::WEB, ConversationSurface::DIRECT, ConversationSurface::SHARED];

    /** a personal-assistant tool (memory, calendars, feeds, tasks): the owner's own chats, never a terminal or a shared thread */
    public const array PERSONAL = [ConversationSurface::WEB, ConversationSurface::DIRECT];

    /** a tool whose result only the web app can show (a generated file, a media) */
    public const array WEB_ONLY = [ConversationSurface::WEB];

    /**
     * @param string                    $label      a translation key
     * @param string                    $icon       a full Iconify name, e.g. "lucide:cloud-sun"
     * @param list<ConversationSurface> $surfaces   the conversations that get the tool at all
     * @param bool                      $sticky     whether approving it once covers the whole conversation
     * @param bool|null                 $subagent   null derives it from $approval; see allowsSubagent()
     * @param bool                      $temporary  false for a tool that reads or leaves something outliving the conversation
     * @param UserCapability|null       $capability the owner's setting that switches the tool off; null for a tool they cannot turn off
     */
    public function __construct(
        public string $label,
        public string $icon,
        public PolicyDecision $approval,
        public ToolDisclosure $disclosure,
        public array $surfaces,
        public bool $sticky = false,
        public ?bool $subagent = null,
        public bool $bulkRead = false,
        public bool $temporary = true,
        public ?UserCapability $capability = null,
    ) {
    }

    public function isOn(ConversationSurface $surface): bool
    {
        return \in_array($surface, $this->surfaces, true);
    }

    /**
     * What an undeclared tool gets. Closed on approval — a third-party tool that mutates data
     * must not slip through for having forgotten to say so — but open on disclosure, where
     * "closed" would mean "withheld", and a tool no skill claims would be unreachable forever.
     */
    public static function fallback(): self
    {
        return new self('tool.activity.default', 'lucide:wrench', PolicyDecision::ASK_USER, ToolDisclosure::ALWAYS, self::WEB_ONLY);
    }

    public static function fromTool(Tool $tool): self
    {
        $declared = $tool->getMetadataValue(self::KEY);

        return $declared instanceof self ? $declared : self::fallback();
    }

    /**
     * A sub-agent has nobody to ask, so anything needing approval is out. A tool that needs none
     * but whose effect belongs to the main turn (a saved memory, a notification, a generated
     * file) opts out explicitly.
     */
    public function allowsSubagent(): bool
    {
        return $this->subagent ?? PolicyDecision::ALLOW === $this->approval;
    }

    /**
     * A temporary conversation neither reads long-term memory nor leaves anything behind it: a
     * souvenir, a scheduled task or a notification would outlive its deletion.
     */
    public function allowsTemporary(): bool
    {
        return $this->temporary;
    }

    /**
     * The container cannot dump an arbitrary object, so ToolMetadataPass stores this and
     * ToolMetadataRegistry rebuilds through fromArray().
     *
     * @return MetadataArray
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'icon' => $this->icon,
            'approval' => $this->approval->value,
            'disclosure' => $this->disclosure->value,
            'surfaces' => array_map(static fn (ConversationSurface $surface): string => $surface->value, $this->surfaces),
            'sticky' => $this->sticky,
            'subagent' => $this->subagent,
            'bulkRead' => $this->bulkRead,
            'temporary' => $this->temporary,
            'capability' => $this->capability?->value,
        ];
    }

    /**
     * @param MetadataArray $metadata
     */
    public static function fromArray(array $metadata): self
    {
        return new self(
            $metadata['label'],
            $metadata['icon'],
            PolicyDecision::from($metadata['approval']),
            ToolDisclosure::from($metadata['disclosure']),
            array_map(ConversationSurface::from(...), $metadata['surfaces']),
            $metadata['sticky'],
            $metadata['subagent'],
            $metadata['bulkRead'],
            $metadata['temporary'],
            null === $metadata['capability'] ? null : UserCapability::from($metadata['capability']),
        );
    }
}
