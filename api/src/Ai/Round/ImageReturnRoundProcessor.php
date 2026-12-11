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

namespace App\Ai\Round;

use App\Ai\ConversationContext;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\GeneratedMedia;
use App\Enum\MediaKind;
use App\Media\GeneratedMediaStorage;
use App\Repository\GeneratedMediaRepository;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Shows the model the image image_generate just drew. A tool result is text only on the wire, so
 * the picture travels as a user message appended after the round's tool results, once per image,
 * and only for a tier whose model declares `vision` — a model that cannot read an image would
 * fail the whole request.
 *
 * Priority -65: after the tool selection (-60…-62), before ContextBudgetRoundProcessor (-70) so the
 * image weighs in the budget.
 *
 * Invariants, load-bearing:
 *  - append after the whole block of tool results, never between them: an OpenAI-compatible
 *    endpoint wants every "tool" message right behind its assistant "tool_calls" entry. Hence the
 *    last message must be a ToolCallMessage, and the bag is only ever add()ed to (Execution\Runner
 *    keeps its own reference, see Round).
 *  - nothing is persisted. The history replayed on the next turn is text, so the prompt prefix stays
 *    byte-identical; the model sees the picture for the turn that drew it, and the image bytes are
 *    read from disk as they are, never re-encoded.
 *  - once per image: the message stays in the bag for the following rounds, and carries the uuid it
 *    returned so the next pass does not add it again.
 */
#[AsRoundProcessor(priority: -65)]
final readonly class ImageReturnRoundProcessor implements RoundProcessorInterface
{
    private const string RETURNED_KEY = 'ada_image_returned';

    public function __construct(
        private ConversationContext $conversationContext,
        private ConfiguredTiers $configuredTiers,
        private TurnStepCollector $steps,
        private GeneratedMediaRepository $media,
        private GeneratedMediaStorage $storage,
        private LoggerInterface $logger,
    ) {
    }

    public function process(Round $round): void
    {
        $conversation = $this->conversationContext->get();
        if (null === $conversation || !$this->configuredTiers->resolve($conversation->getModel())->vision) {
            return;
        }

        $bag = $round->getMessageBag();
        $messages = $bag->getMessages();
        if (!end($messages) instanceof ToolCallMessage) {
            return;
        }

        $returned = [];
        foreach ($messages as $message) {
            if ($message instanceof UserMessage && $message->getMetadata()->has(self::RETURNED_KEY)) {
                $returned[] = $message->getMetadata()->get(self::RETURNED_KEY);
            }
        }

        foreach ($this->steps->steps() as $step) {
            foreach ($step['media'] ?? [] as $entry) {
                // a sound or a video is not something a vision model reads
                $uuid = $entry['id'];
                if (MediaKind::Image->value !== $entry['kind'] || \in_array($uuid, $returned, true)) {
                    continue;
                }

                $image = $this->media->findOneBy(['uuid' => $uuid]);
                if (!$image instanceof GeneratedMedia || $image->getConversation()?->getId() !== $conversation->getId()) {
                    continue;
                }

                $path = $this->storage->path($image);
                if (!is_readable($path)) {
                    $this->logger->warning('A generated image could not be shown to the model: its file is unreadable.', ['image' => $uuid]);

                    continue;
                }

                $message = Message::ofUser(new Text('Image produced by image_generate; the user already sees it:'), Image::fromFile($path));
                $message->getMetadata()->add(self::RETURNED_KEY, $uuid);
                $bag->add($message);
            }
        }
    }
}
