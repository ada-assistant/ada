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

namespace App\Tests\Config;

use App\Config\ConfigConflictException;
use App\Config\InstanceConfigStore;
use App\Config\InvalidConfigException;
use App\Factory\UserFactory;
use App\Security\SecretCipher;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;
use Symfony\Component\Messenger\WorkerRestarter;
use Zenstruck\Foundry\Attribute\ResetDatabase;

// the revision check and the first insert are the database's: also run on PostgreSQL
#[Group('postgres')]
#[ResetDatabase]
final class InstanceConfigStoreTest extends KernelTestCase
{
    private const array DOCUMENT = [
        'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => 'sk-very-secret']],
        'models' => ['small' => ['platform' => 'mistral', 'model' => 'mistral-small-latest']],
        // the order of the tiers is the order of the pickers: it must survive the round trip
        'agents' => ['zeta' => ['model' => 'small', 'label' => 'Zeta', 'default' => true], 'alpha' => ['model' => 'small', 'label' => 'Alpha']],
    ];

    private ArrayAdapter $signals;

    protected function setUp(): void
    {
        // one kernel for the whole test: every store below shares its connection
        self::bootKernel();
        $this->signals = new ArrayAdapter();
    }

    public function testAnInstanceNeverConfiguredRunsOnDefaults(): void
    {
        $store = $this->store();

        self::assertSame(0, $store->revision());
        self::assertSame([], $store->current()->agentTiers());
        self::assertSame('10', $store->current()->toEnvVars()['ADA_MAX_TOOL_CALLS']);
    }

    public function testASavedDocumentIsReadBackAsItWasAndStoredEncrypted(): void
    {
        $admin = UserFactory::createOne();
        $store = $this->store();

        $store->save(self::DOCUMENT, 0, $admin);

        self::assertSame(1, $store->revision());
        self::assertSame(self::DOCUMENT, $store->current()->toArray());
        // another process reads the same thing
        self::assertSame(['zeta', 'alpha'], array_keys($this->store()->current()->agentTiers()));

        $row = $this->connection()->fetchAssociative('SELECT document, revision, updated_by_id FROM instance_config');
        self::assertStringStartsWith('v1:', $row['document']);
        self::assertStringNotContainsString('sk-very-secret', $row['document']);
        self::assertStringNotContainsString('mistral', $row['document']);
        self::assertSame($admin->getId(), (int) $row['updated_by_id']);
    }

    public function testAnInvalidDocumentIsRefusedAndNothingIsWritten(): void
    {
        $store = $this->store();

        try {
            $store->save(['models' => ['small' => ['platform' => 'nowhere', 'model' => 'x']]], 0);
            self::fail('Expected a refusal.');
        } catch (InvalidConfigException $e) {
            self::assertStringContainsString('nowhere', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM instance_config'));
        self::assertFalse($this->signals->hasItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY));
    }

    public function testOnlyWhoReadTheLatestRevisionMaySave(): void
    {
        $first = $this->store();
        $second = $this->store();
        $first->save(self::DOCUMENT, 0);

        foreach ([0, 5] as $stale) {
            try {
                $second->save([], $stale);
                self::fail('Expected a conflict.');
            } catch (ConfigConflictException) {
            }
        }
        self::assertSame(1, $this->store()->revision());

        $second->save([], 1);
        self::assertSame(2, $this->store()->revision());
        self::assertSame([], $this->store()->current()->toArray());
    }

    public function testASaveTellsTheWorkersToRestart(): void
    {
        $this->store()->save(self::DOCUMENT, 0);

        self::assertTrue($this->signals->hasItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY));
    }

    private function store(): InstanceConfigStore
    {
        // the real class, not the suite's FixtureConfigStore: a row absent means nothing configured
        return new InstanceConfigStore($this->connection(), self::getContainer()->get(SecretCipher::class), new WorkerRestarter($this->signals), new NullLogger());
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
