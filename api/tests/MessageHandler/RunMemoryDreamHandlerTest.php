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

namespace App\Tests\MessageHandler;

use App\Entity\User;
use App\Memory\MemoryDreamer;
use App\Memory\MemoryMaintenanceGuard;
use App\Message\RunMemoryDream;
use App\MessageHandler\RunMemoryDreamHandler;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RunMemoryDreamHandlerTest extends TestCase
{
    private function user(?string $lastDream): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        if (null !== $lastDream) {
            (new \ReflectionProperty(User::class, 'lastDreamAt'))->setValue($user, new \DateTimeImmutable($lastDream));
        }

        return $user;
    }

    private function handler(User $user, MemoryDreamer $dreamer, bool $enabled, ?MemoryMaintenanceGuard $guard = null, ?EntityManagerInterface $em = null, ?UserRepository $users = null): RunMemoryDreamHandler
    {
        if (null === $users) {
            $users = $this->createStub(UserRepository::class);
            $users->method('findAllIds')->willReturn([1]);
            $users->method('find')->willReturn($user);
        }

        return new RunMemoryDreamHandler($users, $dreamer, $guard ?? new MemoryMaintenanceGuard(new ArrayAdapter()), $em ?? $this->createStub(EntityManagerInterface::class), $this->createStub(LoggerInterface::class), $enabled, 7);
    }

    public function testNothingRunsWhileTheDreamIsOff(): void
    {
        $dreamer = $this->createMock(MemoryDreamer::class);
        $dreamer->expects($this->never())->method('dream');

        ($this->handler($this->user(null), $dreamer, false))(new RunMemoryDream());
    }

    public function testAPersonNeverReflectedOnOrNotForAWeekIsReflectedOn(): void
    {
        foreach ([null, '-8 days'] as $last) {
            $dreamer = $this->createMock(MemoryDreamer::class);
            $dreamer->expects($this->once())->method('dream');

            ($this->handler($this->user($last), $dreamer, true))(new RunMemoryDream());
        }
    }

    public function testAPersonWhoSwitchedMemoryOffIsNeverReadButTheirWindowMovesOn(): void
    {
        $dreamer = $this->createMock(MemoryDreamer::class);
        $dreamer->expects($this->never())->method('dream');
        $users = $this->createMock(UserRepository::class);
        $users->method('findAllIds')->willReturn([1]);
        $users->method('find')->willReturn($this->user(null)->setMemoryGeneration(false));
        $users->expects($this->once())->method('markDreamed')->with(1, $this->isInstanceOf(\DateTimeImmutable::class));

        ($this->handler($this->user(null), $dreamer, true, users: $users))(new RunMemoryDream());
    }

    public function testAPersonReflectedOnRecentlyIsSkipped(): void
    {
        $dreamer = $this->createMock(MemoryDreamer::class);
        $dreamer->expects($this->never())->method('dream');

        ($this->handler($this->user('-2 days'), $dreamer, true))(new RunMemoryDream());
    }

    public function testAPersonAlreadyBeingProcessedIsSkippedAndAClaimIsAlwaysReleased(): void
    {
        $cache = new ArrayAdapter();
        $guard = new MemoryMaintenanceGuard($cache);
        $guard->claim(1);
        $dreamer = $this->createMock(MemoryDreamer::class);
        $dreamer->expects($this->never())->method('dream');
        ($this->handler($this->user(null), $dreamer, true, $guard))(new RunMemoryDream());

        $guard->release(1);
        $failing = $this->createStub(MemoryDreamer::class);
        $failing->method('dream')->willThrowException(new \RuntimeException('boom'));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        ($this->handler($this->user(null), $failing, true, $guard, $em))(new RunMemoryDream());

        self::assertTrue($guard->claim(1));
    }
}
