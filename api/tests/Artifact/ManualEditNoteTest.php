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

namespace App\Tests\Artifact;

use App\Ai\MessageSubmitter;
use App\Artifact\ArtifactWriter;
use App\Entity\ChatMessage;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ManualEditNoteTest extends KernelTestCase
{
    public function testTheNextMessageTellsTheModelOnceThatTheUserEditedAnArtifactByHand(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $writer = self::getContainer()->get(ArtifactWriter::class);
        $submitter = self::getContainer()->get(MessageSubmitter::class);
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $edited = $writer->create($user, ArtifactType::DOCUMENT, 'My "plan"', '# One', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        $untouched = $writer->create($user, ArtifactType::HTML, 'Page', '<p>x</p>', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        $elsewhere = $writer->create($user, ArtifactType::DOCUMENT, 'Elsewhere', '# x', ArtifactAuthor::ASSISTANT, conversation: ConversationFactory::createOne(['owner' => $user]));
        $writer->revise($edited, '# Two', ArtifactAuthor::USER);
        $writer->revise($elsewhere, '# y', ArtifactAuthor::USER);

        $submitter->appendMessage((int) $conversation->getId(), 'Add a section', $user->getId(), 'private');
        $submitter->appendMessage((int) $conversation->getId(), 'And another', $user->getId(), 'private');

        $messages = $em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation->getId()], ['id' => 'ASC']);
        self::assertCount(2, $messages);
        // what the user wrote is stored and shown untouched
        self::assertSame('Add a section', $messages[0]->getContent());
        $told = $messages[0]->getModelContent();
        self::assertStringStartsWith("Add a section\n\n[Note from Ada, not written by the user:", $told);
        self::assertStringContainsString(\sprintf('- "My \'plan\'" (id %s), now at version 2', $edited->getUuid()->toRfc4122()), $told);
        self::assertStringContainsString('artifact_read', $told);
        self::assertStringNotContainsString($untouched->getUuid()->toRfc4122(), $told);
        self::assertStringNotContainsString($elsewhere->getUuid()->toRfc4122(), $told);
        // said once: the next message is the user's words alone
        self::assertSame('And another', $messages[1]->getModelContent());
    }

    public function testAPublicTierIsNotToldAboutAPrivateArtifactWhichWaitsForATierThatMayReadIt(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $writer = self::getContainer()->get(ArtifactWriter::class);
        $submitter = self::getContainer()->get(MessageSubmitter::class);
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $secret = $writer->create($user, ArtifactType::DOCUMENT, 'Payslip', '# One', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        $open = $writer->create($user, ArtifactType::DOCUMENT, 'Recipe', '# One', ArtifactAuthor::ASSISTANT, PrivacyLevel::PUBLIC, $conversation);
        $writer->revise($secret, '# Two', ArtifactAuthor::USER);
        $writer->revise($open, '# Two', ArtifactAuthor::USER);

        $submitter->appendMessage((int) $conversation->getId(), 'Go on', $user->getId(), 'fast');
        $submitter->appendMessage((int) $conversation->getId(), 'Go on', $user->getId(), 'private');

        [$public, $private] = $em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation->getId()], ['id' => 'ASC']);
        self::assertStringContainsString('Recipe', $public->getModelContent());
        self::assertStringNotContainsString('Payslip', $public->getModelContent());
        self::assertStringNotContainsString($secret->getUuid()->toRfc4122(), $public->getModelContent());
        self::assertStringContainsString('Payslip', $private->getModelContent());
        self::assertStringNotContainsString('Recipe', $private->getModelContent());
    }

    public function testAnAssistantVersionOnTopOfTheEditLeavesNothingToTell(): void
    {
        $writer = self::getContainer()->get(ArtifactWriter::class);
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $artifact = $writer->create($user, ArtifactType::DOCUMENT, 'Plan', '# One', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        $writer->revise($artifact, '# Two', ArtifactAuthor::USER);
        self::assertTrue($artifact->hasUserEditPending());

        $writer->revise($artifact, '# Three', ArtifactAuthor::ASSISTANT);

        self::assertFalse($artifact->hasUserEditPending());
    }
}
