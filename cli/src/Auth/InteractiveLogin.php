<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

use Ada\Cli\Http\ApiClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * RFC 8628 device authorization grant, driven from a UI tick loop instead of a blocking sleep()
 * loop — Ada\Cli\Command\LoginCommand's old DeviceFlow::poll() slept the whole interval before
 * every request, which Symfony\Component\Tui\Tui::onTick() cannot afford. poll() here is a no-op
 * until the next poll is actually due, so it is safe to call unconditionally on every tick.
 */
final class InteractiveLogin
{
    private LoginStatus $status = LoginStatus::NeedsServer;
    private ?ApiClient $apiClient = null;
    private ?DeviceCodeResponse $deviceCode = null;
    private int $interval = 0;
    private float $deadline = 0.0;
    private float $nextPollAt = 0.0;
    private ?string $error = null;

    // $httpClient overrides the transport setServer() builds its ApiClient with; production call
    // sites always omit it (mirrors ApiClient's own optional $client parameter).
    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function status(): LoginStatus
    {
        return $this->status;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function userCode(): ?string
    {
        return $this->deviceCode?->userCode;
    }

    public function verificationUri(): ?string
    {
        return $this->deviceCode?->verificationUri;
    }

    /**
     * ApiClient's own constructor validates the server URL (HTTPS-only, localhost exempt) — caught
     * here so a bad server typed into the TUI never reaches it as an uncaught exception.
     */
    public function setServer(string $server, bool $insecure = false): bool
    {
        try {
            $this->apiClient = new ApiClient($server, client: $this->httpClient, insecure: $insecure);
        } catch (\InvalidArgumentException $e) {
            $this->apiClient = null;
            $this->status = LoginStatus::Failed;
            $this->error = $e->getMessage();

            return false;
        }

        $this->status = LoginStatus::NeedsServer;
        $this->error = null;

        return true;
    }

    /**
     * @throws \RuntimeException on a transport/server failure
     */
    public function start(string $deviceName, string $platform, string $cliVersion): void
    {
        \assert(null !== $this->apiClient, 'setServer() must be called before start().');

        $data = $this->apiClient->post('/api/cli/device/code', [
            'device_name' => $deviceName,
            'platform' => $platform,
            'cli_version' => $cliVersion,
        ]);
        $this->deviceCode = DeviceCodeResponse::fromArray($data);

        $now = microtime(true);
        $this->interval = max(1, $this->deviceCode->interval);
        $this->deadline = $now + $this->deviceCode->expiresIn;
        $this->nextPollAt = $now + $this->interval;
        $this->status = LoginStatus::AwaitingApproval;
        $this->error = null;
    }

    // best-effort only — a failure here must never stop the login flow from showing the code
    public function openBrowser(): bool
    {
        // the server names this address: only its own https pages are handed to the system opener
        if (null === $this->deviceCode || !self::isPageOf($this->deviceCode->verificationUriComplete, (string) $this->apiClient?->getServer())) {
            return false;
        }

        $command = 'Darwin' === \PHP_OS_FAMILY ? ['open', $this->deviceCode->verificationUriComplete] : ['xdg-open', $this->deviceCode->verificationUriComplete];

        try {
            $process = new Process($command);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isPageOf(string $uri, string $server): bool
    {
        $server = parse_url($server);
        $target = parse_url($uri);
        if (!\is_array($server) || !\is_array($target) || !\in_array($target['scheme'] ?? '', ['https', 'http'], true)) {
            return false;
        }

        return $target['scheme'] === ($server['scheme'] ?? '')
            && strtolower($target['host'] ?? '') === strtolower($server['host'] ?? '')
            && ($target['port'] ?? null) === ($server['port'] ?? null);
    }

    /**
     * Called on every tick, whatever the current status — a no-op outside AwaitingApproval, and
     * a no-op before $nextPollAt, so the caller never has to gate the call itself.
     *
     * @throws DeviceFlowDeniedException
     * @throws DeviceFlowExpiredException
     */
    public function poll(float $now): ?Credentials
    {
        if (LoginStatus::AwaitingApproval !== $this->status) {
            return null;
        }

        if ($now >= $this->deadline) {
            $this->status = LoginStatus::Failed;

            throw new DeviceFlowExpiredException('The device code expired. Try /login again.');
        }

        if ($now < $this->nextPollAt) {
            return null;
        }

        \assert(null !== $this->apiClient && null !== $this->deviceCode);

        $data = $this->apiClient->post('/api/cli/device/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $this->deviceCode->deviceCode,
        ]);

        $error = $data['error'] ?? null;

        if (null === $error && isset($data['access_token'])) {
            $device = $data['device'] ?? [];
            $this->status = LoginStatus::Connected;

            return new Credentials(
                $this->apiClient->getServer(),
                (string) ($device['public_id'] ?? ''),
                (string) ($device['slug'] ?? ''),
                (string) $data['access_token'],
            );
        }

        match ($error) {
            'authorization_pending' => null,
            // increased *before* the next-poll schedule below is computed, so the wait that
            // follows a slow_down already reflects the wider interval — mirrors the blocking
            // DeviceFlow::poll() this replaced, whose sleep($interval) ran with whatever value
            // the previous iteration had just set.
            'slow_down' => $this->interval += 5,
            'access_denied' => throw $this->fail(new DeviceFlowDeniedException('The device was denied.')),
            'expired_token' => throw $this->fail(new DeviceFlowExpiredException('The device code expired. Try /login again.')),
            default => null,
        };

        $this->nextPollAt = $now + $this->interval;

        return null;
    }

    /**
     * @template T of DeviceFlowException
     *
     * @param T $exception
     *
     * @return T
     */
    private function fail(DeviceFlowException $exception): DeviceFlowException
    {
        $this->status = LoginStatus::Failed;

        return $exception;
    }
}
