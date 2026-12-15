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

namespace App\Channel\Mattermost;

use WebSocket\Client;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Exception\ExceptionInterface;
use WebSocket\Middleware\CloseHandler;
use WebSocket\Middleware\PingResponder;

/**
 * Built by MattermostSocketFactory, one per connection: it is not a service.
 */
final class MattermostSocket implements MattermostSocketInterface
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
            throw new \RuntimeException('The Mattermost WebSocket could not be written to.', 0, $e);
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
            throw new \RuntimeException('The Mattermost WebSocket was lost.', 0, $e);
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
