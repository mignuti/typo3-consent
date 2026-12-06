<?php

declare(strict_types=1);

namespace Mignuti\Consent\Frontend;

/**
 * Colour tokens for banner, dialog and floating button with automatic contrast correction
 * (WCAG 1.4.3: 4.5:1 for text, 1.4.11: 3:1 for outlines). Port of Mignuti_Consent_Ci (WordPress).
 */
final class Ci
{
    public const SCHEMES = ['light', 'dark', 'auto'];
    public const LAYOUTS = ['bar', 'box'];
    public const RADII = ['sharp' => 0, 'soft' => 6, 'round' => 14];

    private const LIGHT = ['bg' => '#ffffff', 'text' => '#1a1a1a', 'muted' => '#55605c', 'line' => '#dedede'];
    private const DARK = ['bg' => '#1c1d1f', 'text' => '#f2f2f2', 'muted' => '#b5bcb9', 'line' => '#3a3c3f'];

    /**
     * CSS custom properties for one palette ("light" or "dark").
     *
     * @return array<string, string>
     */
    public static function vars(string $accent, string $palette, int $radius): array
    {
        $p = $palette === 'dark' ? self::DARK : self::LIGHT;
        $accent = self::hex($accent);
        $fill = self::fill($accent);

        return [
            '--mc-radius' => $radius . 'px',
            '--mc-accent' => $fill,
            '--mc-on-accent' => self::on($fill),
            '--mc-bg' => $p['bg'],
            '--mc-text' => $p['text'],
            '--mc-muted' => $p['muted'],
            '--mc-line' => $p['line'],
            '--mc-accent-text' => self::readable($accent, $p['bg']),
            '--mc-accent-line' => self::contrast($fill, $p['bg']) >= 3.0 ? $fill : self::readable($fill, $p['bg']),
        ];
    }

    /** Button fill: the accent, darkened until white or near-black text on it reaches 4.5:1. */
    public static function fill(string $hex): string
    {
        $rgb = self::rgb($hex);
        for ($i = 0; $i <= 20 && self::contrast(self::toHex($rgb), self::on(self::toHex($rgb))) < 4.5; $i++) {
            foreach ($rgb as $k => $c) {
                $rgb[$k] = (int) round($c * 0.9);
            }
        }

        return self::toHex($rgb);
    }

    /** White or near-black, whichever reads better on the given colour. */
    public static function on(string $hex): string
    {
        return self::contrast($hex, '#ffffff') >= self::contrast($hex, '#111111') ? '#ffffff' : '#111111';
    }

    /** Darken (light background) or lighten (dark background) until the colour reaches 4.5:1 as text. */
    public static function readable(string $hex, string $bg): string
    {
        $target = self::luminance($bg) > 0.5 ? [0, 0, 0] : [255, 255, 255];
        $rgb = self::rgb($hex);
        for ($i = 0; $i <= 20 && self::contrast(self::toHex($rgb), $bg) < 4.5; $i++) {
            foreach ($rgb as $k => $c) {
                $rgb[$k] = (int) round($c + ($target[$k] - $c) * 0.1);
            }
        }

        return self::toHex($rgb);
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Normalises to #rrggbb (fallback: petrol #0f6b5c). */
    public static function hex(string $hex): string
    {
        $hex = strtolower(trim($hex));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $hex, $m) === 1) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }

        return preg_match('/^#[0-9a-f]{6}$/', $hex) === 1 ? $hex : '#0f6b5c';
    }

    private static function luminance(string $hex): float
    {
        $l = 0.0;
        foreach ([0.2126, 0.7152, 0.0722] as $i => $w) {
            $c = self::rgb($hex)[$i] / 255;
            $c = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            $l += $w * $c;
        }

        return $l;
    }

    /** @return array<int, int> */
    private static function rgb(string $hex): array
    {
        $hex = ltrim(self::hex($hex), '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /** @param array<int, int> $rgb */
    private static function toHex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', max(0, min(255, $rgb[0])), max(0, min(255, $rgb[1])), max(0, min(255, $rgb[2])));
    }
}
