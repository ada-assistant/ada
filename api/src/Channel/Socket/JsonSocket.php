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

namespace App\Channel\Socket;

use WebSocket\Client;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Exception\ExceptionInterface;
use WebSocket\Middleware\CloseHandler;
use WebSocket\Middleware\PingResponder;

/**
 * Built by JsonSocketFactory, one per connection: it is not a service. An error never repeats the
 * address: a platform may put a credential in it.
 */
final class JsonSocket implements JsonSocketInterface
{
    private Client $client;

    public function __construct(string $url)
    {
        $this->client = new Client($url);
        $this->client->addMiddleware(new CloseHandler())->addMiddleware(new PingResponder());
    }

    public function send(array $frame): void
    {
        try {
            $this->client->text(json_encode($frame, \JSON_THROW_ON_ERROR));
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException('The WebSocket could not be written to ('.$e::class.').');
        }
    }

    public function receive(float $timeoutSeconds): ?array
    {
        try {
            $this->client->setTimeout($timeoutSeconds);
            $content = $this->client->receive()->getContent();
        } catch (ConnectionTimeoutException) {
            return null;
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException('The WebSocket was lost ('.$e::class.').');
        }

        $frame = json_decode($content, true);

        // a ping, a pong, or something that is not an event: nothing to hand over
        return \is_array($frame) ? $frame : [];
    }

    public function close(): void
    {
        try {
            $this->client->close();
            $this->client->disconnect();
        } catch (ExceptionInterface) {
            // already gone
        }
    }
}
