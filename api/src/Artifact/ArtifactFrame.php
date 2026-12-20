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

    // the source is data for Mermaid, never markup of this page. The drawing fills the frame, whatever size the
    // canvas around it gives it, and tells that canvas how large it came out: two numbers, read as such
    private static function diagram(string $source, bool $dark): string
    {
        $escaped = htmlspecialchars($source, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5, 'UTF-8');
        $background = $dark ? '#17181a' : '#ffffff';
        $ink = $dark ? '#e5e5e5' : '#1a1a1a';
        $look = json_encode([
            'darkMode' => $dark,
            'background' => $background,
            'fontFamily' => 'system-ui, -apple-system, "Segoe UI", sans-serif',
            'fontSize' => '15px',
            'primaryColor' => $dark ? '#12302d' : '#e6f6f3',
            'primaryBorderColor' => $dark ? '#2dd4bf' : '#0f766e',
            'primaryTextColor' => $ink,
            'lineColor' => $dark ? '#9e9ea4' : '#64646a',
            'secondaryColor' => $dark ? '#232326' : '#f4f4f5',
            'tertiaryColor' => $dark ? '#1c1c1e' : '#fafafa',
        ], \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT);
        $library = self::LIBRARY_PATH.'mermaid.js';

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <style>
            html, body { margin: 0; height: 100%; overflow: hidden; background: {$background}; color: {$ink}; font: 14px/1.5 system-ui, sans-serif; }
            #diagram { width: 100%; height: 100%; }
            #diagram svg { display: block; width: 100% !important; height: 100% !important; max-width: none !important; }
            #error { box-sizing: border-box; height: 100%; margin: 0; padding: 24px; overflow: auto; white-space: pre-wrap; font-family: ui-monospace, monospace; font-size: 13px; }
            </style>
            </head>
            <body>
            <pre id="source" hidden>{$escaped}</pre>
            <div id="diagram"></div>
            <pre id="error" hidden></pre>
            <script src="{$library}"></script>
            <script>
            (async () => {
              const tell = (size) => parent.postMessage(Object.assign({ ada: 'diagram' }, size), '*');
              const fail = (message) => {
                document.getElementById('diagram').hidden = true;
                const box = document.getElementById('error');
                box.textContent = message;
                box.hidden = false;
                tell({ error: true });
              };
              if (!window.mermaid) { fail('The diagram renderer could not be loaded.'); return; }
              try {
                mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: 'base', themeVariables: {$look} });
                const { svg } = await mermaid.render('graph', document.getElementById('source').textContent);
                const host = document.getElementById('diagram');
                host.innerHTML = svg;
                // the margin is part of the drawing, so it scales with it
                const box = host.querySelector('svg').viewBox.baseVal;
                box.x -= 24; box.y -= 24; box.width += 48; box.height += 48;
                tell({ width: box.width, height: box.height });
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
