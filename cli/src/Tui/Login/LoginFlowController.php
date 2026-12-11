<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Login;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\DeviceFlowDeniedException;
use Ada\Cli\Auth\DeviceFlowExpiredException;
use Ada\Cli\Auth\InteractiveLogin;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\Platform;
use Ada\Cli\Version;

/**
 * The device-authorization flow behind `/login`, driven from the UI tick: begin() and
 * provideServer() start it, pump() is called on every tick while it is active. What the user must
 * read goes through $say (a Markdown line for the transcript), the waiting indicator through
 * $activity (a message, or null when there is nothing left to wait for).
 */
final class LoginFlowController
{
    private const float RETRY_AFTER_TRANSPORT_ERROR_SECONDS = 5.0;

    private ?InteractiveLogin $login = null;
    private ?float $retryAt = null;
    private ?string $server = null;

    /**
     * @param \Closure(string): void       $say
     * @param \Closure(?string): void      $activity
     * @param \Closure(): InteractiveLogin $loginFactory
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly bool $insecure,
        private readonly \Closure $say,
        private readonly \Closure $activity,
        private readonly bool $openBrowser = true,
        private readonly ?\Closure $loginFactory = null,
    ) {
    }

    public function isActive(): bool
    {
        return null !== $this->login;
    }

    /** the server the flow was accepted for, once there is one */
    public function server(): ?string
    {
        return $this->server;
    }

    public function begin(?string $server): LoginStep
    {
        $this->login = null === $this->loginFactory ? new InteractiveLogin() : ($this->loginFactory)();
        $this->retryAt = null;

        if (null === $server || '' === $server) {
            $this->askForServer();

            return LoginStep::NeedsServer;
        }

        return $this->provideServer($server);
    }

    public function provideServer(string $server): LoginStep
    {
        \assert(null !== $this->login);

        if (!$this->login->setServer($server, $this->insecure)) {
            ($this->say)('_'.$this->login->error().'_');
            $this->askForServer();

            return LoginStep::NeedsServer;
        }

        $this->server = $server;

        try {
            $this->login->start(gethostname() ?: 'ada-cli', Platform::detect(), Version::TAG);
        } catch (\Throwable $e) {
            ($this->say)('_Could not start the login flow: '.$e->getMessage().'_');
            $this->login = null;

            return LoginStep::Failed;
        }

        if ($this->openBrowser) {
            $this->login->openBrowser();
        }

        ($this->say)(\sprintf(
            "**Connect this device**\n\nOpen %s and enter code:\n\n`%s`",
            $this->login->verificationUri(),
            $this->login->userCode(),
        ));
        ($this->activity)('Waiting for approval…');

        return LoginStep::Started;
    }

    /**
     * InteractiveLogin::poll() is already a no-op before its own schedule is due, so this can run on
     * every tick; $retryAt is the backoff on top, for the one case poll() cannot schedule around
     * itself — its HTTP call throwing outright (a network blip) would otherwise be retried every tick,
     * since a thrown call never reaches poll()'s own reschedule at the end.
     *
     * Returns the credentials once the user approved; the flow is over (isActive() false) then, and
     * also when it was denied or expired.
     */
    public function pump(): ?Credentials
    {
        if (null === $this->login) {
            return null;
        }

        $now = $this->clock->now();
        if (null !== $this->retryAt && $now < $this->retryAt) {
            return null;
        }

        try {
            $credentials = $this->login->poll($now);
        } catch (DeviceFlowDeniedException|DeviceFlowExpiredException $e) {
            $this->finish();
            ($this->say)('_'.$e->getMessage().'_');

            return null;
        } catch (\Throwable) {
            $this->retryAt = $now + self::RETRY_AFTER_TRANSPORT_ERROR_SECONDS;
            ($this->activity)('Waiting for approval… (connection issue, retrying)');

            return null;
        }

        if (null === $credentials) {
            return null;
        }

        $this->finish();

        return $credentials;
    }

    public function cancel(): void
    {
        $this->finish();
    }

    private function askForServer(): void
    {
        ($this->say)('_No server configured. Enter your Ada server URL (e.g. https://ada.example.org):_');
    }

    private function finish(): void
    {
        $this->login = null;
        $this->retryAt = null;
        ($this->activity)(null);
    }
}
