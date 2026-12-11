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

namespace App\Tests\Api\Problem;

use App\Api\Problem\ApiProblemException;
use App\Api\Problem\ProblemCode;
use App\Api\ViolationFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\SerializerInterface;

final class ApiProblemNormalizerTest extends KernelTestCase
{
    public function testAnApiProblemExceptionCarriesItsCodeAndDetail(): void
    {
        $exception = new ApiProblemException(409, 'read_only', 'This conversation is read-only.');

        $data = $this->normalize($exception);

        self::assertSame(409, $data['status']);
        self::assertSame('read_only', $data['code']);
        self::assertSame('This conversation is read-only.', $data['detail']);
    }

    public function testAnApiProblemExceptionWithoutDetailKeepsTheFrameworkOne(): void
    {
        $data = $this->normalize(new ApiProblemException(429, 'too_many_requests'));

        self::assertSame('too_many_requests', $data['code']);
        self::assertNotSame('', $data['detail']);
    }

    public function testAPlainHttpExceptionGetsTheCodeOfItsStatus(): void
    {
        $data = $this->normalize(new NotFoundHttpException());

        self::assertSame(404, $data['status']);
        self::assertSame('not_found', $data['code']);
    }

    public function testAValidationFailureKeepsItsViolationsAndGetsACode(): void
    {
        self::bootKernel();
        $exception = self::getContainer()->get(ViolationFactory::class)->unprocessable('email', 'This value is not valid.');

        $data = $this->normalize($exception);

        self::assertSame(422, $data['status']);
        self::assertSame('validation_failed', $data['code']);
        self::assertSame('email', $data['violations'][0]['propertyPath']);
    }

    #[DataProvider('statuses')]
    public function testEveryStatusHasACode(int $status, string $code): void
    {
        self::assertSame($code, ProblemCode::forStatus($status));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function statuses(): iterable
    {
        yield '400' => [400, 'bad_request'];
        yield '401' => [401, 'unauthenticated'];
        yield '403' => [403, 'forbidden'];
        yield '404' => [404, 'not_found'];
        yield '405' => [405, 'method_not_allowed'];
        yield '409' => [409, 'conflict'];
        yield '413' => [413, 'payload_too_large'];
        yield '415' => [415, 'unsupported_media_type'];
        yield '422' => [422, 'validation_failed'];
        yield '429' => [429, 'too_many_requests'];
        yield '500' => [500, 'server_error'];
        yield '503' => [503, 'server_error'];
        yield '418' => [418, 'error'];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(\Throwable $exception): array
    {
        self::bootKernel();
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $flat = FlattenException::createFromThrowable($exception);

        /* @var array<string, mixed> */
        return $serializer->normalize($flat, 'json', ['exception' => $exception, 'debug' => false]);
    }
}
