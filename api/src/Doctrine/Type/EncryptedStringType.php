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

namespace App\Doctrine\Type;

use App\Security\SecretCipher;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TextType;

/**
 * A TEXT column transparently encrypted at rest via {@see SecretCipher}. Doctrine
 * instantiates DBAL types outside the container, so the cipher is set once at boot via
 * {@see self::setCipher()} (Kernel::boot()), not injected.
 */
final class EncryptedStringType extends TextType
{
    public const string NAME = 'encrypted_string';

    private static ?SecretCipher $cipher = null;

    public static function setCipher(SecretCipher $cipher): void
    {
        self::$cipher = $cipher;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value || '' === $value) {
            return $value;
        }

        return self::cipher()->encrypt((string) $value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $value = parent::convertToPHPValue($value, $platform);

        if (null === $value || '' === $value) {
            return $value;
        }

        return self::cipher()->decrypt((string) $value);
    }

    private static function cipher(): SecretCipher
    {
        if (null === self::$cipher) {
            throw new \LogicException('The EncryptedStringType cipher has not been initialized. It must be set in Kernel::boot().');
        }

        return self::$cipher;
    }
}
