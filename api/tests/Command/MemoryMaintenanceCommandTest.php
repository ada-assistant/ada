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

namespace App\Tests\Command;

use App\Command\MemoryMaintenanceCommand;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Memory\Extraction;
use App\Memory\LabelledFact;
use App\Memory\MemoryFiler;
use App\Memory\MemoryLlm;
use App\Memory\MemoryMaintenanceRunner;
use App\Memory\TranscriptRenderer;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class MemoryMaintenanceCommandTest extends TestCase
{
    /** @return array{MemoryMaintenanceRunner, Stub&UserRepository} */
    private function makeRunner(): array
    {
        $userRepo = $this->createStub(UserRepository::class);

        $filer = $this->createStub(MemoryFiler::class);
        $filer->method('file')->willReturn(['filed' => 0, 'themes' => 0, 'calls' => 0, 'summaries' => 0]);

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $this->createStub(ConversationRepository::class),
            $this->createStub(ChatMessageRepository::class),
            $this->createStub(MemoryLlm::class),
            new TranscriptRenderer(),
            $filer,
            $this->createStub(EntityManagerInterface::class),
        );

        return [$runner, $userRepo];
    }

    public function testRunsAndPrintsReport(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $output = $buffered->fetch();
        $this->assertStringContainsString('Users processed', $output);
        $this->assertStringContainsString('Souvenirs created', $output);
        $this->assertStringContainsString('Souvenirs filed into themes', $output);
        $this->assertStringContainsString('Themes created', $output);
        $this->assertStringContainsString('Theme summaries written', $output);
        $this->assertStringContainsString('Memory maintenance complete', $output);
    }

    public function testDryRunSaysNothingWasWritten(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, true);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('nothing was written', $buffered->fetch());
    }

    public function testUnknownOwnerFails(): void
    {
        [$runner, $userRepo] = $this->makeRunner();
        $userRepo->method('findOneByEmail')->willReturn(null);

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, false, 'ghost@example.com');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('No user found', $buffered->fetch());
    }

    /**
     * The counters cannot tell a good souvenir from a factually true but worthless one, which is
     * the only failure mode worth tuning the extraction prompt for. Printing what would be written,
     * grouped by the conversation that produced it, is what makes the prompt iterable at all — the
     * watermark does not move in a dry run, so the same conversations can be replayed indefinitely.
     */
    public function testDryRunListsTheExtractedFactsGroupedByConversation(): void
    {
        $output = $this->dryRunOutput(new Extraction(
            [new LabelledFact('Fait du vélo avec sa fille', 'Famille')],
            [['fact' => new LabelledFact('Cherche un casque', 'Loisirs'), 'reason' => Extraction::TRANSIENT]],
            "[Famille] Fait du vélo avec sa fille\n[Loisirs] Cherche un casque",
        ));

        $this->assertStringContainsString('Bike helmet for my daughter', $output);
        $this->assertStringContainsString('Fait du vélo avec sa fille', $output);
        $this->assertStringContainsString('(transient) [Loisirs] Cherche un casque', $output);
        $this->assertStringContainsString('Facts dropped by the filters', $output);
    }

    /** "the model found nothing" is only useful with the model's own reason next to it */
    public function testDryRunSaysWhyTheModelKeptNothing(): void
    {
        $output = $this->dryRunOutput(new Extraction([], [], '{"facts": []}', true, 'Échange ponctuel, rien de durable.'));

        $this->assertStringContainsString('The model listed no fact: Échange ponctuel, rien de durable.', $output);

        $this->assertStringContainsString('The model listed no fact.', $this->dryRunOutput(new Extraction([], [], '{"facts": []}', true)));
    }

    private function dryRunOutput(Extraction $extraction): string
    {
        $user = new User();
        $conversation = (new Conversation())->setOwner($user)->setTitle('Bike helmet for my daughter');

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);

        $conversationRepo = $this->createStub(ConversationRepository::class);
        $conversationRepo->method('findConsolidationCandidates')->willReturn([$conversation]);

        $message = (new ChatMessage())->setRole('user')->setContent(str_repeat('a', 400));
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($message, 1);

        $messageRepo = $this->createStub(ChatMessageRepository::class);
        $messageRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $messageRepo->method('findNonErrorAfterId')->willReturn([$message]);

        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('extractMemories')->willReturn($extraction);

        $filer = $this->createStub(MemoryFiler::class);
        $filer->method('file')->willReturn(['filed' => 0, 'themes' => 0, 'calls' => 0, 'summaries' => 0]);

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $conversationRepo,
            $messageRepo,
            $llm,
            new TranscriptRenderer(),
            $filer,
            $this->createStub(EntityManagerInterface::class),
        );

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $this->assertSame(Command::SUCCESS, (new MemoryMaintenanceCommand($runner, $userRepo))($io, true));

        return $buffered->fetch();
    }

    public function testMaxCallsMustBePositive(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, false, null, 0);

        $this->assertSame(Command::FAILURE, $exitCode);
    }

    public function testUntilDoneCannotBeCombinedWithDryRun(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, true, null, null, false, true);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--until-done', $buffered->fetch());
    }

    public function testResummarizeOnlyRewritesTheSummaries(): void
    {
        $user = new User();
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);

        $filer = $this->createMock(MemoryFiler::class);
        $filer->expects($this->never())->method('file');
        $filer->expects($this->never())->method('summarize');
        $filer->expects($this->once())->method('resummarize')->with($user)->willReturn(3);

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $this->createStub(ConversationRepository::class),
            $this->createStub(ChatMessageRepository::class),
            $this->createStub(MemoryLlm::class),
            new TranscriptRenderer(),
            $filer,
            $this->createStub(EntityManagerInterface::class),
        );

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, resummarize: true);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('3 theme summaries rewritten', $buffered->fetch());
    }

    /**
     * @param array<string, mixed> $regroup what the filer reports
     */
    private function dedupeOutput(array $regroup, bool $dryRun, bool $condense = false, int $summaries = 0): string
    {
        $user = new User();
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);

        $filer = $this->createMock(MemoryFiler::class);
        $filer->expects($this->once())->method('regroup')->with($user, false, true, $dryRun)->willReturn($regroup);
        $filer->expects($dryRun ? $this->never() : $this->once())->method('summarize')->willReturn($summaries);

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $this->createStub(ConversationRepository::class),
            $this->createStub(ChatMessageRepository::class),
            $this->createStub(MemoryLlm::class),
            new TranscriptRenderer(),
            $filer,
            $this->createStub(EntityManagerInterface::class),
        );

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $command = new MemoryMaintenanceCommand($runner, $userRepo);
        $exitCode = $condense ? $command($io, $dryRun, condense: true) : $command($io, $dryRun, dedupe: true);

        $this->assertSame(Command::SUCCESS, $exitCode);

        return $buffered->fetch();
    }

    public function testADedupeDryRunPrintsThePlanByThemeAndSummarisesNothing(): void
    {
        $output = $this->dedupeOutput(['themes' => 0, 'calls' => 1, 'archived' => 2, 'moved' => 0, 'plan' => [
            ['theme' => 'Voiture', 'reason' => 'duplicate', 'content' => 'Possède une Golf', 'replaced_by' => 'Possède une Golf de 2017'],
            ['theme' => 'Voiture', 'reason' => 'merged', 'content' => 'A un garage', 'replaced_by' => null],
        ]], true);

        $this->assertStringContainsString('Voiture', $output);
        $this->assertStringContainsString('[duplicate] Possède une Golf', $output);
        $this->assertStringContainsString('→ Possède une Golf de 2017', $output);
        $this->assertStringContainsString('[merged] A un garage', $output);
        $this->assertStringContainsString('2 fact(s) would be archived', $output);
        $this->assertStringContainsString('nothing was written', $output);
    }

    public function testADedupeDryRunWithNothingToDoSaysSo(): void
    {
        $this->assertStringContainsString('Nothing would be archived', $this->dedupeOutput(['themes' => 0, 'calls' => 0, 'archived' => 0, 'moved' => 0, 'plan' => []], true));
    }

    public function testADedupeReportsWhatItArchivedAndMoved(): void
    {
        $output = $this->dedupeOutput(['themes' => 1, 'calls' => 4, 'archived' => 5, 'moved' => 2, 'plan' => []], false, summaries: 3);

        $this->assertStringContainsString('1 theme(s) created, 5 fact(s) archived, 2 moved, 4 LLM call(s), 3 theme summaries rewritten', (string) preg_replace('/\\s+/', ' ', $output));
    }

    public function testCondenseIsAnAliasOfDedupe(): void
    {
        $this->assertStringContainsString('fact(s) archived', $this->dedupeOutput(['themes' => 0, 'calls' => 0, 'archived' => 0, 'moved' => 0, 'plan' => []], false, condense: true));
    }

    public function testOnlyDedupeCanBeADryRun(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, true, relabel: true);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--relabel', $buffered->fetch());
    }

    public function testResummarizeCannotBeCombinedWithADryRun(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, true, resummarize: true);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--resummarize', $buffered->fetch());
    }

    public function testThePauseCannotBeNegative(): void
    {
        [$runner, $userRepo] = $this->makeRunner();

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, false, null, null, false, true, -1);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--pause', $buffered->fetch());
    }

    /**
     * A backlog is read batch after batch, each batch filed into themes as it goes, and the
     * summaries are written once at the end — not after every batch.
     */
    public function testUntilDoneLoopsUntilNothingIsLeftThenSummarisesOnce(): void
    {
        $user = new User();
        $conversation = (new Conversation())->setOwner($user);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);

        $conversationRepo = $this->createStub(ConversationRepository::class);
        $conversationRepo->method('findConsolidationCandidates')->willReturnOnConsecutiveCalls([$conversation], [$conversation], []);

        $message = (new ChatMessage())->setRole('user')->setContent(str_repeat('a', 400));
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($message, 1);

        $messageRepo = $this->createStub(ChatMessageRepository::class);
        $messageRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $messageRepo->method('findNonErrorAfterId')->willReturn([$message]);

        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fait du vélo', 'Famille')]));

        $filer = $this->createMock(MemoryFiler::class);
        $filer->expects($this->exactly(3))->method('file')->willReturn(['filed' => 1, 'themes' => 0, 'calls' => 1, 'summaries' => 0]);
        $filer->expects($this->once())->method('summarize')->with($user, null)->willReturn(4);

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $conversationRepo,
            $messageRepo,
            $llm,
            new TranscriptRenderer(),
            $filer,
            $this->createStub(EntityManagerInterface::class),
        );

        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = (new MemoryMaintenanceCommand($runner, $userRepo))($io, false, null, null, false, true);
        $output = $buffered->fetch();

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Batch 1', $output);
        $this->assertStringContainsString('Batch 2', $output);
        $this->assertStringContainsString('Batch 3: 0 conversation(s) read', $output);
        $this->assertStringContainsString('Writing the theme summaries', $output);
        $this->assertMatchesRegularExpression('/Theme summaries written\s+4/', $output);
    }
}
