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

namespace App\Security;

use App\Api\Problem\ApiProblemResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;

/**
 * The `main` firewall has several authenticators (json login, passkeys), so it needs
 * an explicit entry point: a JSON client gets a 401 it can act on, a browser navigation to a
 * server-side route is sent to the SPA's login page, which brings them back.
 *
 * A route asking for IS_AUTHENTICATED_VERY_RECENTLY ends here too when the last sign-in is too
 * old: the SPA asks for the password or a passkey again on `reauth_required`.
 */
final readonly class WebEntryPoint implements AuthenticationEntryPointInterface, ReAuthenticationEntryPointInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (str_starts_with($request->getPathInfo(), '/api/')) {
            return ApiProblemResponse::create(Response::HTTP_UNAUTHORIZED, 'unauthenticated');
        }

        return new RedirectResponse('/login?'.http_build_query(['redirect' => $request->getRequestUri()]));
    }

    public function startReAuthentication(Request $request, TokenInterface $token): Response
    {
        return ApiProblemResponse::create(Response::HTTP_FORBIDDEN, FreshAuthentication::PROBLEM_CODE);
    }
}
