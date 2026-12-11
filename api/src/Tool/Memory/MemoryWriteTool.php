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

namespace App\Tool\Memory;

use App\Ai\ConversationContext;
use App\Entity\Memory;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('memory_save', description: 'Remember a durable fact about the user. One call per discrete fact.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.memory_save', 'lucide:brain', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false, temporary: false)])]
final readonly class MemoryWriteTool
{
    private const int MAX_VALUE_BYTES = 10_240;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ConversationContext $conversationContext,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(string $content): string
    {
        if (\strlen($content) > self::MAX_VALUE_BYTES) {
            throw new \RuntimeException(\sprintf('Content exceeds the maximum size of %d bytes.', self::MAX_VALUE_BYTES));
        }

        $owner = $this->conversationContext->requireOwner();

        // always private: only the user publishes a fact, from /memory
        $memory = (new Memory())
            ->setOwner($owner)
            ->setContent($content)
            ->setObservedAt(new \DateTimeImmutable())
            ->setPrivacy(PrivacyLevel::PRIVATE);

        $this->entityManager->persist($memory);
        $this->entityManager->flush();

        $this->logger->info('memory_save', ['preview' => mb_substr($content, 0, 80)]);

        return ToolOutput::encode(['stored' => true]);
    }
}
