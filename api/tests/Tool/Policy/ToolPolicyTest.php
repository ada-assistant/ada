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

namespace App\Tests\Tool\Policy;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Policy\ToolPolicy;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolPolicyTest extends TestCase
{
    private static function tool(string $name, ?PolicyDecision $approval): Tool
    {
        $metadata = null === $approval
            ? []
            : [ToolMetadata::KEY => new ToolMetadata('l', 'lucide:i', $approval, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY)];

        return new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, $metadata);
    }

    /**
     * @return iterable<string, array{PolicyDecision}>
     */
    public static function declaredDecisions(): iterable
    {
        yield 'allowed' => [PolicyDecision::ALLOW];
        yield 'needs the user' => [PolicyDecision::ASK_USER];
        // no longer a dead branch: a tool can be declared off without being unregistered
        yield 'disabled by policy' => [PolicyDecision::DENY];
    }

    #[DataProvider('declaredDecisions')]
    public function testTheDeclaredDecisionIsReturnedAsIs(PolicyDecision $approval): void
    {
        $decision = new ToolPolicy()->decide(new ToolCall('1', 'acme_thing'), self::tool('acme_thing', $approval));

        self::assertSame($approval, $decision);
    }

    /**
     * The fail-closed default. A tool that declares nothing gets an approval prompt
     * rather than a silent side effect — the name heuristic that used to guess this is gone.
     */
    public function testAToolDeclaringNothingAsksTheUser(): void
    {
        $decision = new ToolPolicy()->decide(new ToolCall('1', 'acme_thing'), self::tool('acme_thing', null));

        self::assertSame(PolicyDecision::ASK_USER, $decision);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, PolicyDecision}>
     */
    public static function webFetchCalls(): iterable
    {
        yield 'no method means GET' => [['url' => 'https://example.com'], PolicyDecision::ALLOW];
        yield 'explicit GET' => [['url' => 'https://example.com', 'method' => 'GET'], PolicyDecision::ALLOW];
        yield 'anything else is a side effect' => [['url' => 'https://example.com', 'method' => 'post'], PolicyDecision::ASK_USER];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('webFetchCalls')]
    public function testWebFetchIsEscalatedOnItsMethodArgument(array $arguments, PolicyDecision $expected): void
    {
        $decision = new ToolPolicy()->decide(new ToolCall('1', 'web_fetch', $arguments), self::tool('web_fetch', PolicyDecision::ALLOW));

        self::assertSame($expected, $decision);
    }

    public function testTheWebFetchCaseOnlyEscalates(): void
    {
        $decision = new ToolPolicy()->decide(
            new ToolCall('1', 'web_fetch', ['url' => 'https://example.com', 'method' => 'GET']),
            self::tool('web_fetch', PolicyDecision::ASK_USER),
        );

        self::assertSame(PolicyDecision::ASK_USER, $decision);
    }
}
