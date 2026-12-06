<?php

declare(strict_types=1);

namespace Mignuti\Consent\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Stream;

/**
 * Post-processes frontend HTML that contains Mignuti Consent output (runs on cached pages too):
 *  1. moves the Consent Mode defaults (Google, optional Microsoft UET: <script data-mig-top>) to the top of <head> (behind <meta charset>),
 *     before any other script,
 *  2. puts the current CSP nonce on the extension's scripts (data-mig-nonce → nonce="…"; TYPO3 12.4+),
 *  3. with the Cookiebot compatibility mode: removes the Cookiebot loader (uc.js), its preconnect/preload
 *     links, and replaces the cookie declaration script (cd.js) with the cookie table on the privacy page
 *     (template from Renderer::declarationTemplate, WORD-144), elsewhere with a "change settings" button,
 *  4. with originalLink: a plain link to the original below blocked YouTube/Vimeo/Google Maps iframes.
 * Pages without the markers are returned untouched.
 */
final class HtmlFilter implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        // Page fetch of the site scan (signed header): leave the HTML untouched so the scan sees everything.
        if (\Mignuti\Consent\Scan\Scanner::isScanRequest($request)) {
            // The unfiltered page must never land in a proxy or full-page cache (e.g. staticfilecache, Varnish).
            return $response->withHeader('Cache-Control', 'no-store, private');
        }
        if (!str_starts_with($response->getHeaderLine('Content-Type'), 'text/html')) {
            return $response;
        }
        $stream = $response->getBody();
        if (!$stream->isReadable() || $stream->getSize() === 0) {
            return $response;
        }
        $html = (string) $stream;
        if (!str_contains($html, ' data-mig-nonce')) {
            return $response;
        }

        if (preg_match('#(?:<script data-mig-top\b[^>]*>.*?</script>\n?)+#s', $html, $m, \PREG_OFFSET_CAPTURE) === 1) {
            $tag = rtrim($m[0][0]);
            $html = substr_replace($html, '', $m[0][1], \strlen($m[0][0]));
            // Behind <meta charset> if it is the first thing in <head> (charset must stay in the first 1024 bytes).
            $replacement = '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $tag);
            $count = 0;
            $html = preg_replace('#<head\b[^>]*>\s*<meta\s+charset=[^>]*>#i', $replacement, $html, 1, $count) ?? $html;
            if ($count === 0) {
                $html = preg_replace('#<head\b[^>]*>#i', $replacement, $html, 1) ?? $html;
            }
        }

        if (str_contains($html, 'id="mig-consent-config" data-mig-strip="1"')) {
            $html = preg_replace([
                '#<script\b[^>]*\bsrc=["\']https?://consent\.cookiebot\.(?:com|eu)/uc\.js[^"\']*["\'][^>]*>\s*</script>\s*#i',
                '#<link\b[^>]*\bhref=["\']https?://consent(?:cdn)?\.cookiebot\.(?:com|eu)[^"\']*["\'][^>]*>\s*#i',
            ], '', $html) ?? $html;
            // Cookie declaration: the cookie table from the privacy page template (Renderer::declarationTemplate),
            // otherwise a "change settings" button. The template is removed in any case.
            $declaration = '<p class="mig-consent-declaration" data-mc-declaration></p>';
            if (preg_match('#<template id="mig-consent-declaration">(.*?)</template>#s', $html, $tm) === 1) {
                $html = str_replace($tm[0], '', $html);
                if (trim($tm[1]) !== '') {
                    $declaration = $tm[1];
                }
            }
            $html = preg_replace_callback(
                '#<script\b[^>]*\bid=["\']CookieDeclaration["\'][^>]*>\s*</script>#i',
                static fn (): string => $declaration,
                $html,
                1
            ) ?? $html;
            // A second declaration on the same page (rare): button only.
            $html = preg_replace(
                '#<script\b[^>]*\bid=["\']CookieDeclaration["\'][^>]*>\s*</script>#i',
                '<p class="mig-consent-declaration" data-mc-declaration></p>',
                $html
            ) ?? $html;
        }

        if (preg_match('#id="mig-consent-config"[^>]*\bdata-mig-origlink="([^"]*)"#', $html, $m) === 1) {
            $html = $this->originalLinks($html, html_entity_decode($m[1], \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        }

        $nonce = $this->nonce($request);
        $html = str_replace(' data-mig-nonce', $nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, \ENT_QUOTES) . '"' : '', $html);

        $body = new Stream('php://temp', 'rw');
        $body->write($html);

        return $response->withBody($body)->withoutHeader('Content-Length');
    }

    /**
     * 4. Adds a plain link to the original after blocked YouTube/Vimeo/Google Maps iframes (WORD-122): usable without
     *    JavaScript, a real target for crawlers, no request to the provider before the click. It carries the opt-out
     *    class of the iframe's category, so the script hides it once that category is allowed.
     *
     * @param string $pattern "Open on %s" in the page language
     */
    private function originalLinks(string $html, string $pattern): string
    {
        if (substr_count($pattern, '%') !== 1 || !str_contains($pattern, '%s')) {
            return $html;
        }

        return preg_replace_callback(
            '#<iframe\b([^>]*\b(?:data-mignuti-src|data-cookieblock-src)=["\'](https://[^"\']+)["\'][^>]*)>(.*?)</iframe>#is',
            function (array $m) use ($pattern): string {
                $original = self::original(html_entity_decode($m[2], \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
                if ($original === null) {
                    return $m[0];
                }
                $category = 'marketing';
                if (preg_match('#\b(?:data-mignuti-consent|data-cookieconsent)=["\']([^"\']*)["\']#i', $m[1], $c) === 1) {
                    foreach (preg_split('#[\s,]+#', strtolower($c[1])) ?: [] as $cat) {
                        if (\in_array($cat, ['preferences', 'statistics', 'marketing'], true)) {
                            $category = $cat;
                            break;
                        }
                    }
                }
                $e = static fn (string $v): string => htmlspecialchars($v, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

                return $m[0] . '<p class="mig-consent-origlink mig-consent-optout-' . $category . '" data-nosnippet>'
                    . '<a href="' . $e($original[0]) . '" rel="noopener noreferrer">' . $e(sprintf($pattern, $original[1])) . '</a></p>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Watch page instead of the player (YouTube, Vimeo), Google Maps as is; other providers get no link.
     *
     * @return array{0: string, 1: string}|null URL and provider name
     */
    private static function original(string $src): ?array
    {
        if (preg_match('#^https://(?:www\.)?youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{6,})#', $src, $m) === 1) {
            return ['https://www.youtube.com/watch?v=' . $m[1], 'YouTube'];
        }
        if (preg_match('#^https://player\.vimeo\.com/video/(\d+)#', $src, $m) === 1) {
            return ['https://vimeo.com/' . $m[1], 'Vimeo'];
        }
        if (preg_match('#^https://(?:www\.|maps\.)?google\.[a-z.]+/maps(?:/embed)?\b#', $src) === 1) {
            return [$src, 'Google Maps'];
        }

        return null;
    }

    /**
     * CSP nonce of this request ('' without CSP). 13.4+/14: consumed as "static" = optional – the inline snippet is
     * allowed by its hash, so the extension never forces TYPO3 to send nonces (which would make pages
     * Cache-Control: no-store). If TYPO3 sends a nonce anyway, the released Cookiebot-style inline scripts get it.
     */
    private function nonce(ServerRequestInterface $request): string
    {
        $n = $request->getAttribute('nonce');
        if (!\is_object($n)) {
            return '';
        }
        try {
            if (\method_exists($n, 'consumeStatic')) {
                return (string) $n->consumeStatic();
            }
            if (\method_exists($n, 'consume')) {
                return (string) $n->consume();
            }
            if (property_exists($n, 'b64')) {
                return (string) $n->b64;
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }
}
