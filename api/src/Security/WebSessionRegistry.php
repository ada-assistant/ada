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

use App\Entity\User;
use App\Entity\WebSession;
use App\Enum\WebSessionMethod;
use App\Repository\WebSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\RememberMe\TokenProviderInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * The signed-in browsers of a user: opens a row at login, finds the one a request belongs to and
 * closes them. Closing a row also deletes the browser's remember-me series, or its cookie would
 * sign it back in.
 */
final readonly class WebSessionRegistry
{
    private const string SESSION_KEY = '_web_session';
    private const string REMEMBER_ME_COOKIE = 'REMEMBERME';
    // the remember_me lifetime of security.yaml
    private const int REMEMBERED_SECONDS = 604800;

    public function __construct(
        private WebSessionRepository $sessions,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        #[Autowire(service: 'security.remember_me.doctrine_token_provider.main')]
        private TokenProviderInterface $rememberMeTokens,
    ) {
    }

    public function open(Request $request, User $owner, WebSessionMethod $method): WebSession
    {
        $now = $this->clock->now();
        $series = $this->rememberMeSeries($request);

        // the same browser signing in again (a re-authentication, a remember-me return) replaces its row
        $previous = $this->current($request);
        $replaced = array_filter(
            $this->sessions->findByOwner($owner),
            static fn (WebSession $session) => $session === $previous || (null !== $series && $series === $session->getRememberMeSeries()),
        );
        foreach ($replaced as $session) {
            // a series this browser no longer carries would otherwise outlive every row that names it
            if (null !== $session->getRememberMeSeries() && $series !== $session->getRememberMeSeries()) {
                $this->rememberMeTokens->deleteTokenBySeries($session->getRememberMeSeries());
            }
        }
        $this->sessions->deleteByIds(array_values(array_map(static fn (WebSession $session) => (int) $session->getId(), $replaced)));
        $this->sessions->purgeDead($owner, $this->idleSince(), $now->modify(\sprintf('-%d seconds', self::REMEMBERED_SECONDS)));

        $key = bin2hex(random_bytes(32));
        $request->getSession()->set(self::SESSION_KEY, $key);

        $ip = $request->getClientIp();
        $session = new WebSession($owner, hash('sha256', $key), $method, $now)
            ->setUserAgent($request->headers->get('User-Agent'))
            // a /24 or a /48: enough to recognise a place, not a person
            ->setIp(null === $ip ? null : IpUtils::anonymize($ip, 1, 10))
            ->setRememberMeSeries($series);

        $this->em->persist($session);
        // flushes this row alone: a login request has nothing else to write
        $this->em->flush();

        return $session;
    }

    public function current(Request $request): ?WebSession
    {
        if (!$request->hasSession()) {
            return null;
        }

        $key = $request->getSession()->get(self::SESSION_KEY);

        return \is_string($key) ? $this->sessions->findOneByKeyHash(hash('sha256', $key)) : null;
    }

    public function isTracked(Request $request): bool
    {
        return $request->hasSession() && $request->getSession()->has(self::SESSION_KEY);
    }

    public function touch(WebSession $session): void
    {
        $now = $this->clock->now();
        if ($session->getLastSeenAt() < $now->modify('-5 minutes')) {
            $this->sessions->touch($session, $now);
        }
    }

    /**
     * @return list<WebSession>
     */
    public function liveFor(User $owner): array
    {
        return $this->sessions->findLiveByOwner($owner, $this->idleSince());
    }

    public function close(WebSession $session): void
    {
        $this->closeAll([$session]);
    }

    public function closeOthers(User $owner, ?WebSession $current): void
    {
        $this->closeAll(array_filter($this->sessions->findByOwner($owner), static fn (WebSession $session) => $session !== $current));
    }

    public function closeEvery(User $owner): void
    {
        $this->closeAll($this->sessions->findByOwner($owner));
    }

    /**
     * @param iterable<WebSession> $sessions
     */
    private function closeAll(iterable $sessions): void
    {
        $ids = [];
        foreach ($sessions as $session) {
            $ids[] = (int) $session->getId();
            if (null !== $series = $session->getRememberMeSeries()) {
                $this->rememberMeTokens->deleteTokenBySeries($series);
            }
        }

        $this->sessions->deleteByIds($ids);
    }

    private function idleSince(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d seconds', (int) \ini_get('session.gc_maxlifetime')));
    }

    /**
     * The cookie this response is about to set, else the one the browser sent.
     */
    private function rememberMeSeries(Request $request): ?string
    {
        $pending = $request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $raw = null !== $pending ? $pending->getValue() : $request->cookies->get(self::REMEMBER_ME_COOKIE);
        if (!\is_string($raw) || '' === $raw) {
            return null;
        }

        try {
            return explode(':', RememberMeDetails::fromRawCookie($raw)->getValue(), 2)[0];
        } catch (AuthenticationException) {
            return null;
        }
    }
}
