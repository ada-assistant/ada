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
use App\Entity\MemoryFact;
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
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
    private MemoryFactRepository&Stub $facts;
    private MemoryRepository&Stub $inbox;

    protected function setUp(): void
    {
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->context = new ConversationContext();
        $this->facts = $this->createStub(MemoryFactRepository::class);
        $this->inbox = $this->createStub(MemoryRepository::class);
        $this->tool = $this->toolOn($this->em, $this->createStub(LoggerInterface::class));
    }

    private function toolOn(EntityManagerInterface $em, LoggerInterface $logger): MemoryWriteTool
    {
        return new MemoryWriteTool($em, $this->context, $logger, $this->facts, $this->inbox);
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

        $tool = $this->toolOn($em, $this->createStub(LoggerInterface::class));
        ($tool)('New fact to remember.');
    }

    public function testLogsInfoOnSuccess(): void
    {
        $this->contextWithUser();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')
            ->with('memory_save', $this->callback(static fn (mixed $v): bool => \is_array($v)));

        $tool = $this->toolOn($this->em, $logger);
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

        $tool = $this->toolOn($em, $this->createStub(LoggerInterface::class));
        ($tool)('Some fact told to a public tier.');

        self::assertInstanceOf(Memory::class, $captured);
        self::assertSame(PrivacyLevel::PRIVATE, $captured->getPrivacy());
    }

    public function testAFactThatIsAlreadyStoredIsNotStoredAgain(): void
    {
        $this->contextWithUser();
        $this->facts->method('findByOwner')->willReturn([(new MemoryFact())->setContent('Possède une Golf de 2017 qui a 120 000 km')]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');

        /** @var array<string, mixed> $data */
        $data = json_decode($this->toolOn($em, $this->createStub(LoggerInterface::class))('Possède une Golf de 2017'), true);

        self::assertFalse($data['stored']);
        self::assertTrue($data['already_known']);
    }

    public function testAFactStillWaitingInTheInboxIsNotStoredAgain(): void
    {
        $this->contextWithUser();
        $this->inbox->method('findByOwner')->willReturn([(new Memory())->setContent('A une fille de 4 ans')]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');

        $data = json_decode($this->toolOn($em, $this->createStub(LoggerInterface::class))('A une fille de 4 ans.'), true);

        self::assertIsArray($data);
        self::assertFalse($data['stored']);
    }

    public function testAFactThatOnlyResemblesAStoredOneIsStored(): void
    {
        $this->contextWithUser();
        $this->facts->method('findByOwner')->willReturn([(new MemoryFact())->setContent('Possède une Seat Ibiza')]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');

        $data = json_decode($this->toolOn($em, $this->createStub(LoggerInterface::class))('Possède une Seat Ateca'), true);

        self::assertIsArray($data);
        self::assertTrue($data['stored']);
    }

    public function testACorrectionOfAStoredFactIsStored(): void
    {
        $this->contextWithUser();
        $this->facts->method('findByOwner')->willReturn([(new MemoryFact())->setContent("N'aime pas le café")]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');

        ($this->toolOn($em, $this->createStub(LoggerInterface::class)))('Aime le café');
    }

    public function testWhatIsSavedIsTiedToItsConversationAsSaved(): void
    {
        $this->contextWithUser();
        $captured = null;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$captured): void {
            $captured = $entity;
        });

        ($this->toolOn($em, $this->createStub(LoggerInterface::class)))('A new fact.');

        self::assertInstanceOf(Memory::class, $captured);
        self::assertSame(MemorySource::SAVED, $captured->getSource());
        self::assertSame($this->context->get(), $captured->getConversation());
    }
}
