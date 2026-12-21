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

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// one row per worker, listener gateway and recurring job; only ever written through raw DBAL
// (App\Health\HeartbeatRepository), from the loop of a worker
#[ORM\Entity]
class Heartbeat
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 190)]
        private string $name,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $beatAt,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $busySince = null,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $failedAt = null,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getBeatAt(): \DateTimeImmutable
    {
        return $this->beatAt;
    }

    public function getBusySince(): ?\DateTimeImmutable
    {
        return $this->busySince;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }
}
