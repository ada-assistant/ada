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

namespace App\Tests\Logging;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\User;
use App\Logging\LogContextProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class LogContextProcessorTest extends TestCase
{
    private static function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity::class, 'id'))->setValue($entity, $id);

        return $entity;
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function record(array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, 'something', $context);
    }

    public function testAConversationTurnIsStampedWithTheConversationAndItsOwner(): void
    {
        /** @var User $owner */
        $owner = self::withId(new User(), 7);
        /** @var Conversation $conversation */
        $conversation = self::withId((new Conversation())->setOwner($owner), 42);
        $context = new ConversationContext();
        $context->set($conversation);

        $record = (new LogContextProcessor($context, new TokenStorage()))(self::record());

        self::assertSame(42, $record->extra['conversation_id']);
        self::assertSame(7, $record->extra['owner_id']);
    }

    public function testARequestOutsideAConversationFallsBackOnTheAuthenticatedUser(): void
    {
        /** @var User $user */
        $user = self::withId(new User(), 9);
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($user, 'main', []));

        $record = (new LogContextProcessor(new ConversationContext(), $storage))(self::record());

        self::assertSame(9, $record->extra['owner_id']);
        self::assertArrayNotHasKey('conversation_id', $record->extra);
    }

    public function testACallSiteKeyIsNeverOverwritten(): void
    {
        /** @var User $owner */
        $owner = self::withId(new User(), 7);
        /** @var Conversation $conversation */
        $conversation = self::withId((new Conversation())->setOwner($owner), 42);
        $context = new ConversationContext();
        $context->set($conversation);

        $record = (new LogContextProcessor($context, new TokenStorage()))(self::record(['conversation_id' => 1, 'owner_id' => 2]));

        self::assertArrayNotHasKey('conversation_id', $record->extra);
        self::assertArrayNotHasKey('owner_id', $record->extra);
    }

    public function testNothingIsAddedWithoutAnyContext(): void
    {
        $record = (new LogContextProcessor(new ConversationContext(), new TokenStorage()))(self::record());

        self::assertSame([], $record->extra);
    }

    public function testEveryRecordCarriesTheVersionOfAda(): void
    {
        $record = (new LogContextProcessor(new ConversationContext(), new TokenStorage(), '0.2.0'))(self::record());

        self::assertSame(['ada_version' => '0.2.0'], $record->extra);
    }

    public function testAnEmptyVersionIsLeftOut(): void
    {
        foreach ([null, ''] as $version) {
            $record = (new LogContextProcessor(new ConversationContext(), new TokenStorage(), $version))(self::record());

            self::assertSame([], $record->extra);
        }
    }
}
