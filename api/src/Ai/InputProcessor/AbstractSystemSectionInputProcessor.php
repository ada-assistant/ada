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

namespace App\Ai\InputProcessor;

use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Message;

/**
 * Appends one section to the assembled system prompt, exactly once per agent run.
 *
 * Since ai-agent 0.13, Agent::call() runs the input-processor chain exactly once per turn — the
 * duplication risk a re-entrant chain used to pose (every input processor re-running on each tool
 * round-trip, one copy of the section stacked per call) no longer applies structurally. The marker
 * stays anyway, as defense in depth and because it is also what carries the vendor
 * MemoryInputProcessor's own idempotency marker forward: the previous message's metadata is merged
 * before this one is set, so a subclass's own keys — and the vendor's — survive the rebuild.
 *
 * Note: MessageBag::getSystemMessage() synthesizes a fresh SystemMessage (no metadata) only when
 * the bag holds more than one system message — withSystemMessage() never leaves more than one,
 * so that case can't occur here.
 */
abstract readonly class AbstractSystemSectionInputProcessor implements InputProcessorInterface
{
    private const string SECTIONS_KEY = 'ada_system_sections';

    /**
     * Stable identifier of this section, used as the idempotency marker.
     */
    abstract protected function sectionId(): string;

    /**
     * The markdown block to append, or null when this run needs none.
     */
    abstract protected function section(Input $input): ?string;

    final public function processInput(Input $input): void
    {
        $section = $this->section($input);
        if (null === $section || '' === trim($section)) {
            return;
        }

        $bag = $input->getMessageBag();
        $system = $bag->getSystemMessage();

        $injected = $system?->getMetadata()->get(self::SECTIONS_KEY, []) ?? [];
        if (!\is_array($injected)) {
            $injected = [];
        }
        /** @var list<string> $injected */
        if (\in_array($this->sectionId(), $injected, true)) {
            return;
        }

        $existing = (string) ($system?->getContent() ?? '');
        $merged = Message::forSystem('' === $existing ? $section : $existing."\n\n".$section);

        if (null !== $system) {
            // copy everything first, then set our own key — reversing the order would let the
            // copied (stale) list win
            $merged->getMetadata()->merge($system->getMetadata());
        }

        $injected[] = $this->sectionId();
        $merged->getMetadata()->add(self::SECTIONS_KEY, array_values(array_unique($injected)));

        // in place: AssistantStreamer reads the bag it passed to the agent back as the turn's transcript
        $bag->removeSystemMessage();
        $bag->prepend($merged);
    }
}
