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

namespace App\Tests\Media;

use App\Entity\Conversation;
use App\Media\SpeechCache;
use App\Message\PurgeSpeechCache;
use App\MessageHandler\PurgeSpeechCacheHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class SpeechCacheTest extends TestCase
{
    use MediaTestHelpers;

    private string $dir;
    private SpeechCache $cache;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_speech_'.uniqid();
        $this->cache = new SpeechCache($this->dir, new Filesystem());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testAReadingIsFoundByItsMessageAndKey(): void
    {
        $conversation = new Conversation();
        $key = $this->cache->key('Bonjour', 'tts');

        self::assertNull($this->cache->find($conversation, 7, $key));
        $this->cache->write($conversation, 7, $key, self::mp3(), 'audio/mpeg');

        $path = $this->cache->find($conversation, 7, $key);
        self::assertNotNull($path);
        self::assertStringEndsWith('/speech/'.$conversation->getUuid()->toRfc4122().'/7-'.$key.'.mp3', $path);
        self::assertSame('audio/mpeg', SpeechCache::mimeOf($path));
        // another answer, another text, another voice, another conversation
        self::assertNull($this->cache->find($conversation, 8, $key));
        self::assertNull($this->cache->find($conversation, 7, $this->cache->key('Bonsoir', 'tts')));
        self::assertNotSame($key, $this->cache->key('Bonjour', 'other'));
        self::assertNull($this->cache->find(new Conversation(), 7, $key));
    }

    public function testAKeyIsNeverAPath(): void
    {
        $conversation = new Conversation();
        $this->cache->write($conversation, 7, $this->cache->key('a', 'b'), self::mp3(), 'audio/mpeg');

        self::assertNull($this->cache->find($conversation, 7, '../'.$conversation->getUuid()->toRfc4122().'/7-'.$this->cache->key('a', 'b')));
    }

    public function testAConversationTakesItsReadingsWithIt(): void
    {
        $gone = new Conversation();
        $kept = new Conversation();
        $key = $this->cache->key('a', 'b');
        $this->cache->write($gone, 1, $key, self::mp3(), 'audio/mpeg');
        $this->cache->write($kept, 1, $key, self::mp3(), 'audio/mpeg');

        $this->cache->forget($gone);

        self::assertNull($this->cache->find($gone, 1, $key));
        self::assertNotNull($this->cache->find($kept, 1, $key));
    }

    public function testReadingsOlderThanAnHourArePurged(): void
    {
        $old = new Conversation();
        $recent = new Conversation();
        $key = $this->cache->key('a', 'b');
        $this->cache->write($old, 1, $key, self::mp3(), 'audio/mpeg');
        $this->cache->write($recent, 1, $key, self::mp3(), 'audio/mpeg');
        touch((string) $this->cache->find($old, 1, $key), time() - SpeechCache::LIFETIME - 60);

        new PurgeSpeechCacheHandler($this->cache, new MockClock(), new NullLogger())(new PurgeSpeechCache());

        self::assertNull($this->cache->find($old, 1, $key));
        self::assertDirectoryDoesNotExist($this->dir.'/speech/'.$old->getUuid()->toRfc4122());
        self::assertNotNull($this->cache->find($recent, 1, $key));
    }

    public function testPurgingAnInstanceThatNeverReadAloudDoesNothing(): void
    {
        self::assertSame(0, $this->cache->purge(time()));
    }
}
