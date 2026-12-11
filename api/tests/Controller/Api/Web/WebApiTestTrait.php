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

namespace App\Tests\Controller\Api\Web;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait WebApiTestTrait
{
    /**
     * Sends a same-origin JSON request, the way the SPA's fetch does.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $server
     *
     * @return array<string, mixed>
     */
    private function api(KernelBrowser $client, string $method, string $uri, ?array $body = null, array $server = []): array
    {
        $client->request($method, $uri, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR), server: $server + [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $content = (string) $client->getResponse()->getContent();

        return '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }
}
