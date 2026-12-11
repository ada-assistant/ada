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

namespace App\Security\Totp;

use App\Entity\User;
use App\Security\JsonLoginSuccessHandler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\AuthenticationMethodBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The second step of a password login: `POST /api/web/login/totp {code}` in the session
 * TotpChallengeListener left waiting. The code is the passport's credential, so a wrong one counts
 * for `login_throttling` like a wrong password.
 */
final class TotpLoginAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    public const string PATH = '/api/web/login/totp';

    public function __construct(
        private readonly TotpChallenge $challenge,
        private readonly TotpManager $totp,
        private readonly JsonLoginSuccessHandler $successHandler,
        private readonly TranslatorInterface $translator,
        // across addresses: the per-address count is login_throttling's
        #[Autowire(service: 'limiter.web_totp')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && self::PATH === $request->getPathInfo();
    }

    public function authenticate(Request $request): Passport
    {
        $data = json_decode($request->getContent(), true);
        $code = \is_array($data) ? ($data['code'] ?? null) : null;
        if (!\is_string($code) || '' === trim($code) || \strlen($code) > 32) {
            throw new BadCredentialsException();
        }

        $user = $this->challenge->attempt($request);
        if (null === $user) {
            throw new CustomUserMessageAuthenticationException('login.totp.expired');
        }
        if (!$this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            throw new CustomUserMessageAuthenticationException('login.totp.too_many_attempts');
        }

        return new Passport(
            new UserBadge($user->getUserIdentifier(), static fn () => $user),
            new CustomCredentials(fn (mixed $code, UserInterface $user): bool => \is_string($code) && $user instanceof User && $this->totp->verify($user, $code), $code),
            [new RememberMeBadge($data), new AuthenticationMethodBadge(AuthenticationMethod::ONE_TIME_PASSWORD)],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $this->challenge->clear($request);

        return $this->successHandler->onAuthenticationSuccess($request, $token);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $message = match (true) {
            $exception instanceof CustomUserMessageAuthenticationException => $this->translator->trans($exception->getMessageKey()),
            $exception instanceof BadCredentialsException => $this->translator->trans('login.totp.invalid'),
            default => $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security'),
        };

        // the shape of a json_login failure, which the SPA already reads
        return new JsonResponse(['error' => $message], Response::HTTP_UNAUTHORIZED);
    }

    public function isInteractive(): bool
    {
        return true;
    }
}
