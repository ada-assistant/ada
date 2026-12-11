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

namespace App\Http;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Absolute URLs of SPA pages, which have no Symfony route. Scheme and host come from the router's
 * context, which `framework.router.default_uri` fills in session-free workers and commands.
 */
final readonly class AppUrl
{
    public function __construct(private RouterInterface $router)
    {
    }

    public function absolute(string $path): string
    {
        return $this->origin($this->router->getContext()).'/'.ltrim($path, '/');
    }

    private function origin(RequestContext $context): string
    {
        $scheme = $context->getScheme();
        $port = 'https' === $scheme ? $context->getHttpsPort() : $context->getHttpPort();
        $default = 'https' === $scheme ? 443 : 80;

        return $scheme.'://'.$context->getHost().($port === $default ? '' : ':'.$port);
    }
}
