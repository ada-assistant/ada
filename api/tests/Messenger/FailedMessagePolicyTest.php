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

namespace App\Tests\Messenger;

use App\Messenger\FailedMessagePolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class FailedMessagePolicyTest extends TestCase
{
    // what may never be sent again: a new message is classed here or in the policy, on purpose
    private const array DELETE_ONLY = [
        'UserMessage',
        'RunScheduledTask',
        'RunDueScheduledTasks',
        'PollTaskTriggers',
        'ChannelInbound',
        'ChannelWorking',
        'ChannelReplyProgress',
        'ChannelTurnOutcome',
        'ChannelApprovalAsked',
        'ChannelApprovalAnswered',
        'ChannelPrivateNotice',
    ];

    public function testEveryRoutedMessageIsClassed(): void
    {
        $config = Yaml::parseFile(__DIR__.'/../../config/packages/messenger.yaml');
        $routed = array_keys($config['framework']['messenger']['routing']);
        self::assertNotEmpty($routed);

        foreach ($routed as $class) {
            $short = substr((string) strrchr('\\'.$class, '\\'), 1);
            $replayable = FailedMessagePolicy::isReplayable((new \ReflectionClass($class))->newInstanceWithoutConstructor());

            self::assertNotSame($replayable, \in_array($short, self::DELETE_ONLY, true), $short.' is classed twice or not at all');
        }
    }
}
