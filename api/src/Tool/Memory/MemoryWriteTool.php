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
use App\Enum\MemorySource;
use App\Enum\PolicyDecision;
use App\Enum\PrivacyLevel;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\Memory\FactMatcher;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('memory_save', description: 'Remember a durable fact about the user. One call per discrete fact.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.memory_save', 'lucide:brain', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::PERSONAL, subagent: false, temporary: false, capability: UserCapability::MEMORY_GENERATION)])]
final readonly class MemoryWriteTool
{
    private const int MAX_VALUE_BYTES = 10_240;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ConversationContext $conversationContext,
        private LoggerInterface $logger,
        private MemoryFactRepository $factRepository,
        private MemoryRepository $memoryRepository,
    ) {
    }

    public function __invoke(string $content): string
    {
        if (\strlen($content) > self::MAX_VALUE_BYTES) {
            throw new \RuntimeException(\sprintf('Content exceeds the maximum size of %d bytes.', self::MAX_VALUE_BYTES));
        }

        $owner = $this->conversationContext->requireOwner();

        // the index the model reads is frozen and only gists, so it cannot tell what is already known:
        // a fact that was saved or extracted before is not stored again
        $new = FactMatcher::profile($content);
        $pool = [];

        foreach ($this->factRepository->findByOwner($owner, PrivacyLevel::cases()) as $fact) {
            $pool[] = FactMatcher::profile((string) $fact->getContent());
        }

        foreach ($this->memoryRepository->findByOwner($owner, PrivacyLevel::cases()) as $memory) {
            $pool[] = FactMatcher::profile((string) $memory->getContent());
        }

        $nearest = FactMatcher::nearest($new, $pool);

        if (null !== $nearest && $nearest[1]->isKnown()) {
            return ToolOutput::encode(['stored' => false, 'already_known' => true]);
        }

        // always private: only the user publishes a fact, from /memory
        $memory = (new Memory())
            ->setOwner($owner)
            ->setContent($content)
            ->setObservedAt(new \DateTimeImmutable())
            ->setPrivacy(PrivacyLevel::PRIVATE)
            ->setSource(MemorySource::SAVED)
            ->setConversation($this->conversationContext->get());

        $this->entityManager->persist($memory);
        $this->entityManager->flush();

        $this->logger->info('memory_save', ['preview' => mb_substr($content, 0, 80)]);

        return ToolOutput::encode(['stored' => true]);
    }
}
