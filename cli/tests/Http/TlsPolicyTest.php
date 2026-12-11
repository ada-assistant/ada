<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Http;

use Ada\Cli\Http\TlsPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class TlsPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('ADA_TLS_INSECURE');
    }

    public function testDefaultsToSecureWhenTheEnvVarIsUnset(): void
    {
        $output = new BufferedOutput();

        self::assertFalse(TlsPolicy::resolve(new SymfonyStyle(new ArrayInput([]), $output)));
        self::assertSame('', $output->fetch());
    }

    public function testInsecureWhenTheEnvVarIsTruthyAndWarns(): void
    {
        putenv('ADA_TLS_INSECURE=1');
        $output = new BufferedOutput();

        self::assertTrue(TlsPolicy::resolve(new SymfonyStyle(new ArrayInput([]), $output)));
        self::assertStringContainsString('ADA_TLS_INSECURE', $output->fetch());
    }

    public function testFalsyValuesStaySecure(): void
    {
        putenv('ADA_TLS_INSECURE=0');
        $output = new BufferedOutput();

        self::assertFalse(TlsPolicy::resolve(new SymfonyStyle(new ArrayInput([]), $output)));
        self::assertSame('', $output->fetch());
    }
}
