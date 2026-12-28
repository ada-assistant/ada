<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\ForgeClientInterface;

final class FakeForgeClient implements ForgeClientInterface
{
    /** @var list<array{method: string, path: string, query: array<string, scalar>, body: ?array<string, mixed>, accept: ?string}> */
    public array $requests = [];

    /**
     * @param array<string, string|array<mixed>|\Throwable|\Closure(): (string|array<mixed>)> $responses keyed by "METHOD path"; anything else answers an empty list
     */
    public function __construct(private array $responses = [])
    {
    }

    public function request(string $method, string $path, array $query = [], ?array $body = null, ?string $accept = null): string
    {
        $this->requests[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'accept' => $accept];

        $response = $this->responses[$method.' '.$path] ?? [];
        if ($response instanceof \Closure) {
            $response = $response();
        }
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return \is_string($response) ? $response : json_encode($response, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    public function calls(): array
    {
        return array_map(static fn (array $request): string => $request['method'].' '.$request['path'], $this->requests);
    }
}
