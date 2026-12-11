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

namespace App\Http;

final class ResponseTooLargeException extends \RuntimeException
{
    public function __construct(int $maxBytes)
    {
        parent::__construct(\sprintf('The response is larger than %d MB.', intdiv($maxBytes, 1024 * 1024)));
    }
}
