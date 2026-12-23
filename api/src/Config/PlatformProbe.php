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

namespace App\Config;

use App\Ai\Platform\Dialect\Dialects;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks a configured provider for its models, the one call every one of them answers:
 * a wrong address or key shows here rather than in someone's first message.
 *
 * The address is the administrator's and may be on the private network (a local inference
 * server), like the calls of a turn. Nothing of the answer is handed back but its status and a
 * count, so this cannot be used to read what an internal service says.
 */
final readonly class PlatformProbe
{
    private const int TIMEOUT = 10;

    public function __construct(
        private InstanceConfigStore $store,
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @return array{ok: bool, status: int|null, duration_ms: int, models: int|null}|null null for a provider that is not configured
     */
    public function probe(string $name): ?array
    {
        $platform = $this->store->current()->platforms()[$name] ?? null;
        if (null === $platform) {
            return null;
        }

        $started = hrtime(true);
        $status = $models = null;

        try {
            $request = Dialects::of($platform['type'])->modelsRequest($platform['base_url'], $platform['api_key']);
            $response = $this->httpClient->request('GET', $request['url'], [
                'headers' => $request['headers'],
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
                // a redirect would carry the key to wherever the provider points
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if (200 === $status) {
                $data = json_decode($response->getContent(false), true);
                $models = \is_array($data) && \is_array($data[$request['list']] ?? null) ? \count($data[$request['list']]) : null;
            }
        } catch (ExceptionInterface) {
            // unreachable, refused, timed out: the status stays null
        }

        return ['ok' => 200 === $status, 'status' => $status, 'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'models' => $models];
    }
}
