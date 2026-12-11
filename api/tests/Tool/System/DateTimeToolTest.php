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

namespace App\Tests\Tool\System;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tool\System\SystemDateTimeTool;
use PHPUnit\Framework\TestCase;

final class DateTimeToolTest extends TestCase
{
    private SystemDateTimeTool $tool;

    protected function setUp(): void
    {
        $this->tool = new SystemDateTimeTool(new ConversationContext());
    }

    public function testInvokeDefaultFormatReturnsFullStructure(): void
    {
        $result = ($this->tool)();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertArrayHasKey('iso8601', $data);
        $this->assertArrayHasKey('timestamp', $data);
        $this->assertArrayHasKey('human', $data);
        $this->assertArrayHasKey('timezone', $data);
        $this->assertArrayHasKey('utc_offset', $data);
    }

    public function testInvokeDefaultTimezoneIsUtc(): void
    {
        $result = ($this->tool)();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertSame('UTC', $data['timezone']);
        $this->assertSame('+00:00', $data['utc_offset']);
    }

    private function toolFor(?string $ownerTimezone): SystemDateTimeTool
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner((new User())->setTimezone($ownerTimezone)));

        return new SystemDateTimeTool($context);
    }

    public function testOmittedTimezoneDefaultsToTheOwnerTimezone(): void
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->toolFor('Asia/Tokyo')(), true);

        $this->assertSame('Asia/Tokyo', $data['timezone']);
        $this->assertSame('+09:00', $data['utc_offset']);
    }

    public function testOwnerWithoutTimezoneFallsBackToUtc(): void
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->toolFor(null)(), true);

        $this->assertSame('UTC', $data['timezone']);
    }

    public function testExplicitTimezoneWinsOverTheOwnerTimezone(): void
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->toolFor('Asia/Tokyo')(timezone: 'America/New_York'), true);

        $this->assertSame('America/New_York', $data['timezone']);
    }

    public function testInvokeFullFormatReturnsIso8601(): void
    {
        $result = ($this->tool)(format: 'full');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertIsString($data['iso8601']);
        // ISO 8601 / ATOM format: 2025-01-01T00:00:00+00:00
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+\d{2}:\d{2}$/', (string) $data['iso8601']);
    }

    public function testInvokeFullFormatReturnsTimestampAsInt(): void
    {
        $result = ($this->tool)(format: 'full');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertIsInt($data['timestamp']);
        $this->assertGreaterThan(0, $data['timestamp']);
    }

    public function testInvokeDateFormatReturnsOnlyDateAndTimezone(): void
    {
        $result = ($this->tool)(format: 'date');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertArrayHasKey('date', $data);
        $this->assertArrayHasKey('timezone', $data);
        $this->assertArrayNotHasKey('time', $data);
        $this->assertArrayNotHasKey('timestamp', $data);
        $this->assertArrayNotHasKey('iso8601', $data);
    }

    public function testInvokeDateFormatReturnsCorrectDateFormat(): void
    {
        $result = ($this->tool)(format: 'date');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $data['date']);
    }

    public function testInvokeTimeFormatReturnsOnlyTimeAndTimezone(): void
    {
        $result = ($this->tool)(format: 'time');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertArrayHasKey('time', $data);
        $this->assertArrayHasKey('timezone', $data);
        $this->assertArrayNotHasKey('date', $data);
        $this->assertArrayNotHasKey('timestamp', $data);
    }

    public function testInvokeTimeFormatReturnsCorrectTimeFormat(): void
    {
        $result = ($this->tool)(format: 'time');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', (string) $data['time']);
    }

    public function testInvokeTimestampFormatReturnsOnlyTimestamp(): void
    {
        $result = ($this->tool)(format: 'timestamp');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertArrayHasKey('timestamp', $data);
        $this->assertSame('UTC', $data['timezone']);
        $this->assertArrayNotHasKey('date', $data);
        $this->assertArrayNotHasKey('time', $data);
        $this->assertIsInt($data['timestamp']);
    }

    public function testInvokeWithValidTimezone(): void
    {
        $result = ($this->tool)(timezone: 'Europe/Paris', format: 'full');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertSame('Europe/Paris', $data['timezone']);
        // Paris is UTC+1 or UTC+2 (depending on DST)
        $this->assertMatchesRegularExpression('/^\+0[12]:00$/', (string) $data['utc_offset']);
    }

    public function testInvokeWithInvalidTimezoneFallsBackToUtc(): void
    {
        $result = ($this->tool)(timezone: 'Invalid/Timezone', format: 'full');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertSame('UTC', $data['timezone']);
        $this->assertSame('+00:00', $data['utc_offset']);
    }

    public function testInvokeReturnsValidJson(): void
    {
        $result = ($this->tool)();

        $this->assertJson($result);
    }

    public function testInvokeTimestampIsApproximatelyNow(): void
    {
        $before = time();
        $result = ($this->tool)(format: 'timestamp');
        $after = time();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertGreaterThanOrEqual($before, (int) $data['timestamp']);
        $this->assertLessThanOrEqual($after, (int) $data['timestamp']);
    }
}
