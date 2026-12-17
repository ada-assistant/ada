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

namespace App\Tests\Channel;

use App\Channel\ApprovalButtonToken;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ApprovalButtonTokenTest extends TestCase
{
    public function testAnIssuedValueReadsBackAsItsDecision(): void
    {
        $tokens = new ApprovalButtonToken('s3cret');

        self::assertSame(['approvalId' => 42, 'allow' => true], $tokens->read($tokens->issue(42, true)));
        self::assertSame(['approvalId' => 42, 'allow' => false], $tokens->read($tokens->issue(42, false)));
    }

    // Telegram's callback_data holds 64 bytes, the smallest of the platforms
    public function testItFitsTheSmallestButtonEvenForTheLargestId(): void
    {
        self::assertLessThanOrEqual(64, \strlen(new ApprovalButtonToken('s3cret')->issue(\PHP_INT_MAX, false)));
    }

    public function testAValueSignedWithAnotherSecretNamesNothing(): void
    {
        self::assertNull(new ApprovalButtonToken('other')->read(new ApprovalButtonToken('s3cret')->issue(42, true)));
    }

    public function testADenialCannotBeTurnedIntoAnApproval(): void
    {
        $tokens = new ApprovalButtonToken('s3cret');

        self::assertNull($tokens->read(str_replace(':n:', ':y:', $tokens->issue(42, false))));
        self::assertNull($tokens->read(str_replace('a:42:', 'a:43:', $tokens->issue(42, true))));
    }

    #[TestWith([''])]
    #[TestWith(['a:42:y'])]
    #[TestWith(['a:42:y:zzzzzzzzzzzzzzzz'])]
    #[TestWith(["a:42:y:0123456789abcdef\n"])]
    #[TestWith(['b:42:y:0123456789abcdef'])]
    public function testAnythingElseNamesNothing(string $data): void
    {
        self::assertNull(new ApprovalButtonToken('s3cret')->read($data));
    }
}
