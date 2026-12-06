<?php

declare(strict_types=1);

namespace Mignuti\Consent\Scan;

/**
 * Finds catalog services and other third-party hosts in the HTML of a page (site scan, WORD-124). Framework-free;
 * the same rules as the WordPress plugin (field "detect" of Resources/Private/Data/services.json): hosts (host or
 * host/path prefix, subdomains included) and regex patterns against the raw HTML.
 */
final class Detector
{
    private const KNOWN = [
        'fonts.googleapis.com' => 'Google Fonts',
        'fonts.gstatic.com' => 'Google Fonts',
        'gravatar.com' => 'Gravatar',
        'use.typekit.net' => 'Adobe Fonts',
        'use.fontawesome.com' => 'Font Awesome',
        'cdnjs.cloudflare.com' => 'cdnjs (Cloudflare)',
        'cdn.jsdelivr.net' => 'jsDelivr',
        'unpkg.com' => 'unpkg',
        'code.jquery.com' => 'jQuery CDN',
        'www.google.com' => 'Google (reCAPTCHA?)',
        'www.gstatic.com' => 'Google (reCAPTCHA?)',
        'consent.cookiebot.com' => 'Cookiebot',
        'consentcdn.cookiebot.com' => 'Cookiebot',
    ];

    /**
     * @param array<string, array{hosts: list<string>, patterns: list<string>}> $rules
     */
    public function __construct(private readonly array $rules, private readonly string $selfHost)
    {
    }

    /**
     * Rules from the catalog.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, array{hosts: list<string>, patterns: list<string>}>
     */
    public static function rules(array $catalog): array
    {
        $out = [];
        foreach ($catalog as $key => $entry) {
            $d = $entry['detect'] ?? null;
            if (!\is_array($d)) {
                continue;
            }
            $out[(string) $key] = [
                'hosts' => array_values(array_map(static fn ($h): string => strtolower((string) $h), (array) ($d['hosts'] ?? []))),
                'patterns' => array_values(array_map('strval', (array) ($d['patterns'] ?? []))),
            ];
        }

        return $out;
    }

    /**
     * @return array{services: array<string, string>, hosts: array<string, string>} key => evidence, host => label
     */
    public function detect(string $html): array
    {
        $self = (string) preg_replace('/^www\./', '', strtolower($this->selfHost));
        $services = [];
        $hosts = [];
        $pending = [];
        foreach (self::resourceUrls($html) as $url) {
            $host = strtolower((string) parse_url($url, \PHP_URL_HOST));
            if ($host === '' || $host === $self || str_ends_with($host, '.' . $self)) {
                continue;
            }
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $matched = false;
            $owned = false;
            foreach ($this->rules as $key => $rule) {
                foreach ($rule['hosts'] as $needle) {
                    $parts = explode('/', $needle, 2);
                    $np = isset($parts[1]) ? '/' . $parts[1] : '';
                    if ($host !== $parts[0] && !str_ends_with($host, '.' . $parts[0])) {
                        continue;
                    }
                    $owned = true;
                    if ($np === '' || str_starts_with($path, $np)) {
                        $services[$key] ??= $host . $np;
                        $matched = true;
                        break;
                    }
                }
            }
            if (!$matched && $owned) {
                $pending[$host][] = $url;
            } elseif (!$matched) {
                $hosts[$host] = self::label($host);
            }
        }
        foreach ($this->rules as $key => $rule) {
            if (isset($services[$key])) {
                continue;
            }
            foreach ($rule['patterns'] as $pattern) {
                if (@preg_match(self::re($pattern), $html, $m) === 1) {
                    $services[$key] = mb_substr($m[0], 0, 80);
                    break;
                }
            }
        }
        // A URL on a catalog host that no pattern of a found service explains stays an unknown host.
        foreach ($pending as $host => $urls) {
            foreach ($urls as $url) {
                $explained = false;
                foreach (array_keys($services) as $key) {
                    foreach ($this->rules[$key]['patterns'] as $pattern) {
                        if (@preg_match(self::re($pattern), $url) === 1) {
                            $explained = true;
                            break 2;
                        }
                    }
                }
                if (!$explained) {
                    $hosts[$host] = self::label($host);
                    break;
                }
            }
        }

        return ['services' => $services, 'hosts' => $hosts];
    }

    /**
     * Absolute URLs the page loads: src/href/data of embedding tags (not <a>), original URLs kept in placeholders
     * (data-src, data-mc-src, data-embed-src) and @import / url() in style blocks.
     *
     * @return list<string>
     */
    public static function resourceUrls(string $html): array
    {
        $urls = [];
        if (preg_match_all('#<(?:script|iframe|frame|link|img|source|video|audio|embed|object|track|input)\b[^>]*>#i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match_all('#\s(?:src|href|data|poster|data-src|data-mc-src|data-mignuti-src|data-embed-src|data-cookieblock-src)\s*=\s*(["\'])(.*?)\1#is', $tag, $m)) {
                    array_push($urls, ...$m[2]);
                }
            }
        }
        if (preg_match_all('#\sdata-(?:embed-src|mc-src|mignuti-src|cookieblock-src)\s*=\s*(["\'])(.*?)\1#is', $html, $m)) {
            array_push($urls, ...$m[2]);
        }
        if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $styles)) {
            foreach ($styles[1] as $css) {
                if (preg_match_all('#(?:@import\s+(?:url\()?|url\()\s*["\']?((?:https?:)?//[^"\')\s]+)#i', $css, $m)) {
                    array_push($urls, ...$m[1]);
                }
            }
        }
        $out = [];
        foreach ($urls as $u) {
            $u = trim(html_entity_decode((string) $u, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
            if (str_starts_with($u, '//')) {
                $u = 'https:' . $u;
            }
            if (preg_match('#^https?://#i', $u) === 1) {
                $out[$u] = true;
            }
        }

        return array_keys($out);
    }

    private static function re(string $pattern): string
    {
        return '#' . str_replace('#', '\#', $pattern) . '#';
    }

    private static function label(string $host): string
    {
        foreach (self::KNOWN as $h => $label) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return $label;
            }
        }

        return '';
    }
}
