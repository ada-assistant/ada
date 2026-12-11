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

namespace App\Mcp\Http;

use Psr\Http\Client\ClientExceptionInterface;

/** an answer the MCP transport cannot use; `authRequired` is a 401 that a token refresh did not fix */
final class McpHttpException extends \RuntimeException implements ClientExceptionInterface
{
    public function __construct(string $message, private readonly bool $authRequired = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isAuthRequired(): bool
    {
        return $this->authRequired;
    }
}
