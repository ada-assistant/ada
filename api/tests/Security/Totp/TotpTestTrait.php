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

namespace App\Tests\Security\Totp;

use App\Entity\User;
use App\Security\Totp\TotpManager;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Component\Clock\Clock;

/**
 * For a class that also uses ClockSensitiveTrait: a code is good once, so time has to move.
 */
trait TotpTestTrait
{
    /**
     * Sets up and enables an authenticator app, then moves to the next time step: the code that
     * enabled it is spent.
     *
     * @return array{secret: string, recovery_codes: list<string>}
     */
    private function enableTotp(User $user): array
    {
        self::mockTime();
        $totp = self::getContainer()->get(TotpManager::class);
        // the kernel, and its entity manager, are new after each request
        $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId());
        self::assertNotNull($user);
        $secret = $totp->beginSetup($user)['secret'];
        $codes = $totp->confirmSetup($user, $this->totpCode($secret));
        self::assertNotNull($codes);
        self::mockTime('+30 seconds');

        return ['secret' => $secret, 'recovery_codes' => $codes];
    }

    private function totpCode(string $secret, int $stepsFromNow = 0): string
    {
        return TOTP::createFromSecret($secret, Clock::get())->at(Clock::get()->now()->getTimestamp() + 30 * $stepsFromNow);
    }
}
