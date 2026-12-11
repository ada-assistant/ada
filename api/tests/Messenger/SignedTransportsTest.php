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

namespace App\Tests\Messenger;

use App\Message\GenerateConversationTitle;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Yaml\Yaml;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
#[ResetDatabase]
final class SignedTransportsTest extends KernelTestCase
{
    public function testEveryTransportSignsItsMessages(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/messenger.yaml');
        $transports = $config['framework']['messenger']['transports'];

        self::assertNotEmpty($transports);
        foreach ($transports as $name => $transport) {
            self::assertTrue($transport['sign'] ?? false, \sprintf('The "%s" transport must sign its messages.', $name));
        }
    }

    public function testASignedMessageComesBack(): void
    {
        $transport = $this->failedTransport();
        $transport->send(new Envelope(new GenerateConversationTitle(42)));

        $message = $this->receiveOne($transport);

        self::assertInstanceOf(GenerateConversationTitle::class, $message);
        self::assertSame(42, $message->conversationId);
    }

    public function testARowWrittenWithoutASignatureIsNeverUnserialized(): void
    {
        $transport = $this->failedTransport();
        $transport->send(new Envelope(new GenerateConversationTitle(42)));
        $this->rewriteHeaders(static function (array $headers): array {
            unset($headers['Body-Sign']);

            return $headers;
        });

        self::assertInstanceOf(MessageDecodingFailedException::class, $this->receiveOne($transport));
    }

    public function testATamperedBodyIsRefused(): void
    {
        $transport = $this->failedTransport();
        $transport->send(new Envelope(new GenerateConversationTitle(42)));

        $connection = self::getContainer()->get(Connection::class);
        $body = $connection->fetchOne('SELECT body FROM messenger_messages');
        $connection->executeStatement('UPDATE messenger_messages SET body = ?', [str_replace('i:42;', 'i:43;', $body)]);

        self::assertInstanceOf(MessageDecodingFailedException::class, $this->receiveOne($transport));
    }

    private function failedTransport(): TransportInterface
    {
        $transport = self::getContainer()->get('messenger.transport.failed');
        \assert($transport instanceof TransportInterface);

        return $transport;
    }

    private function receiveOne(TransportInterface $transport): object
    {
        $envelopes = [...$transport->get()];
        self::assertCount(1, $envelopes);

        return $envelopes[0]->getMessage();
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $rewrite */
    private function rewriteHeaders(callable $rewrite): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $headers = json_decode($connection->fetchOne('SELECT headers FROM messenger_messages'), true, flags: \JSON_THROW_ON_ERROR);
        $connection->executeStatement('UPDATE messenger_messages SET headers = ?', [json_encode($rewrite($headers), \JSON_THROW_ON_ERROR)]);
    }
}
