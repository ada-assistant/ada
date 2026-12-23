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

namespace App\Tests\Controller\Api\Web;

use App\Entity\Memory;
use App\Entity\User;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ManyToOneAssociationMapping;
use Doctrine\ORM\Mapping\OneToOneOwningSideMapping;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AccountDeletionApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheAccountGoesWithEverythingItOwnsAndTheSessionIsClosed(): void
    {
        $user = $this->signIn();
        $userId = $user->getId();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation]);
        $em = $this->em();
        $em->persist((new Memory())->setOwner($em->getReference(User::class, $userId))->setContent('Lives in Lyon.'));
        $em->flush();
        $bystander = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);

        $this->api($this->client, 'DELETE', '/api/web/me', ['password' => 'password']);
        self::assertResponseStatusCodeSame(204);

        $em->clear();
        self::assertNull($em->find(User::class, $userId));
        // what the ORM removes itself; the tables that only hold a foreign key go with the database's own
        // cascade, which the SQLite of this suite does not enforce — the last test covers those
        foreach (['conversation', 'chat_message', 'memory'] as $table) {
            $left = $em->getConnection()->fetchOne("SELECT COUNT(*) FROM {$table}".('chat_message' === $table ? ' WHERE conversation_id <> :c' : ''), 'chat_message' === $table ? ['c' => $bystander->getId()] : []);
            self::assertSame('conversation' === $table ? 1 : 0, (int) $left, $table);
        }

        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheLastAdministratorCannotDeleteItsAccount(): void
    {
        $user = UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'boss@example.com', 'password' => 'password']);

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', ['password' => 'password']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('last_admin', $problem['code']);
        self::assertNotNull($this->em()->find(User::class, $user->getId()));
    }

    public function testAWrongPasswordDeletesNothing(): void
    {
        $user = $this->signIn();

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', ['password' => 'not the password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $problem['violations'][0]['propertyPath']);
        self::assertNotNull($this->em()->find(User::class, $user->getId()));
    }

    public function testAnAccountWithoutAPasswordIsDeletedOnARecentSignInAlone(): void
    {
        $user = $this->signIn();
        $userId = $user->getId();
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET password = NULL WHERE id = :id', ['id' => $userId]);

        $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertNull($this->em()->find(User::class, $userId));
    }

    public function testAnAccountWithoutAPasswordStillNeedsARecentSignIn(): void
    {
        $user = UserFactory::new()->ssoOnly()->create();
        $this->client->loginUser($user);

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNotNull($this->em()->find(User::class, $user->getId()));
    }

    public function testASessionWithoutARecentSignInIsSentBackToSignIn(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        $problem = $this->api($this->client, 'DELETE', '/api/web/me', ['password' => 'password']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNotNull($this->em()->find(User::class, $user->getId()));
    }

    /**
     * Deleting a user must leave nothing of theirs behind: every table that points at `user` either
     * goes with it or lets go of it, in the database itself.
     */
    public function testEveryReferenceToAUserIsReleasedByTheDatabase(): void
    {
        $dangling = [];
        foreach ($this->em()->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationMappings() as $mapping) {
                if (User::class !== $mapping->targetEntity || !($mapping instanceof ManyToOneAssociationMapping || $mapping instanceof OneToOneOwningSideMapping)) {
                    continue;
                }
                foreach ($mapping->joinColumns as $column) {
                    if (!\in_array(strtoupper((string) $column->onDelete), ['CASCADE', 'SET NULL'], true)) {
                        $dangling[] = $metadata->getName().'::$'.$mapping->fieldName;
                    }
                }
            }
        }

        self::assertSame([], $dangling);
    }

    private function signIn(): User
    {
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
