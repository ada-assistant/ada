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

namespace App\Security\Sso;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * What the person was doing when they left for the provider: where to land afterwards, whether to remember the
 * session, whether it is a re-authentication, or the account they are attaching the identity to. It lives in the
 * session, read once by the callback.
 */
final readonly class SsoLoginIntent
{
    public const string PROFILE_SECURITY = '/profile/security';

    private const string KEY = '_sso.intent';

    public function __construct(
        public string $provider,
        public ?string $redirect = null,
        public bool $remember = false,
        public bool $reauth = false,
        // the signed-in account that asked to attach the identity, from its profile
        public ?int $linkUserId = null,
    ) {
    }

    public function store(SessionInterface $session): void
    {
        $session->set(self::KEY, ['provider' => $this->provider, 'redirect' => $this->redirect, 'remember' => $this->remember, 'reauth' => $this->reauth, 'link' => $this->linkUserId]);
    }

    /** single use: whatever the outcome, the callback cannot be replayed with the same intent */
    public static function pull(SessionInterface $session): ?self
    {
        $data = $session->remove(self::KEY);
        if (!\is_array($data) || !\is_string($data['provider'] ?? null)) {
            return null;
        }

        return new self($data['provider'], self::safeRedirect($data['redirect'] ?? null), true === ($data['remember'] ?? null), true === ($data['reauth'] ?? null), \is_int($data['link'] ?? null) ? $data['link'] : null);
    }

    /**
     * Only a path of the SPA: the value comes from a query string, so a link must not be able to send the
     * person to another site once they have signed in (same rule as `lib/redirect.ts`).
     */
    public static function safeRedirect(mixed $value): ?string
    {
        if (!\is_string($value) || '' === $value || '/' !== $value[0] || str_starts_with($value, '//') || str_contains($value, '\\') || 1 === preg_match('/[\x00-\x1f\x7f]/', $value)) {
            return null;
        }

        return $value;
    }

    /**
     * Where a failure lands: the login page, with the reason and what the person was doing, or the profile
     * when they were attaching an identity to their account.
     */
    public static function failureUrl(string $code, ?self $intent): string
    {
        $query = ['sso_error' => \in_array($code, SsoException::CODES, true) ? $code : SsoException::FAILED];
        if (null !== $intent?->linkUserId) {
            return self::PROFILE_SECURITY.'?'.http_build_query($query);
        }
        if (null !== $intent?->redirect) {
            $query['redirect'] = $intent->redirect;
        }
        if (true === $intent?->reauth) {
            $query['reauth'] = '1';
        }

        return '/login?'.http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
    }
}
