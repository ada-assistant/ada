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

namespace App\MessageHandler;

use App\Ai\ConversationTitle;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\TierLlm;
use App\Entity\Conversation;
use App\Mercure\UserEventPublisher;
use App\Message\GenerateConversationTitle;
use App\Repository\ConversationRepository;
use App\Schedule\TaskRunQuote;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class GenerateConversationTitleHandler
{
    public function __construct(
        private ConversationRepository $conversationRepository,
        private EntityManagerInterface $entityManager,
        private TierLlm $tierLlm,
        private ConfiguredTiers $tiers,
        private UserEventPublisher $userEventPublisher,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(GenerateConversationTitle $message): void
    {
        $conversation = $this->conversationRepository->find($message->conversationId);
        if (null === $conversation) {
            return;
        }

        // idempotent: a *final* title may already be set (manual rename, retry, race) — a
        // provisional one (MessageSubmitter::startConversation()) is still fair game
        if (null !== $conversation->getTitle() && !$conversation->isTitlePending()) {
            return;
        }

        $userMessage = null;
        $assistantMessage = null;
        foreach ($conversation->getMessages() as $chatMessage) {
            $role = $chatMessage->getRole();
            if (null === $userMessage && Role::User->value === $role) {
                // a quoted task result is not what the conversation is about
                $userMessage = TaskRunQuote::strip((string) $chatMessage->getContent());
            } elseif (null === $assistantMessage && Role::Assistant->value === $role) {
                $assistantMessage = (string) $chatMessage->getContent();
            }

            if (null !== $userMessage && null !== $assistantMessage) {
                break;
            }
        }

        if (null === $userMessage) {
            return;
        }

        try {
            $title = $this->generateTitle($conversation, $userMessage, $assistantMessage ?? '');
        } catch (\Throwable $e) {
            $this->logger?->warning('Generating a conversation title failed; a title derived from the message is used instead.', ['conversation_id' => $message->conversationId, 'exception' => $e]);
            $title = '';
        }

        // the model took its time: a title typed by hand meanwhile is the one that stays
        $this->entityManager->refresh($conversation);
        if (null !== $conversation->getTitle() && !$conversation->isTitlePending()) {
            return;
        }

        if ('' === trim($title)) {
            // LLM unavailable / empty completion (invoke() swallows and returns '' without
            // throwing): keep the provisional title already in place, or derive one fresh
            $title = $conversation->isTitlePending() ? (string) $conversation->getTitle() : '';
            if ('' === $title) {
                $title = ConversationTitle::fromMessage($userMessage) ?? '';
            }
        }

        if ('' === $title) {
            // nothing usable to title with either; leave title null so the sidebar shows its
            // default label, but stop advertising a generation still owed
            if ($conversation->isTitlePending()) {
                $conversation->setTitlePending(false);
                $this->entityManager->flush();
            }

            return;
        }

        $changed = $title !== $conversation->getTitle();

        // not user-visible content the way a message is: does not touch $lastActivityAt, so a
        // generated title cannot mark the conversation unread
        $conversation->setTitle($title);
        $conversation->setTitlePending(false);
        $this->entityManager->flush();

        if ($changed) {
            $this->userEventPublisher->conversationUpdated($conversation);
        }
    }

    private function generateTitle(Conversation $conversation, string $userMessage, string $assistantMessage): string
    {
        $prompt = \sprintf(
            "Generate a very short title (5-7 words maximum) summarizing this exchange.\nPlain text only — no markdown, no asterisks, no underscores, no backticks, no leading #, no quotes, no trailing punctuation.\nWrite the title in the same language as the user's message below.\nUser: %s\nAssistant: %s",
            mb_substr($userMessage, 0, 400),
            mb_substr($assistantMessage, 0, 400),
        );

        // the conversation's own model, never metered: a title is a few dozen tokens and never blocks on quota
        $title = $this->tierLlm->invoke($this->tiers->resolveFor($conversation), $prompt, unbilled: true);

        return mb_substr(trim($this->sanitizeTitle($title), " \"'."), 0, 255);
    }

    private function sanitizeTitle(string $title): string
    {
        // strip leading markdown heading markers
        $title = preg_replace('/^\s*#{1,6}\s*/', '', $title) ?? $title;

        // strip emphasis/code markers: ** __ * _ `
        $title = preg_replace('/([*_`])\1?/', '', $title) ?? $title;

        return trim($title);
    }
}
