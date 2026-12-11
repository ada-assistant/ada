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

namespace App\Tests\Tool\Memory;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Tool\Memory\MemoryWriteTool;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class MemoryWriteToolTest extends TestCase
{
    private EntityManagerInterface&Stub $em;
    private ConversationContext $context;
    private MemoryWriteTool $tool;

    protected function setUp(): void
    {
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->context = new ConversationContext();
        $this->tool = new MemoryWriteTool(
            $this->em,
            $this->context,
            $this->createStub(LoggerInterface::class),
        );
    }

    private function contextWithUser(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);

        $conversation = new Conversation();
        $conversation->setOwner($user);
        $this->context->set($conversation);

        return $user;
    }

    public function testReturnsValidJson(): void
    {
        $this->contextWithUser();

        $result = ($this->tool)('A nice fact about the user.');

        $this->assertJson($result);
    }

    public function testReturnsStoredTrue(): void
    {
        $this->contextWithUser();

        /** @var array<string, mixed> $data */
        $data = json_decode(($this->tool)('A nice fact.'), true);

        $this->assertTrue($data['stored']);
    }

    public function testTheFactIsDatedToday(): void
    {
        $this->contextWithUser();
        $persisted = null;
        $this->em->method('persist')->willReturnCallback(static function (object $o) use (&$persisted): void {
            $persisted = $o;
        });

        ($this->tool)('A nice fact.');

        $this->assertInstanceOf(Memory::class, $persisted);
        $this->assertSame((new \DateTimeImmutable())->format('Y-m-d'), $persisted->getObservedAt()?->format('Y-m-d'));
    }

    public function testThrowsWhenValueExceedsMaxBytes(): void
    {
        $this->contextWithUser();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exceeds the maximum size');

        ($this->tool)(str_repeat('X', 10_241));
    }

    public function testThrowsWhenNoUserInContext(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No authenticated user in the current conversation context');

        ($this->tool)('A fact.');
    }

    public function testPersistsNewMemory(): void
    {
        $this->contextWithUser();

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist')
            ->with($this->isInstanceOf(Memory::class));
        $em->expects($this->once())->method('flush');

        $tool = new MemoryWriteTool($em, $this->context, $this->createStub(LoggerInterface::class));
        ($tool)('New fact to remember.');
    }

    public function testLogsInfoOnSuccess(): void
    {
        $this->contextWithUser();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')
            ->with('memory_save', $this->callback(static fn (mixed $v): bool => \is_array($v)));

        $tool = new MemoryWriteTool($this->em, $this->context, $logger);
        ($tool)('A fact.');
    }

    public function testAlwaysStoresThePrivateLevelWhateverTheTier(): void
    {
        $this->contextWithUser();

        $captured = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$captured): void {
            $captured = $entity;
        });

        $tool = new MemoryWriteTool($em, $this->context, $this->createStub(LoggerInterface::class));
        ($tool)('Some fact told to a public tier.');

        self::assertInstanceOf(Memory::class, $captured);
        self::assertSame(PrivacyLevel::PRIVATE, $captured->getPrivacy());
    }
}
