<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * The MCP client side of one server reached over its standard input and output: one JSON-RPC
 * message per line. Hand-written like LocalToolServer is: the phar does not embed `mcp/sdk`.
 *
 * Nothing here blocks by itself: `send()` writes a request, `poll()` reads what arrived, `take()`
 * hands an answer over. Several servers are started side by side that way.
 */
final class StdioClient
{
    public const string PROTOCOL_VERSION = '2025-06-18';
    private const int MAX_PENDING_BYTES = 4_194_304;
    private const int STDERR_TAIL_BYTES = 4_000;

    private InputStream $input;
    private string $buffer = '';
    private string $stderr = '';
    private int $nextId = 1;

    /** @var array<int, array<string, mixed>> */
    private array $answers = [];

    /** @var array<int, true> the requests still waited for: an answer to anything else is dropped, not kept */
    private array $waiting = [];

    /**
     * @param (\Closure(Process): void)|null $terminate stops the server and what it started; the process alone by default
     */
    public function __construct(private readonly Process $process, private readonly ?\Closure $terminate = null)
    {
        $this->input = new InputStream();
    }

    public function start(): void
    {
        $this->process->setInput($this->input);
        // straight into our buffers: read back from the process and then cleared, bytes would be lost in between
        $this->process->disableOutput();
        $this->process->start(function (string $type, string $data): void {
            if (Process::OUT === $type) {
                $this->buffer .= $data;
            } else {
                $this->stderr = substr($this->stderr.$data, -self::STDERR_TAIL_BYTES);
            }
        });
    }

    /**
     * @param array<string, mixed> $params
     */
    public function send(string $method, array $params = []): int
    {
        $id = $this->nextId++;
        $this->waiting[$id] = true;
        $this->write(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        return $id;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function notify(string $method, array $params = []): void
    {
        $this->write(['jsonrpc' => '2.0', 'method' => $method, ...([] === $params ? [] : ['params' => $params])]);
    }

    public function poll(): void
    {
        // asking the process is what reads its pipes
        $this->process->isRunning();

        while (false !== ($end = strpos($this->buffer, "\n"))) {
            $line = trim(substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 1);
            $message = '' === $line ? null : json_decode($line, true);
            if (!\is_array($message)) {
                continue;
            }

            if (isset($message['method'])) {
                // a request of the server's (sampling, roots…): nothing of the kind is offered. Its notifications are dropped
                if (isset($message['id'])) {
                    $this->write(['jsonrpc' => '2.0', 'id' => $message['id'], ...('ping' === $message['method'] ? ['result' => new \stdClass()] : ['error' => ['code' => -32601, 'message' => 'Method not found']])]);
                }

                continue;
            }

            if (\is_int($message['id'] ?? null) && isset($this->waiting[$message['id']])) {
                $this->answers[$message['id']] = $message;
            }
        }

        if (\strlen($this->buffer) > self::MAX_PENDING_BYTES) {
            $this->stop();

            throw new McpException('The server sent a message too large to read.');
        }
    }

    /**
     * @return array<string, mixed>|null the result of request `$id`, null while it has not come
     *
     * @throws McpException when the server answered with an error, or is gone
     */
    public function take(int $id): ?array
    {
        $answer = $this->answers[$id] ?? null;
        if (null === $answer) {
            if (!$this->process->isRunning()) {
                throw new McpException('The server stopped'.('' === trim($this->stderr) ? '.' : ': '.$this->stderrTail()));
            }

            return null;
        }

        unset($this->answers[$id], $this->waiting[$id]);
        if (isset($answer['error'])) {
            $message = \is_array($answer['error']) && \is_string($answer['error']['message'] ?? null) ? $answer['error']['message'] : 'unknown error';

            throw new McpException(mb_substr($message, 0, 1_000));
        }

        return \is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }

    /**
     * @param array<string, mixed>    $params
     * @param (\Closure(): bool)|null $cancelled asked while waiting; true gives the call up
     *
     * @return array<string, mixed>
     */
    public function request(string $method, array $params, float $timeoutSeconds, ?\Closure $cancelled = null): array
    {
        $id = $this->send($method, $params);
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $this->poll();
            $result = $this->take($id);
            if (null !== $result) {
                return $result;
            }

            $gaveUp = null !== $cancelled && $cancelled();
            if ($gaveUp || microtime(true) >= $deadline) {
                unset($this->waiting[$id]);
                $this->notify('notifications/cancelled', ['requestId' => $id, 'reason' => $gaveUp ? 'cancelled by the user' : 'timed out']);

                throw new McpException($gaveUp ? 'Stopped by the user before the server answered.' : \sprintf('The server did not answer within %d s.', (int) $timeoutSeconds));
            }

            usleep(5_000);
        }
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function pid(): ?int
    {
        return $this->process->getPid();
    }

    public function stderrTail(): string
    {
        return trim(mb_strcut($this->stderr, max(0, \strlen($this->stderr) - 600)));
    }

    public function stop(): void
    {
        try {
            $this->input->close();
            null === $this->terminate ? $this->process->stop(1.0) : ($this->terminate)($this->process);
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function write(array $message): void
    {
        if (!$this->process->isRunning()) {
            return;
        }

        $this->input->write(json_encode($message, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE)."\n");
    }
}
