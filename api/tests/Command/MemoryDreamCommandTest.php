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

use App\Entity\User;
use App\Memory\MemoryDreamer;
use App\Memory\MemoryMaintenanceGuard;
use App\Repository\UserRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class MemoryDreamCommandTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $report
     *
     * @return array{int, string}
     */
    private function execute(?array $report, bool $dryRun = false, string $owner = 'me@example.com', ?MemoryMaintenanceGuard $guard = null, bool $knownUser = true): array
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $users = $this->createStub(UserRepository::class);
        $users->method('findOneByEmail')->willReturn($knownUser ? $user : null);

        $dreamer = $this->createStub(MemoryDreamer::class);
        $dreamer->method('dream')->willReturn($report ?? []);

        $buffer = new BufferedOutput();
        $status = (new \App\Command\MemoryDreamCommand($dreamer, $users, $guard ?? new MemoryMaintenanceGuard(new ArrayAdapter())))(new SymfonyStyle(new ArrayInput([]), $buffer), $owner, $dryRun);

        return [$status, (string) preg_replace('/\s+/', ' ', $buffer->fetch())];
    }

    public function testItNeedsAKnownOwner(): void
    {
        self::assertSame(Command::FAILURE, $this->execute(null, owner: '')[0]);
        self::assertSame(Command::FAILURE, $this->execute(null, knownUser: false)[0]);
    }

    public function testItPrintsEachProposalWithWhatItReplacesAndTheCounts(): void
    {
        [$status, $output] = $this->execute(['conversations' => 3, 'calls' => 1, 'added' => 1, 'corrected' => 1, 'patterns' => 0, 'refused' => 2, 'plan' => [
            ['op' => 'add', 'text' => 'Court le dimanche', 'replaces' => null, 'from' => 'c2'],
            ['op' => 'correct', 'text' => 'Possède une Seat', 'replaces' => 'Possède une Golf', 'from' => 'c1'],
        ]], true);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[add] Court le dimanche (from c2)', $output);
        self::assertStringContainsString('[correct] Possède une Seat (from c1) replaces: Possède une Golf', $output);
        self::assertStringContainsString('Dry run', $output);
        self::assertStringContainsString('3 conversation(s) read: 1 added, 1 corrected, 0 inferred, 2 proposal(s) refused', $output);
    }

    public function testAUserBeingProcessedElsewhereIsLeftAlone(): void
    {
        $guard = new MemoryMaintenanceGuard(new ArrayAdapter());
        $guard->claim(1);

        self::assertSame(Command::FAILURE, $this->execute(null, guard: $guard)[0]);
    }
}
