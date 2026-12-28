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

namespace App\Media;

use App\Entity\Conversation;
use App\Enum\MediaKind;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * An answer read aloud, kept for an hour so that listening again is not a second paid call:
 * <dir>/speech/<conversation uuid>/<message id>-<key>.<ext>. A copy of private content, so it is short-lived,
 * leaves with its conversation, and is neither a GeneratedMedia (nothing in the library) nor counted in the
 * storage. Nothing under <dir> is served by the web server: SpeechController checks the owner first.
 */
final readonly class SpeechCache
{
    public const int LIFETIME = 3600;

    public function __construct(
        #[Autowire('%ada.media_dir%')]
        private string $dir,
        private Filesystem $filesystem,
    ) {
    }

    // the text as it is spoken and the model that speaks it: an edited answer or another voice is another file
    public function key(string $text, string $model): string
    {
        return substr(hash('sha256', $model."\0".$text), 0, 32);
    }

    public function find(Conversation $conversation, int $messageId, string $key): ?string
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return null;
        }

        foreach (MediaKind::Audio->extensions() as $extension) {
            $path = \sprintf('%s/%d-%s.%s', $this->folder($conversation), $messageId, $key, $extension);
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public function write(Conversation $conversation, int $messageId, string $key, string $bytes, string $mime): void
    {
        $this->filesystem->dumpFile(\sprintf('%s/%d-%s.%s', $this->folder($conversation), $messageId, $key, MediaKind::extensionForMime($mime)), $bytes);
    }

    public function forget(Conversation $conversation): void
    {
        $this->filesystem->remove($this->folder($conversation));
    }

    /**
     * @return int how many files were removed
     */
    public function purge(int $now): int
    {
        $removed = 0;
        foreach (glob($this->root().'/*', \GLOB_ONLYDIR) ?: [] as $folder) {
            foreach (glob($folder.'/*') ?: [] as $file) {
                if ($now - (int) filemtime($file) >= self::LIFETIME) {
                    $this->filesystem->remove($file);
                    ++$removed;
                }
            }
            if ([] === (glob($folder.'/*') ?: [])) {
                $this->filesystem->remove($folder);
            }
        }

        return $removed;
    }

    public static function mimeOf(string $path): string
    {
        return array_flip(MediaKind::Audio->extensions())[pathinfo($path, \PATHINFO_EXTENSION)] ?? 'application/octet-stream';
    }

    private function folder(Conversation $conversation): string
    {
        return $this->root().'/'.$conversation->getUuid()->toRfc4122();
    }

    private function root(): string
    {
        return rtrim($this->dir, '/').'/speech';
    }
}
