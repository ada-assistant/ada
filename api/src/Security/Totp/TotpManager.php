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

use App\Entity\TotpCredential;
use App\Entity\User;
use App\Repository\TotpCredentialRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Component\Clock\ClockInterface;

/**
 * The authenticator app of a user: setting it up, and checking a six-digit code or a recovery code.
 */
final readonly class TotpManager
{
    private const string ISSUER = 'Ada';
    private const int PERIOD = 30;
    private const int RECOVERY_CODES = 10;
    // no 0/o, 1/l/i: a recovery code is read from paper
    private const string RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(
        private TotpCredentialRepository $credentials,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function find(User $user): ?TotpCredential
    {
        return $this->credentials->findOneByOwner($user);
    }

    public function isEnabled(User $user): bool
    {
        return true === $this->find($user)?->isEnabled();
    }

    /**
     * A new secret for the app to scan. Nothing is asked at login until confirmSetup() saw a code from it.
     *
     * @return array{secret: string, uri: string}
     */
    public function beginSetup(User $user): array
    {
        $generated = TOTP::generate($this->clock, 20)->withLabel($user->getUserIdentifier())->withIssuer(self::ISSUER);

        $credential = $this->find($user);
        if (null === $credential) {
            $this->em->persist(new TotpCredential($user, $generated->getSecret()));
        } else {
            $credential->setSecret($generated->getSecret());
        }
        $this->em->flush();

        return ['secret' => $generated->getSecret(), 'uri' => $generated->getProvisioningUri()];
    }

    /**
     * @return list<string>|null the recovery codes, shown once; null when the code is wrong
     */
    public function confirmSetup(User $user, #[\SensitiveParameter] string $code): ?array
    {
        $credential = $this->find($user);
        if (null === $credential || $credential->isEnabled() || null === $step = $this->matchingStep($credential, $code)) {
            return null;
        }

        $credential->setEnabledAt($this->clock->now())->setLastStep($step);

        return $this->issueRecoveryCodes($credential);
    }

    /**
     * @return list<string>|null null when the user has no authenticator app
     */
    public function regenerateRecoveryCodes(User $user): ?array
    {
        $credential = $this->find($user);

        return true === $credential?->isEnabled() ? $this->issueRecoveryCodes($credential) : null;
    }

    public function disable(User $user): void
    {
        if (null !== $credential = $this->find($user)) {
            $this->em->remove($credential);
            $this->em->flush();
        }
    }

    /**
     * Accepts a code of the app, once, or a recovery code, which it consumes. Under a row lock:
     * two requests carrying the same code must not both pass.
     */
    public function verify(User $user, #[\SensitiveParameter] string $code): bool
    {
        return $this->em->wrapInTransaction(function () use ($user, $code): bool {
            $credential = $this->find($user);
            if (null === $credential) {
                return false;
            }
            $this->em->refresh($credential, LockMode::PESSIMISTIC_WRITE);
            if (!$credential->isEnabled()) {
                return false;
            }

            if (null !== $step = $this->matchingStep($credential, $code)) {
                if ($step <= ($credential->getLastStep() ?? 0)) {
                    return false;
                }
                $credential->setLastStep($step);

                return true;
            }

            $hash = hash('sha256', $this->normalizeRecoveryCode($code));
            $remaining = array_values(array_filter($credential->getRecoveryCodes(), static fn (string $known) => !hash_equals($known, $hash)));
            if (\count($remaining) === \count($credential->getRecoveryCodes())) {
                return false;
            }
            $credential->setRecoveryCodes($remaining);

            return true;
        });
    }

    /**
     * The time step the code belongs to, one step of clock drift allowed either way.
     */
    private function matchingStep(TotpCredential $credential, #[\SensitiveParameter] string $code): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (1 !== preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $totp = TOTP::createFromSecret($credential->getSecret(), $this->clock);
        $current = intdiv($this->clock->now()->getTimestamp(), self::PERIOD);
        $match = null;
        // every candidate is compared, so the answer's timing does not say which step matched
        foreach ([$current - 1, $current, $current + 1] as $step) {
            if (hash_equals($totp->at($step * self::PERIOD), $code)) {
                $match ??= $step;
            }
        }

        return $match;
    }

    /**
     * @return list<string>
     */
    private function issueRecoveryCodes(TotpCredential $credential): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; ++$i) {
            $code = '';
            for ($j = 0; $j < 10; ++$j) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, \strlen(self::RECOVERY_ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        // random and long enough that a plain SHA-256 holds, like a device token
        $credential->setRecoveryCodes(array_map(fn (string $code) => hash('sha256', $this->normalizeRecoveryCode($code)), $codes));
        $this->em->flush();

        return $codes;
    }

    private function normalizeRecoveryCode(#[\SensitiveParameter] string $code): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code) ?? '');
    }
}
