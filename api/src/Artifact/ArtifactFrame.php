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

namespace App\Artifact;

use App\Entity\ArtifactVersion;
use App\Enum\ArtifactType;
use Symfony\Component\HttpFoundation\Response;

/**
 * The document the isolated frame loads. What an artifact holds is written by a model, possibly under the
 * influence of a page it read: it runs with an opaque origin (no cookie, no API, no storage), reaches no
 * network at all, and loads only the scripts Ada serves under /artifact-lib/.
 */
final class ArtifactFrame
{
    public const string LIBRARY_PATH = '/artifact-lib/';

    public static function document(ArtifactVersion $version, bool $dark): string
    {
        return ArtifactType::DIAGRAM === $version->getArtifact()->getType()
            ? self::diagram($version->getContent(), $dark)
            : $version->getContent();
    }

    /**
     * @param string $origin the scheme and host the browser asked: an opaque origin has no 'self' to match
     */
    public static function respond(string $html, string $origin): Response
    {
        $response = new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8']);
        $response->headers->set('Content-Security-Policy', implode('; ', [
            'sandbox allow-scripts',
            "default-src 'none'",
            "script-src 'unsafe-inline' ".$origin.self::LIBRARY_PATH,
            "style-src 'unsafe-inline'",
            'img-src data: blob:',
            'font-src data:',
            'media-src data: blob:',
            "connect-src 'none'",
            // a peer connection is no fetch: connect-src does not hold it, and a STUN request carries what its host name says
            "webrtc 'block'",
            "form-action 'none'",
            "base-uri 'none'",
            "frame-ancestors 'self'",
        ]));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    // the source is data for Mermaid, never markup of this page
    private static function diagram(string $source, bool $dark): string
    {
        $escaped = htmlspecialchars($source, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5, 'UTF-8');
        $background = $dark ? '#17181a' : '#ffffff';
        $ink = $dark ? '#e8e8e6' : '#1c1c1a';
        $theme = $dark ? 'dark' : 'neutral';
        $library = self::LIBRARY_PATH.'mermaid.js';

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <style>
            html, body { margin: 0; min-height: 100%; background: {$background}; color: {$ink}; font: 14px/1.5 system-ui, sans-serif; }
            #diagram { display: flex; justify-content: center; padding: 24px; }
            #diagram svg { max-width: 100%; height: auto; }
            #error { margin: 24px; white-space: pre-wrap; font-family: ui-monospace, monospace; font-size: 13px; }
            </style>
            </head>
            <body>
            <pre id="source" hidden>{$escaped}</pre>
            <div id="diagram"></div>
            <pre id="error" hidden></pre>
            <script src="{$library}"></script>
            <script>
            (async () => {
              const fail = (message) => { const box = document.getElementById('error'); box.textContent = message; box.hidden = false; };
              if (!window.mermaid) { fail('The diagram renderer could not be loaded.'); return; }
              try {
                mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: '{$theme}' });
                const { svg } = await mermaid.render('graph', document.getElementById('source').textContent);
                document.getElementById('diagram').innerHTML = svg;
              } catch (error) {
                fail(String(error && error.message || error));
              }
            })();
            </script>
            </body>
            </html>
            HTML;
    }
}
