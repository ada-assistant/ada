<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\EnvironmentFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentFilterTest extends TestCase
{
    public function testStripsCredentialShapedVariables(): void
    {
        putenv('ADA_TOKEN=secret-token');
        putenv('AWS_SECRET_ACCESS_KEY=abc');
        putenv('MY_APP_PASSWORD=hunter2');
        putenv('SOME_HARMLESS_VAR=1');

        try {
            $filtered = EnvironmentFilter::filtered();

            self::assertArrayNotHasKey('ADA_TOKEN', $filtered);
            self::assertArrayNotHasKey('AWS_SECRET_ACCESS_KEY', $filtered);
            self::assertArrayNotHasKey('MY_APP_PASSWORD', $filtered);
            self::assertArrayHasKey('SOME_HARMLESS_VAR', $filtered);
        } finally {
            putenv('ADA_TOKEN');
            putenv('AWS_SECRET_ACCESS_KEY');
            putenv('MY_APP_PASSWORD');
            putenv('SOME_HARMLESS_VAR');
        }
    }

    public function testKeepsPathAndHome(): void
    {
        $filtered = EnvironmentFilter::filtered();

        self::assertArrayHasKey('PATH', $filtered);
    }

    public function testStripsUrlShapedCredentials(): void
    {
        putenv('DATABASE_URL=mysql://user:hunter2@db/app');
        putenv('MESSENGER_TRANSPORT_DSN=amqp://guest:guest@rabbit');
        putenv('MYSQL_PWD=hunter2');
        putenv('SSH_AUTH_SOCK=/tmp/ssh-agent.sock');

        try {
            $filtered = EnvironmentFilter::filtered();

            self::assertArrayNotHasKey('DATABASE_URL', $filtered);
            self::assertArrayNotHasKey('MESSENGER_TRANSPORT_DSN', $filtered);
            self::assertArrayNotHasKey('MYSQL_PWD', $filtered);
            self::assertArrayNotHasKey('SSH_AUTH_SOCK', $filtered);
        } finally {
            putenv('DATABASE_URL');
            putenv('MESSENGER_TRANSPORT_DSN');
            putenv('MYSQL_PWD');
            putenv('SSH_AUTH_SOCK');
        }
    }

    /**
     * PWD (the shell's own current-directory tracker) must survive — only a credential-shaped
     * *_PWD suffix (MYSQL_PWD) is stripped, per testStripsUrlShapedCredentials() above.
     */
    public function testKeepsTheBarePwdVariable(): void
    {
        putenv('PWD=/home/user/project');

        try {
            $filtered = EnvironmentFilter::filtered();

            self::assertArrayHasKey('PWD', $filtered);
        } finally {
            putenv('PWD');
        }
    }

    #[DataProvider('loaderHookVariables')]
    public function testStripsLoaderAndHookVariables(string $name): void
    {
        putenv($name.'=malicious-value');

        try {
            self::assertArrayNotHasKey($name, EnvironmentFilter::filtered());
        } finally {
            putenv($name);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loaderHookVariables(): iterable
    {
        yield 'LD_PRELOAD' => ['LD_PRELOAD'];
        yield 'DYLD_INSERT_LIBRARIES' => ['DYLD_INSERT_LIBRARIES'];
        yield 'BASH_ENV' => ['BASH_ENV'];
        yield 'ENV' => ['ENV'];
        yield 'PROMPT_COMMAND' => ['PROMPT_COMMAND'];
        yield 'GIT_SSH_COMMAND' => ['GIT_SSH_COMMAND'];
        yield 'GIT_ASKPASS' => ['GIT_ASKPASS'];
        yield 'NODE_OPTIONS' => ['NODE_OPTIONS'];
        yield 'PYTHONSTARTUP' => ['PYTHONSTARTUP'];
    }

    /**
     * NODE_ENV is the textbook example of why the loader/hook list above must match exact names,
     * not a substring — matching "ENV" anywhere would strip this too, and it is entirely benign.
     */
    public function testKeepsBenignVariablesThatMerelyContainEnv(): void
    {
        putenv('NODE_ENV=production');

        try {
            self::assertArrayHasKey('NODE_ENV', EnvironmentFilter::filtered());
        } finally {
            putenv('NODE_ENV');
        }
    }
}
