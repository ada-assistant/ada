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

use App\Repository\ChatDeliveryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// one row per chat job a worker took: the primary key is what makes the claim atomic between
// workers (see ChatDeliveryRepository::claim()); rows are only ever written through raw DBAL
#[ORM\Entity(repositoryClass: ChatDeliveryRepository::class)]
class ChatDelivery
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $deliveryId = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $claimedAt;

    public function __construct()
    {
        $this->claimedAt = new \DateTimeImmutable();
    }

    public function getDeliveryId(): string
    {
        return $this->deliveryId;
    }

    public function getClaimedAt(): \DateTimeImmutable
    {
        return $this->claimedAt;
    }
}
