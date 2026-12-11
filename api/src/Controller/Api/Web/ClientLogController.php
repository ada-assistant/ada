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

namespace App\Controller\Api\Web;

use App\Dto\Web\ClientLogBatchRequest;
use App\Entity\User;
use Monolog\Attribute\WithMonologChannel;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Attribute\MapRequestHeader;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The SPA's way to be seen: its warnings and errors land in the application log, on the `client`
 * channel, so Sentry (which only reads the API's handlers) learns about a broken screen. Only a
 * signed-in session can report — an error before login is not relayed.
 */
#[WithMonologChannel('client')]
#[Route('/api/web/client-logs', name: 'api_web_client_logs', defaults: ['_format' => 'json'])]
final class ClientLogController extends AbstractController
{
    public function __construct(
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'limiter.web_client_log')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    #[Route('', name: '', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The entries are accepted, or silently dropped when the session reports too often')]
    public function report(
        #[MapRequestPayload] ClientLogBatchRequest $payload,
        #[CurrentUser] User $user,
        #[MapRequestHeader('User-Agent')] ?string $userAgent = null,
    ): void {
        // dropped, not refused: the reporter must never react to its own report
        if (!$this->limiter->create((string) $user->getId())->consume(\count($payload->entries))->isAccepted()) {
            return;
        }

        foreach ($payload->entries as $entry) {
            $context = [
                'owner_id' => $user->getId(),
                'stack' => $entry->stack,
                'route' => $entry->route,
                'path' => $entry->path,
                'release' => $entry->release,
                'user_agent' => null === $userAgent ? null : mb_substr($userAgent, 0, 200),
                'client_context' => self::flat($entry->context),
                'breadcrumbs' => array_map(self::line(...), $entry->breadcrumbs),
            ];
            $message = 'Frontend: '.self::line($entry->message);

            'error' === $entry->level ? $this->logger->error($message, $context) : $this->logger->warning($message, $context);
        }
    }

    // a control character would let a message forge a second log line
    private static function line(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
    }

    /**
     * @param array<string, string> $context
     *
     * @return array<string, string>
     */
    private static function flat(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $out[mb_substr(self::line((string) $key), 0, 40)] = self::line($value);
        }

        return $out;
    }
}
