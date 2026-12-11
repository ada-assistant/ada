<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\PolicyConfig;
use Ada\Cli\Policy\PolicyException;
use PHPUnit\Framework\TestCase;

final class PolicyConfigTest extends TestCase
{
    public function testMissingFileYieldsEmptyDefaults(): void
    {
        $config = PolicyConfig::load(sys_get_temp_dir().'/ada-cli-no-such-policy.json');

        self::assertSame([], $config->denyPaths);
        self::assertSame([], $config->denyCommands);
        self::assertSame([], $config->allowCommands);
    }

    public function testLoadsExtraRules(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-policy-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, json_encode([
            'deny' => ['*.secret'],
            'deny_commands' => ['terraform destroy'],
            'allow_commands' => ['git '],
        ], \JSON_THROW_ON_ERROR));

        try {
            $config = PolicyConfig::load($path);

            self::assertSame(['*.secret'], $config->denyPaths);
            self::assertSame(['terraform destroy'], $config->denyCommands);
            self::assertSame(['git '], $config->allowCommands);
        } finally {
            unlink($path);
        }
    }

    public function testMalformedJsonIsAnErrorNotSilentlyIgnored(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-policy-bad-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, '{not json');

        try {
            $this->expectException(PolicyException::class);
            $this->expectExceptionMessage('is not a valid JSON object');

            PolicyConfig::load($path);
        } finally {
            unlink($path);
        }
    }

    public function testAJsonScalarIsAnErrorToo(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-policy-scalar-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, '"allow everything"');

        try {
            $this->expectException(PolicyException::class);

            PolicyConfig::load($path);
        } finally {
            unlink($path);
        }
    }
}
