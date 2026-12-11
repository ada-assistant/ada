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

use App\Factory\UserFactory;
use App\Security\Totp\TotpManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TotpManagerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use TotpTestTrait;

    public function testNothingIsAskedBeforeTheAppProvedItHoldsTheSecret(): void
    {
        $user = UserFactory::createOne();
        self::mockTime();
        $setup = $this->totp()->beginSetup($user);

        self::assertStringStartsWith('otpauth://totp/Ada%3A', $setup['uri']);
        self::assertStringContainsString('issuer=Ada', $setup['uri']);
        self::assertStringContainsString('secret='.$setup['secret'], $setup['uri']);
        self::assertFalse($this->totp()->isEnabled($user));
        self::assertFalse($this->totp()->verify($user, $this->totpCode($setup['secret'])));
        self::assertNull($this->totp()->confirmSetup($user, '000000'));

        self::assertCount(10, $this->totp()->confirmSetup($user, $this->totpCode($setup['secret'])) ?? []);
        self::assertTrue($this->totp()->isEnabled($user));
    }

    public function testACodeIsAcceptedOnceAndOneStepOfDriftIsAllowed(): void
    {
        $user = UserFactory::createOne();
        $secret = $this->enableTotp($user)['secret'];
        self::mockTime('+5 minutes');

        self::assertFalse($this->totp()->verify($user, $this->totpCode($secret, -2)));
        self::assertFalse($this->totp()->verify($user, $this->totpCode($secret, 2)));
        self::assertFalse($this->totp()->verify($user, 'not-a-code'));

        self::assertTrue($this->totp()->verify($user, $this->totpCode($secret, -1)));
        self::assertFalse($this->totp()->verify($user, $this->totpCode($secret, -1)), 'a code is good once');
        self::assertTrue($this->totp()->verify($user, ' '.substr($this->totpCode($secret), 0, 3).' '.substr($this->totpCode($secret), 3)), 'typed with a space, as the app shows it');
        self::assertFalse($this->totp()->verify($user, $this->totpCode($secret, -1)), 'an older step than the last accepted one');
        self::assertTrue($this->totp()->verify($user, $this->totpCode($secret, 1)));
    }

    public function testTheCodeThatEnabledTheAppCannotSignIn(): void
    {
        $user = UserFactory::createOne();
        self::mockTime();
        $secret = $this->totp()->beginSetup($user)['secret'];
        $code = $this->totpCode($secret);
        $this->totp()->confirmSetup($user, $code);

        self::assertFalse($this->totp()->verify($user, $code));
    }

    public function testARecoveryCodeIsConsumed(): void
    {
        $user = UserFactory::createOne();
        $codes = $this->enableTotp($user)['recovery_codes'];

        self::assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $codes[0]);
        self::assertTrue($this->totp()->verify($user, strtoupper(str_replace('-', ' ', $codes[0]))), 'typed from paper');
        self::assertFalse($this->totp()->verify($user, $codes[0]));
        self::assertTrue($this->totp()->verify($user, $codes[1]));
        self::assertCount(8, $this->totp()->find($user)?->getRecoveryCodes() ?? []);
    }

    public function testNewRecoveryCodesReplaceTheOldOnes(): void
    {
        $user = UserFactory::createOne();
        $old = $this->enableTotp($user)['recovery_codes'];

        $new = $this->totp()->regenerateRecoveryCodes($user);

        self::assertCount(10, $new ?? []);
        self::assertFalse($this->totp()->verify($user, $old[0]));
        self::assertTrue($this->totp()->verify($user, $new[0]));
        self::assertNull($this->totp()->regenerateRecoveryCodes(UserFactory::createOne()));
    }

    public function testOnlyHashesOfTheRecoveryCodesAndACipheredSecretAreStored(): void
    {
        $user = UserFactory::createOne();
        $enabled = $this->enableTotp($user);

        $row = self::getContainer()->get('doctrine.dbal.default_connection')->fetchAssociative('SELECT secret, recovery_codes FROM totp_credential');

        self::assertStringNotContainsString($enabled['secret'], $row['secret']);
        foreach ($enabled['recovery_codes'] as $code) {
            self::assertStringNotContainsString($code, $row['recovery_codes']);
        }
    }

    public function testDisablingForgetsEverything(): void
    {
        $user = UserFactory::createOne();
        $secret = $this->enableTotp($user)['secret'];

        $this->totp()->disable($user);

        self::assertFalse($this->totp()->isEnabled($user));
        self::assertFalse($this->totp()->verify($user, $this->totpCode($secret)));
    }

    private function totp(): TotpManager
    {
        return self::getContainer()->get(TotpManager::class);
    }
}
