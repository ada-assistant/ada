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

namespace App\Mcp;

use App\Http\SourceFetchException;
use App\Mcp\OAuth\OAuthDiscovery;
use App\Mcp\OAuth\OAuthException;

/**
 * Tells, before anything is saved, whether an MCP endpoint wants OAuth: an `initialize` sent with
 * no credentials is answered 401 by a server that does — and how Ada can get a client there.
 */
class McpProbe
{
    public function __construct(private readonly OAuthDiscovery $discovery)
    {
    }

    /**
     * @return array{auth: 'oauth'|'none', registration: 'dynamic'|'manual'|null}
     */
    public function detect(string $url): array
    {
        try {
            $challenge = $this->discovery->challenge($url);
        } catch (\Throwable $e) {
            throw SourceFetchException::transport('The MCP server is unreachable.', $e);
        }

        if (401 !== $challenge['status']) {
            if ($challenge['status'] >= 400) {
                throw new SourceFetchException(\sprintf('The MCP server answered HTTP %d.', $challenge['status']), 'HTTP '.$challenge['status']);
            }

            return ['auth' => 'none', 'registration' => null];
        }

        try {
            $metadata = $this->discovery->discover($url, $challenge['resourceMetadata']);
        } catch (OAuthException) {
            return ['auth' => 'oauth', 'registration' => null];
        }

        return ['auth' => 'oauth', 'registration' => isset($metadata['registration_endpoint']) ? 'dynamic' : 'manual'];
    }
}
