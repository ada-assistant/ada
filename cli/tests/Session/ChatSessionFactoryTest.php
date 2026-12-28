<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Session;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Session\ChatSessionFactory;
use Ada\Cli\Session\PrintToolOptions;
use Ada\Cli\Session\ToolRuntime;
use Ada\Cli\Tests\Tool\RecordingSandbox;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class ChatSessionFactoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/ada-cli-factory-'.bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    #[After]
    protected function tearDownWorkspace(): void
    {
        rmdir($this->root);
    }

    public function testCreateBuildsAWorkspaceRootedAtTheGivenPath(): void
    {
        $bundle = ChatSessionFactory::create($this->credentials(), $this->root, allowHome: false, readOnly: false);

        self::assertSame(realpath($this->root), $bundle->workspace->root);
    }

    public function testCreateRejectsAnInvalidRoot(): void
    {
        $this->expectException(PolicyException::class);

        ChatSessionFactory::create($this->credentials(), $this->root.'/does-not-exist', allowHome: false, readOnly: false);
    }

    public function testCreateForPrintWithoutToolsAnnouncesNothing(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions());

        self::assertSame([], $bundle->registry->all());
    }

    public function testCreateForPrintWithToolsAnnouncesOnlyReadOnlyOnes(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(readOnly: true));

        $names = array_map(static fn ($tool) => $tool->name(), $bundle->registry->all());
        sort($names);

        self::assertSame(['fs_glob', 'fs_info', 'fs_list', 'fs_read', 'fs_search', 'system_info', 'todo_write'], $names);
    }

    public function testPrintOffersTheShellAndTheEditToolsOnlyWhenAFlagPreApprovesThem(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(writes: true, shell: true), sandbox: new NoSandbox());

        $names = array_map(static fn ($tool) => $tool->name(), $bundle->registry->all());

        self::assertContains('shell_run', $names);
        self::assertContains('fs_write', $names);
        self::assertContains('fs_edit', $names);
    }

    public function testPrintWithoutAFlagOffersNoWriteTool(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(readOnly: true));

        $names = array_map(static fn ($tool) => $tool->name(), $bundle->registry->all());

        self::assertNotContains('shell_run', $names);
        self::assertNotContains('fs_write', $names);
        self::assertNotContains('fs_delete', $names);
    }

    public function testAllowOnAMachineWithoutASandboxIsRefused(): void
    {
        if (null !== SandboxFactory::detect()) {
            self::markTestSkipped('This machine has an OS sandbox.');
        }

        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('--no-sandbox');

        ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(shell: true));
    }

    public function testPrintIgnoresTheRulesRememberedForTheProject(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(shell: true), sandbox: new NoSandbox());

        self::assertSame([], $bundle->permissions->all());
    }

    public function testTheTuiAnnouncesAskUserButPrintDoesNot(): void
    {
        $tui = ChatSessionFactory::create($this->credentials(), $this->root, allowHome: false, readOnly: true);
        $print = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(readOnly: true));

        self::assertNotNull($tui->registry->find('ask_user'));
        self::assertNull($print->registry->find('ask_user'));
    }

    public function testThePlanToolIsAnnouncedInTheTuiOnlyAndTheTaskListEverywhere(): void
    {
        $tui = ChatSessionFactory::create($this->credentials(), $this->root, allowHome: false, readOnly: true);
        $print = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(readOnly: true));

        self::assertNotNull($tui->registry->find('plan_propose'));
        self::assertNull($print->registry->find('plan_propose'));
        self::assertNotNull($print->registry->find('todo_write'));
    }

    public function testCreateWithReadOnlyExcludesWriteTools(): void
    {
        $bundle = ChatSessionFactory::create($this->credentials(), $this->root, allowHome: false, readOnly: true);

        $names = array_map(static fn ($tool) => $tool->name(), $bundle->registry->all());

        self::assertNotContains('fs_write', $names);
        self::assertNotContains('shell_run', $names);
    }

    public function testCreateWithoutReadOnlyIncludesWriteTools(): void
    {
        $bundle = ChatSessionFactory::create($this->credentials(), $this->root, allowHome: false, readOnly: false, sandbox: new NoSandbox());

        $names = array_map(static fn ($tool) => $tool->name(), $bundle->registry->all());

        self::assertContains('fs_write', $names);
        self::assertContains('shell_run', $names);
        // without a sandbox nothing keeps an unasked read away from a secret: every command asks
        self::assertNotContains('shell_read', $names);
        // and the prompt names only what is announced
        $prompt = (ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, sandbox: new NoSandbox())->agent)()->prompt;
        self::assertStringNotContainsString('shell_read', $prompt);
        self::assertStringContainsString('no sandbox', $prompt);
    }

    public function testASandboxedSessionReadsWithoutAsking(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, sandbox: new RecordingSandbox());

        self::assertNotNull($runtime->registry->find('shell_read'));
        self::assertStringContainsString('shell_read', ($runtime->agent)()->prompt);
    }

    public function testTheShellToolIsNotAnnouncedWithoutASandbox(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true);

        $names = array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());

        self::assertContains('fs_write', $names);
        self::assertNotContains('shell_run', $names);
        self::assertNotContains('shell_read', $names);
        self::assertStringContainsString('There is no shell in this session', ($runtime->agent)()->prompt);
        self::assertStringNotContainsString('shell_r', ($runtime->agent)()->prompt);
    }

    public function testTheForgeToolsAreAnnouncedOnlyWhenTheWorkspaceHasAForge(): void
    {
        $forge = new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh');
        $names = static fn (ToolRuntime $runtime): array => array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());

        $without = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, detectForge: static fn (): ?Forge => null);
        $with = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, detectForge: static fn (): Forge => $forge);
        $readOnly = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: true, withTools: true, readAnywhere: true, detectForge: static fn (): Forge => $forge);
        $noTools = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: false, detectForge: static fn (): Forge => $forge);

        self::assertNotContains('forge_read', $names($without));
        self::assertNull($without->forge);
        self::assertContains('forge_read', $names($with));
        self::assertContains('forge_write', $names($with));
        self::assertSame($forge, $with->forge);
        self::assertStringContainsString('`forge_read` and `forge_write`', ($with->agent)()->prompt);

        self::assertContains('forge_read', $names($readOnly));
        self::assertNotContains('forge_write', $names($readOnly));
        self::assertStringNotContainsString('forge_write', ($readOnly->agent)()->prompt);
        self::assertSame([], $names($noTools));
    }

    public function testAForgeWriteIsNeverCoveredByARememberedRule(): void
    {
        $forge = new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh');
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true, detectForge: static fn (): Forge => $forge);
        $runtime->permissions->add(new PermissionRule(PermissionRule::FS_WRITE, [], false, persistent: false));

        self::assertNull($runtime->permissions->coveringRule('forge_write', ['operation' => 'push']));
    }

    public function testPrepareBuildsTheToolRuntimeWithoutAnyCredentials(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true);

        self::assertSame(realpath($this->root), $runtime->workspace->root);

        $names = array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());
        self::assertContains('fs_write', $names);
    }

    public function testConnectWiresASessionOntoAnExistingToolRuntime(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: false, withTools: true);
        $bundle = ChatSessionFactory::connect($runtime, $this->credentials());

        self::assertSame($runtime->workspace, $bundle->workspace);
        self::assertSame($runtime->registry, $bundle->registry);
        self::assertSame($runtime->pathGuard, $bundle->pathGuard);
    }

    private function credentials(): Credentials
    {
        return new Credentials('https://ada.example.org', 'pub-1', 'macbook', 'ada_token');
    }

    public function testAReadOnlySessionReadsTheWholeFilesystemAndHasNoWritingTool(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: true, withTools: true, readAnywhere: true);

        $names = array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());

        self::assertSame('/', $runtime->workspace->root);
        self::assertSame(realpath($this->root), $runtime->workspace->base);
        self::assertSame(['ask_user', 'fs_glob', 'fs_info', 'fs_list', 'fs_read', 'fs_search', 'plan_propose', 'system_info', 'todo_write'], $this->sorted($names));
    }

    public function testAReadOnlySessionNeverKeepsAShellWithoutIsolation(): void
    {
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: true, withTools: true, sandbox: new NoSandbox(), readAnywhere: true);

        $names = array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());

        self::assertNotContains('shell_read', $names);
        self::assertNotContains('shell_run', $names);
    }

    public function testAReadOnlySessionOffersOnlyShellReadWhenASandboxIsThere(): void
    {
        $sandbox = SandboxFactory::detect('Linux', '/home/me', static fn (string $name): string => '/usr/bin/'.$name, readOnly: true);
        $runtime = ChatSessionFactory::prepare($this->root, allowHome: false, readOnly: true, withTools: true, sandbox: $sandbox, readAnywhere: true);

        $names = array_map(static fn ($tool) => $tool->name(), $runtime->registry->all());

        self::assertContains('shell_read', $names);
        self::assertNotContains('shell_run', $names);
        self::assertNotContains('fs_write', $names);
    }

    public function testPrintReadOnlyAnnouncesTheReadingToolsOverTheWholeFilesystem(): void
    {
        $bundle = ChatSessionFactory::createForPrint($this->credentials(), $this->root, allowHome: false, tools: new PrintToolOptions(readAnywhere: true));

        self::assertSame('/', $bundle->workspace->root);
        self::assertNull($bundle->registry->find('fs_write'));
        self::assertNotNull($bundle->registry->find('fs_read'));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
