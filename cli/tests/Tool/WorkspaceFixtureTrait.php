<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use PHPUnit\Framework\Attributes\After;

trait WorkspaceFixtureTrait
{
    private string $root;

    private function createWorkspace(): void
    {
        $this->root = sys_get_temp_dir().'/ada-cli-tool-'.bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    #[After]
    protected function tearDownWorkspace(): void
    {
        if (isset($this->root)) {
            $this->removeRecursively($this->root);
        }
    }

    private function removeRecursively(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $this->removeRecursively($path.'/'.$entry);
        }

        rmdir($path);
    }
}
