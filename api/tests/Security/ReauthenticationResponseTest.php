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

namespace App\Tests\Security;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A stale session is refused in two ways: the IsGranted attribute of a route that always needs a
 * recent sign-in, and FreshAuthentication::require() where it depends on the request. The SPA
 * reads one answer: both must give it.
 */
#[ResetDatabase]
final class ReauthenticationResponseTest extends WebTestCase
{
    public function testTheAttributeAndTheServiceAnswerTheSameProblem(): void
    {
        // without debug, as in production: a debug kernel adds the exception class and its trace
        $client = self::createClient(['debug' => false]);
        // loginUser() carries no proof of a sign-in: the session is stale from the start
        $client->loginUser(UserFactory::createOne(['email' => 'ada@example.test']));

        $fromTheService = $this->send($client, 'PATCH', '/api/web/me', ['email' => 'other@example.test']);
        $fromTheAttribute = $this->send($client, 'POST', '/api/web/me/sessions/revoke-others');

        self::assertSame(403, $fromTheAttribute['status']);
        self::assertSame('application/problem+json', $fromTheAttribute['type']);
        self::assertSame('reauth_required', $fromTheAttribute['body']['code']);
        self::assertSame($fromTheService, $fromTheAttribute);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{status: int, type: string|null, body: array<string, mixed>}
     */
    private function send(KernelBrowser $client, string $method, string $uri, array $payload = []): array
    {
        $client->request($method, $uri, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload, \JSON_THROW_ON_ERROR));
        $response = $client->getResponse();

        return [
            'status' => $response->getStatusCode(),
            'type' => $response->headers->get('Content-Type'),
            'body' => json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        ];
    }
}
