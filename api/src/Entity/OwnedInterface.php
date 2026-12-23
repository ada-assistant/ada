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

/**
 * What OwnerVoter decides on: implementing it is what makes an entity reachable through `OWNER`.
 */
interface OwnedInterface
{
    public function getOwner(): ?User;
}
