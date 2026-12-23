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

namespace App\User;

/**
 * What UserAdministration::update() changes: null leaves a field as it is, an empty name clears it.
 */
final readonly class UserChanges
{
    public function __construct(
        public ?string $email = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?int $inputQuota = null,
        public ?int $outputQuota = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return null === $this->email && null === $this->firstName && null === $this->lastName && null === $this->inputQuota && null === $this->outputQuota;
    }
}
