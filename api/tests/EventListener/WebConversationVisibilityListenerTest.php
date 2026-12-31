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

namespace App\Tests\EventListener;

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Enum\AttachmentKind;
use App\Enum\ConversationSurface;
use App\EventListener\WebConversationVisibilityListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class WebConversationVisibilityListenerTest extends TestCase
{
    /**
     * @param \Closure(Conversation): object $argument
     */
    #[DataProvider('whatARouteMayBeHanded')]
    public function testAHiddenTerminalConversationIsNotFoundWhateverLeadsToIt(\Closure $argument): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('/api/web/anything/1', $argument($this->terminal()));
    }

    #[DataProvider('whatARouteMayBeHanded')]
    public function testAnEscapedPathIsReadAsTheRouterReadsIt(\Closure $argument): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('/api/%77eb/anything/1', $argument($this->terminal()));
    }

    /**
     * @return iterable<string, array{\Closure(Conversation): object}>
     */
    public static function whatARouteMayBeHanded(): iterable
    {
        $message = static fn (Conversation $c): ChatMessage => (new ChatMessage())->setConversation($c);

        yield 'the conversation' => [static fn (Conversation $c): object => $c];
        yield 'one of its messages' => [$message];
        yield 'a file of one of its messages' => [static fn (Conversation $c): object => new MessageAttachment(new User(), $message($c), AttachmentKind::cases()[0], 'text/plain', 1, 'notes.md')];
    }

    public function testEverythingElseGoesThrough(): void
    {
        $this->dispatch('/api/web/conversations/x', $this->terminal()->setWebVisible(true));
        $this->dispatch('/api/web/conversations/x', new Conversation());
        $this->dispatch('/api/web/conversations/x', (new Conversation())->setSurface(ConversationSurface::DIRECT));
        // the terminal's own API reads its conversations
        $this->dispatch('/api/cli/conversations/x', $this->terminal());

        $this->expectNotToPerformAssertions();
    }

    private function terminal(): Conversation
    {
        return (new Conversation())->setSurface(ConversationSurface::CLI);
    }

    private function dispatch(string $path, object $argument): void
    {
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static fn () => null, ['first', $argument], Request::create($path), HttpKernelInterface::MAIN_REQUEST);

        (new WebConversationVisibilityListener())->onControllerArguments($event);
    }
}
