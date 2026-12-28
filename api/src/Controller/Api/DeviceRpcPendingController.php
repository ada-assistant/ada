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

 namespace App\Controller\Api;

use App\Api\Resource\Cli\CliPendingCallsResource;
use App\Api\Resource\ProblemResource;
use App\Cli\CurrentDevice;
use App\Repository\DeviceRpcCallRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /api/cli/rpc/pending` — the calls a worker is still waiting on. A call published while the
 * CLI's event stream was down never reached it: it asks for them once the stream is back, instead of
 * letting the worker wait out its whole patience for an answer that cannot come. A call the worker
 * gave up on is gone from the mailbox (App\Mcp\Transport\ReverseTransport), so nothing is run late.
 */
#[Route('/api/cli/rpc/pending', name: 'api_cli_rpc_pending', methods: ['GET'])]
final class DeviceRpcPendingController extends AbstractController
{
    public function __construct(
        private readonly CurrentDevice $currentDevice,
        private readonly DeviceRpcCallRepository $rpcCalls,
    ) {
    }

    #[OA\Parameter(name: 'X-Ada-Session', in: 'header', required: false, description: 'The process asking: it is given its own calls only', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The JSON-RPC requests still waiting for an answer from this process, oldest first', content: new OA\JsonContent(ref: new Model(type: CliPendingCallsResource::class)))]
    public function __invoke(): JsonResponse
    {
        $device = $this->currentDevice->requireDevice();
        $session = $this->currentDevice->sessionPublicId()?->toRfc4122();

        $calls = [];
        foreach ($this->rpcCalls->findUnanswered($device, new \DateTimeImmutable()) as $call) {
            $request = $call->getRequest();
            $for = $request['params']['_meta']['ada/session'] ?? null;
            // a call addressed to another terminal of the device is not this one's to run
            if (null === $for || $for === $session) {
                $calls[] = $request;
            }
        }

        return $this->json(new CliPendingCallsResource($calls));
    }
}
