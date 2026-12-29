<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

use Ada\Cli\Policy\EnvironmentFilter;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Sends a request through `gh api` / `glab api`, which hold the user's sign-in: the token never
 * passes through ada. Runs outside the shell sandbox (the sandbox hides the home directory, so
 * neither CLI could authenticate there), which is why nothing the model writes reaches the command
 * line: the argv is built from the method, an encoded path and fixed flags, and a body travels as
 * JSON on standard input. The working directory is not the repository, so no git config is read.
 */
final readonly class CliForgeClient implements ForgeClientInterface
{
    private const float TIMEOUT_SECONDS = 30.0;

    private const int MAX_ERROR_LENGTH = 300;

    /**
     * the variables either CLI reads a token from, stripped from every other child process, and the variable naming
     * the host each token was made for when it is not the public one: a CLI would send it to whatever `--hostname` says.
     */
    private const array CREDENTIAL_VARIABLES = [
        'GH_TOKEN' => ['github.com', null],
        'GITHUB_TOKEN' => ['github.com', null],
        'GH_ENTERPRISE_TOKEN' => [null, 'GH_HOST'],
        'GITHUB_ENTERPRISE_TOKEN' => [null, 'GH_HOST'],
        'GITLAB_TOKEN' => ['gitlab.com', 'GITLAB_HOST'],
        'GITLAB_ACCESS_TOKEN' => ['gitlab.com', 'GITLAB_HOST'],
    ];

    private const array FIXED_ENVIRONMENT = ['GH_PROMPT_DISABLED' => '1', 'GH_NO_UPDATE_NOTIFIER' => '1', 'NO_PROMPT' => '1', 'NO_COLOR' => '1', 'PAGER' => 'cat'];

    /**
     * @param (\Closure(list<string>, ?string, array<string, string|false>): array{int, string, string})|null $execute runs the argv with the input and environment, returns exit code, stdout and stderr
     */
    public function __construct(private Forge $forge, private ?\Closure $execute = null)
    {
    }

    public function request(string $method, string $path, array $query = [], ?array $body = null, ?string $accept = null): string
    {
        $argv = [$this->forge->binary, 'api', '--hostname', $this->forge->host, '--method', $method];
        if (null !== $accept) {
            array_push($argv, '--header', 'Accept: '.$accept);
        }
        if (null !== $body) {
            array_push($argv, '--input', '-');
        }
        $argv[] = [] === $query ? $path : $path.'?'.http_build_query($query, '', '&', \PHP_QUERY_RFC3986);

        [$exitCode, $output, $error] = ($this->execute ?? self::execute(...))(
            $argv,
            null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE),
            self::environment($this->forge->host),
        );

        if (0 !== $exitCode) {
            throw new ForgeException($this->explain($output, $error));
        }

        return $output;
    }

    /**
     * @return array<string, string|false>
     */
    public static function environment(string $host): array
    {
        $environment = EnvironmentFilter::forProcess();
        foreach (self::CREDENTIAL_VARIABLES as $name => [$publicHost, $hostVariable]) {
            $value = getenv($name);
            $declared = null === $hostVariable ? '' : strtolower((string) getenv($hostVariable));
            // `GITLAB_HOST` may be written as an address
            $declared = (string) (parse_url($declared, \PHP_URL_HOST) ?? $declared);
            if (false !== $value && '' !== $value && ($host === $publicHost || ('' !== $declared && $host === $declared))) {
                $environment[$name] = $value;
            }
        }

        return self::FIXED_ENVIRONMENT + $environment;
    }

    private function explain(string $output, string $error): string
    {
        // gh answers on one line, glab in a box whose first line only says "ERROR"
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $error)), static fn (string $line): bool => '' !== $line && 'ERROR' !== $line));
        $message = $lines[0] ?? '';
        $decoded = json_decode($output, true);
        if (\is_array($decoded) && \is_string($decoded['message'] ?? null) && !str_contains($message, $decoded['message'])) {
            $message = trim($message.' '.$decoded['message']);
        }
        if ('' === $message) {
            $message = 'the request failed';
        }
        $message = mb_strlen($message) > self::MAX_ERROR_LENGTH ? mb_substr($message, 0, self::MAX_ERROR_LENGTH - 1).'…' : $message;

        if (1 === preg_match('/\b401\b|auth login|not logged in|authentication|unauthori[sz]ed|unauthenticated/i', $message)) {
            $message .= \sprintf(' — the user must sign in first, in their own terminal: `%s`.', $this->forge->type->loginCommand($this->forge->host));
        }

        return $this->forge->type->label().': '.$message;
    }

    /**
     * @param list<string>                $argv
     * @param array<string, string|false> $environment
     *
     * @return array{int, string, string}
     */
    private static function execute(array $argv, ?string $input, array $environment): array
    {
        $process = new Process($argv, sys_get_temp_dir(), $environment, $input, self::TIMEOUT_SECONDS);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return [124, '', 'the request timed out'];
        } catch (\Throwable $e) {
            return [127, '', $e->getMessage()];
        }

        return [$process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput()];
    }
}
