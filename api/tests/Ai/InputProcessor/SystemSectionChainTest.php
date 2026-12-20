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

namespace App\Tests\Ai\InputProcessor;

use App\Ai\ConversationContext;
use App\Ai\InputProcessor\ProjectContextInputProcessor;
use App\Ai\InputProcessor\ScheduledTaskInputProcessor;
use App\Ai\InputProcessor\SkillCatalogInputProcessor;
use App\Ai\InputProcessor\SubagentContextInputProcessor;
use App\Ai\InputProcessor\UserMemoryInputProcessor;
use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Entity\Project;
use App\Enum\ConversationType;
use App\Repository\ScheduledTaskRepository;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\SetupAwareToolRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Agent\Memory\StaticMemoryProvider;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Replays the exact chain App\Ai\InputProcessor\* runs behind, in priority order, driven for
 * several passes as a defense-in-depth check on AbstractSystemSectionInputProcessor's idempotency
 * marker (see its docblock — ai-agent 0.13's Agent::call() only runs the chain once per turn, but
 * the marker stays load-bearing regardless, not least because it also carries forward the vendor
 * MemoryInputProcessor's own marker). One pass is not enough to catch a duplication bug — it only
 * shows up from the second pass on.
 */
final class SystemSectionChainTest extends TestCase
{
    private Filesystem $filesystem;
    private string $skillsDir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->skillsDir = sys_get_temp_dir().'/ada-system-section-chain-test-'.uniqid();
        $this->filesystem->dumpFile($this->skillsDir.'/always/SKILL.md', "---\nname: always\ndescription: Always available.\n---\n\nBody.\n");
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->skillsDir);
    }

    public function testTheWholeChainIsStableAcrossToolRoundTrips(): void
    {
        $chain = $this->chain(withMemory: true);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        // 4 passes: a stress test of the idempotency marker alone, not a reproduction of how
        // often the framework actually calls this chain (once per turn, since ai-agent 0.13)
        for ($round = 0; $round < 4; ++$round) {
            foreach ($chain as $processor) {
                $processor->processInput($input);
            }
        }

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, 'Base prompt.'));
        self::assertSame(1, substr_count($system, '# Memory'));
        self::assertSame(1, substr_count($system, '# Available Skills'));
        self::assertSame(1, substr_count($system, '# Project Context'));
        self::assertSame(1, substr_count($system, '# Scheduled Task Execution'));
        self::assertSame(1, substr_count($system, '# Delegated Task Execution'));

        // memory last: it is the only volatile block, so everything above it stays byte-identical
        // from one turn to the next and a backend's KV prefix cache can be reused
        self::assertStringEndsWith('The user lives in Nantes.', trim($system));
    }

    public function testChainIsStableWithoutAnyMemory(): void
    {
        // nothing rebuilds the system message on its own here, so the idempotency marker alone
        // must carry the whole burden
        $chain = $this->chain(withMemory: false);
        $input = new Input('gpt', new MessageBag(Message::forSystem('Base prompt.')));

        for ($round = 0; $round < 4; ++$round) {
            foreach ($chain as $processor) {
                $processor->processInput($input);
            }
        }

        $system = (string) $input->getMessageBag()->getSystemMessage()?->getContent();

        self::assertSame(1, substr_count($system, 'Base prompt.'));
        self::assertSame(1, substr_count($system, '# Available Skills'));
        self::assertSame(1, substr_count($system, '# Project Context'));
        self::assertSame(1, substr_count($system, '# Scheduled Task Execution'));
        self::assertSame(1, substr_count($system, '# Delegated Task Execution'));
    }

    public function testTheChainFillsTheBagItWasGiven(): void
    {
        // AssistantStreamer keeps the bag it hands the agent as the turn's transcript (the empty-answer
        // rescue replays it): a processor that swaps the bag leaves it without system prompt or tool results
        $bag = new MessageBag(Message::forSystem('Base prompt.'), Message::ofUser('hi'));
        $input = new Input('gpt', $bag);

        foreach ($this->chain(withMemory: true) as $processor) {
            $processor->processInput($input);
        }

        self::assertSame($bag, $input->getMessageBag());
        self::assertStringContainsString('# Available Skills', (string) $bag->getSystemMessage()?->getContent());
    }

    /**
     * @return list<InputProcessorInterface>
     */
    private function chain(bool $withMemory): array
    {
        $conversationContext = new ConversationContext();
        $conversationContext->set(
            (new Conversation())
                ->setType(ConversationType::SCHEDULED)
                ->setProject((new Project())->setContext('Some project context.')),
        );

        $scope = new SubagentScope();
        $scope->enter();

        // declared in priority order, as AdaExtension wires them
        $chain = [];
        $chain[] = new SkillCatalogInputProcessor(new SkillCatalog($this->skillsDir), new SetupAwareToolRegistry([]), new ConversationContext());
        $chain[] = new ProjectContextInputProcessor($conversationContext);
        $chain[] = new ScheduledTaskInputProcessor($conversationContext, $this->createStub(DelegationPolicy::class), $this->createStub(ScheduledTaskRepository::class));
        $chain[] = new SubagentContextInputProcessor($scope, $conversationContext);
        if ($withMemory) {
            $chain[] = new UserMemoryInputProcessor(new ConversationContext(), new StaticMemoryProvider(['The user lives in Nantes.']));
        }

        return $chain;
    }
}
