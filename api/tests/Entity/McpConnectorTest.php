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

namespace App\Tests\Entity;

use App\Entity\McpConnector;
use App\Enum\McpAuthMode;
use App\Enum\PolicyDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpConnectorTest extends TestCase
{
    /**
     * @return array{name: string, title: null, description: null, input_schema: array<string, mixed>, read_only: ?bool}
     */
    private function tool(string $name, ?bool $readOnly): array
    {
        return ['name' => $name, 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => $readOnly];
    }

    /**
     * @return iterable<string, array{?bool, PolicyDecision}>
     */
    public static function defaultCases(): iterable
    {
        yield 'read-only hint' => [true, PolicyDecision::ALLOW];
        yield 'write hint' => [false, PolicyDecision::ASK_USER];
        yield 'no hint is never trusted as read-only' => [null, PolicyDecision::ASK_USER];
    }

    #[DataProvider('defaultCases')]
    public function testAToolWithNoChoiceFollowsTheDefaultOfItsGroup(?bool $readOnly, PolicyDecision $expected): void
    {
        self::assertSame($expected, (new McpConnector())->approvalFor($this->tool('t', $readOnly)));
    }

    public function testAnExplicitChoiceBeatsTheGroupDefault(): void
    {
        $connector = (new McpConnector())
            ->setReadOnlyDefault(PolicyDecision::ALLOW)
            ->setToolPermissions(['read' => PolicyDecision::DENY, 'write' => PolicyDecision::ALLOW]);

        self::assertSame(PolicyDecision::DENY, $connector->approvalFor($this->tool('read', true)));
        self::assertSame(PolicyDecision::ALLOW, $connector->approvalFor($this->tool('write', false)));
        self::assertSame(PolicyDecision::ALLOW, $connector->approvalFor($this->tool('other', true)));
    }

    public function testHeadersRoundTripAndAnEmptySetIsNull(): void
    {
        $connector = (new McpConnector())->setHeaders(['X-Api-Key' => 'k']);
        self::assertSame(['X-Api-Key' => 'k'], $connector->getHeaders());

        self::assertSame([], $connector->setHeaders([])->getHeaders());
    }

    public function testAnOauthNowConnectorIsUsableOnlyOnceSignedIn(): void
    {
        $connector = (new McpConnector())->setAuthMode(McpAuthMode::OAUTH_NOW)->setToolsSnapshot([]);
        self::assertFalse($connector->isUsable());

        $connector->setTokens('a', null, null);
        self::assertTrue($connector->isUsable());
    }

    public function testAConnectorWithNoDiscoveryIsNotUsable(): void
    {
        self::assertFalse((new McpConnector())->setAuthMode(McpAuthMode::NONE)->isUsable());
        self::assertTrue((new McpConnector())->setAuthMode(McpAuthMode::NONE)->setToolsSnapshot([])->isUsable());
    }

    public function testTheHostIsTheOnlyPartOfTheUrlExposed(): void
    {
        self::assertSame('mcp.example.test', (new McpConnector())->setUrl('https://mcp.example.test/mcp?key=secret')->getUrlHost());
    }
}
