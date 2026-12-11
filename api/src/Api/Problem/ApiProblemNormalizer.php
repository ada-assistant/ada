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

namespace App\Api\Problem;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\ProblemNormalizer;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Adds the stable `code` extension to the framework's RFC 7807 body. A subclass rather than a
 * decorator: the parent needs the serializer to render `violations[]`, which the serializer only
 * injects into the normalizers it holds itself. It outranks the stock one (-890) for FlattenException.
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => -880])]
final class ApiProblemNormalizer extends ProblemNormalizer
{
    public function __construct(
        #[Autowire('%kernel.debug%')]
        bool $debug,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($debug, [], $translator);
    }

    /**
     * @return array<string, mixed>
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): array
    {
        $data = parent::normalize($object, $format, $context);
        $exception = $context['exception'] ?? null;

        if ($exception instanceof ApiProblemException) {
            $data['code'] = $exception->problemCode;
            if ('' !== $exception->getMessage()) {
                $data['detail'] = $exception->getMessage();
            }

            return $data;
        }

        $data['code'] = ProblemCode::forStatus((int) $data[self::STATUS]);

        return $data;
    }
}
