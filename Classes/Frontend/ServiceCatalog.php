<?php

declare(strict_types=1);

namespace Mignuti\Consent\Frontend;

use Mignuti\Consent\Log\UnclassifiedRepository;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Builds the data of the dialog tabs "Details" and "About cookies" (services per category with their cookies and
 * storage items) from the built-in catalog Resources/Private/Data/services.json, the selected catalog keys, the
 * own services of the site and the names assigned in the backend module. The result is written once as a static
 * JSON file to typo3temp/assets/mignuti_consent/ (name = content hash) and fetched by the browser only when the
 * dialog is opened, so the first page load stays small.
 */
final class ServiceCatalog
{
    public const CATEGORIES = ['necessary', 'preferences', 'statistics', 'marketing'];
    private const TYPES = ['cookie', 'localStorage', 'sessionStorage'];
    private const SHORT_TYPES = ['c' => 'cookie', 'l' => 'localStorage', 's' => 'sessionStorage'];
    private const MAX_CUSTOM = 50;
    private const MAX_COOKIES = 60;

    public const LABELS = [
        'de' => [
            'intro' => 'Hier sehen Sie, welche Dienste wir je Kategorie einsetzen und welche Cookies und Speichereinträge sie verwenden.',
            'provider' => 'Anbieter',
            'purpose' => 'Zweck',
            'country' => 'Drittland',
            'dpf' => 'der Anbieter gibt an, unter dem EU-US Data Privacy Framework zertifiziert zu sein (zur Information)',
            'privacy' => 'Datenschutz',
            'privacyLink' => 'Datenschutzerklärung des Anbieters',
            'cookies' => 'Cookies und Speicher',
            'noCookies' => 'Keine Cookies oder Speichereinträge angegeben.',
            'cookieDoc' => 'Cookie-Informationen des Anbieters',
            'perProvider' => 'laut Anbieter',
            'notStated' => 'nicht angegeben',
            'none' => 'In dieser Kategorie setzen wir keine Dienste ein.',
            'types' => ['cookie' => 'Cookie', 'localStorage' => 'Local Storage', 'sessionStorage' => 'Session Storage'],
        ],
        'en' => [
            'intro' => 'This shows which services we use in each category and which cookies and storage items they use.',
            'provider' => 'Provider',
            'purpose' => 'Purpose',
            'country' => 'Third country',
            'dpf' => 'the provider states that it is certified under the EU-US Data Privacy Framework (for information)',
            'privacy' => 'Privacy',
            'privacyLink' => 'Privacy policy of the provider',
            'cookies' => 'Cookies and storage',
            'noCookies' => 'No cookies or storage items listed.',
            'cookieDoc' => 'Cookie information of the provider',
            'perProvider' => 'per provider',
            'notStated' => 'not stated',
            'none' => 'We use no services in this category.',
            'types' => ['cookie' => 'Cookie', 'localStorage' => 'Local Storage', 'sessionStorage' => 'Session Storage'],
        ],
    ];

    /** @var array<string, mixed>|null */
    private static ?array $catalog = null;

    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        if (self::$catalog === null) {
            $file = GeneralUtility::getFileAbsFileName('EXT:mignuti_consent/Resources/Private/Data/services.json');
            $data = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $list = \is_array($data) && \is_array($data['services'] ?? null) ? $data['services'] : [];
            // Platform entries of other systems (e.g. WordPress core cookies) are not offered here.
            self::$catalog = array_filter($list, static fn ($s): bool => \is_array($s) && (($s['platform'] ?? 'typo3') === 'typo3'));
        }

        return self::$catalog;
    }

    /**
     * Catalog keys from the setting (site settings: list, constants: comma separated string).
     *
     * @param mixed $value
     * @return list<string>
     */
    public static function keys($value): array
    {
        return self::parse($value)['keys'];
    }

    /**
     * Parses the service list: "key" or "key:category" (category overrides the catalog value, e.g. "gtm:marketing"
     * when GTM only loads with marketing consent). Unknown keys are skipped, invalid categories fall back to the
     * catalog value; both are returned as warnings (logged, shown in the backend module).
     *
     * @param mixed $value list (site settings) or comma separated string (constants)
     * @return array{keys: list<string>, cats: array<string, string>, warnings: list<array{0: string, 1: string, 2: string}>}
     */
    public static function parse($value): array
    {
        $list = \is_array($value) ? $value : preg_split('/[\s,;]+/', (string) preg_replace('/\s*:\s*/', ':', (string) $value));
        $out = ['keys' => [], 'cats' => [], 'warnings' => []];
        foreach ($list ?: [] as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            $parts = array_map('trim', explode(':', $entry, 2));
            $k = strtolower($parts[0]);
            if ($k === 'mignuti_consent') {
                continue;
            }
            if (!isset(self::catalog()[$k])) {
                $out['warnings'][] = [$entry, 'key', ''];
                continue;
            }
            if (!\in_array($k, $out['keys'], true)) {
                $out['keys'][] = $k;
            }
            if (isset($parts[1]) && $parts[1] !== '') {
                $cat = strtolower($parts[1]);
                if (\in_array($cat, self::CATEGORIES, true)) {
                    $out['cats'][$k] = $cat;
                } else {
                    $out['warnings'][] = [$entry, 'category', (string) (self::catalog()[$k]['category'] ?? 'marketing')];
                }
            }
        }

        return $out;
    }

    /**
     * Own services from JSON or YAML. Every value is validated; invalid entries are skipped.
     *
     * @return list<array<string, mixed>>
     */
    public static function custom(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $data = json_decode($text, true);
        if (!\is_array($data) && class_exists(\Symfony\Component\Yaml\Yaml::class)) {
            try {
                $data = \Symfony\Component\Yaml\Yaml::parse($text);
            } catch (\Throwable $e) {
                $data = null;
            }
        }
        if (!\is_array($data)) {
            return [];
        }
        if (isset($data['name'])) {
            $data = [$data];
        }
        $out = [];
        foreach (\array_slice(array_values($data), 0, self::MAX_CUSTOM) as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $name = self::str($row['name'] ?? '', 100);
            $cat = (string) ($row['category'] ?? '');
            if ($name === '' || !\in_array($cat, self::CATEGORIES, true)) {
                continue;
            }
            $cookies = [];
            foreach (\array_slice(\is_array($row['cookies'] ?? null) ? $row['cookies'] : [], 0, self::MAX_COOKIES) as $c) {
                if (\is_string($c)) {
                    $p = array_map('trim', explode('|', $c));
                    $c = ['name' => $p[0] ?? '', 'type' => $p[1] ?? 'cookie', 'duration' => $p[2] ?? '', 'purpose' => $p[3] ?? ''];
                }
                if (!\is_array($c)) {
                    continue;
                }
                $cn = self::cookieName((string) ($c['name'] ?? ''));
                if ($cn === '') {
                    continue;
                }
                $type = (string) ($c['type'] ?? 'cookie');
                $cookies[] = [$cn, \in_array($type, self::TYPES, true) ? $type : 'cookie', self::str($c['duration'] ?? '', 80), self::str($c['purpose'] ?? '', 300)];
            }
            $out[] = [
                'key' => self::customKey($name),
                'category' => $cat,
                'n' => $name,
                'p' => self::str($row['provider'] ?? '', 200),
                'u' => self::str($row['purpose'] ?? '', 500),
                'l' => self::url((string) ($row['privacy'] ?? '')),
                'd' => self::url((string) ($row['cookieDoc'] ?? '')),
                'x' => self::str($row['country'] ?? '', 60),
                'f' => !empty($row['dpf']),
                'k' => $cookies,
            ];
        }

        return $out;
    }

    public static function customKey(string $name): string
    {
        return 'c_' . substr(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)) ?? '', 0, 40);
    }

    /**
     * Services that can be chosen in the backend module when assigning an unclassified name.
     *
     * @param array<string, mixed> $s settings (keys: services, custom)
     * @return array<string, string> key => name
     */
    public static function choices(array $s): array
    {
        $out = ['mignuti_consent' => 'Mignuti Consent'];
        foreach (self::keys($s['services'] ?? []) as $k) {
            $out[$k] = (string) self::catalog()[$k]['name'];
        }
        foreach (self::custom((string) ($s['custom'] ?? '')) as $c) {
            $out[$c['key']] = $c['n'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $s validated settings of Renderer::settings()
     * @return array<string, mixed>
     */
    public static function payload(array $s, string $site): array
    {
        $lang = $s['lang'] === 'de' ? 'de' : 'en';
        $t = $s['texts'];
        $enabled = ['necessary' => true, 'preferences' => $s['cats'][0] === '1', 'statistics' => $s['cats'][1] === '1', 'marketing' => $s['cats'][2] === '1'];
        [$assigned, $known] = self::assignments($site);

        $byCat = array_fill_keys(self::CATEGORIES, []);
        $catalog = self::catalog();
        // Catalog services a name was assigned to in the backend module count as "in use" as well.
        $parsed = self::parse($s['services']);
        self::warn($parsed['warnings'], $site);
        $keys = array_values(array_unique(array_merge(['mignuti_consent'], $parsed['keys'], self::keys(array_keys($assigned)))));
        foreach ($keys as $key) {
            if (!isset($catalog[$key])) {
                continue;
            }
            $e = $catalog[$key];
            $cat = $parsed['cats'][$key] ?? (string) ($e['category'] ?? 'marketing');
            $cookies = [];
            foreach (\is_array($e['cookies'] ?? null) ? $e['cookies'] : [] as $c) {
                if ($key === 'mignuti_consent' && $c['name'] === 'mignuti_consent_scan' && !$s['unclassified']) {
                    continue;
                }
                $cookies[] = [
                    (string) $c['name'],
                    (string) $c['type'],
                    str_replace('{days}', (string) $s['days'], self::lang($c['duration'] ?? '', $lang)),
                    self::lang($c['purpose'] ?? '', $lang),
                ];
            }
            $byCat[$cat][] = [
                'key' => $key,
                'n' => (string) $e['name'],
                'p' => self::lang($e['provider'] ?? '', $lang),
                'u' => self::lang($e['purpose'] ?? '', $lang),
                'l' => self::url((string) ($e['privacy'] ?? '')),
                'd' => self::url((string) ($e['cookieDoc'] ?? '')),
                'x' => (string) ($e['country'] ?? ''),
                'f' => !empty($e['dpf']),
                'k' => $cookies,
            ];
        }
        foreach (self::custom($s['custom']) as $c) {
            $cat = $c['category'];
            unset($c['category']);
            $byCat[$cat][] = $c;
        }

        $cats = [];
        foreach (self::CATEGORIES as $cat) {
            if (!$enabled[$cat]) {
                continue;
            }
            $services = [];
            foreach ($byCat[$cat] as $svc) {
                foreach ($assigned[$svc['key']] ?? [] as [$name, $type]) {
                    $svc['k'][] = [$name, $type, self::LABELS[$lang]['notStated'], ''];
                }
                unset($svc['key']);
                $services[] = $svc;
            }
            $cats[] = ['id' => $cat, 'label' => $t[$cat . 'Label'], 'desc' => $t[$cat . 'Desc'], 'services' => $services];
        }

        return ['t' => self::LABELS[$lang], 'cats' => $cats, 'about' => $t['aboutText'], 'known' => $known];
    }

    /** Only absolute http(s) URLs (links in the dialog). */
    public static function url(string $url): string
    {
        $url = trim($url);

        return preg_match('#^https?://[^\s"<>]+$#i', $url) === 1 ? mb_substr($url, 0, 500) : '';
    }

    /**
     * URL of the static JSON file with the payload (written on first use, name = hash of the content).
     *
     * @param array<string, mixed> $s
     */
    public static function fileUrl(array $s, string $site): string
    {
        try {
            $json = json_encode(self::payload($s, $site), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            if (!\is_string($json)) {
                return '';
            }
            $rel = 'typo3temp/assets/mignuti_consent/services-' . substr(hash('sha256', $json), 0, 20) . '.json';
            $abs = Environment::getPublicPath() . '/' . $rel;
            if (!is_file($abs)) {
                $error = GeneralUtility::writeFileToTypo3tempDir($abs, $json);
                if ($error !== null && $error !== '') {
                    return '';
                }
            }

            return PathUtility::getAbsoluteWebPath($abs);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Names assigned to services (shown in their list) and ignored names (not reported again).
     *
     * @return array{0: array<string, list<array{0: string, 1: string}>>, 1: list<string>}
     */
    private static function assignments(string $site): array
    {
        $assigned = [];
        $known = [];
        try {
            foreach (GeneralUtility::makeInstance(UnclassifiedRepository::class)->decided($site) as $r) {
                if ((int) $r['status'] === UnclassifiedRepository::IGNORED) {
                    $known[] = (string) $r['name'];
                } else {
                    $assigned[(string) $r['service']][] = [(string) $r['name'], self::SHORT_TYPES[(string) $r['type']] ?? 'cookie'];
                }
            }
        } catch (\Throwable $e) {
            // Table not created yet (database not updated): no assignments.
        }

        return [$assigned, $known];
    }

    /**
     * Logs invalid entries of the service list (level warning).
     *
     * @param list<array{0: string, 1: string, 2: string}> $warnings
     */
    private static function warn(array $warnings, string $site): void
    {
        if ($warnings === []) {
            return;
        }
        try {
            $logger = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Log\LogManager::class)->getLogger(__CLASS__);
            foreach ($warnings as [$entry, $kind, $fallback]) {
                $logger->warning($kind === 'key'
                    ? sprintf('Mignuti Consent (site "%s"): unknown service "%s" in the setting "services" – ignored.', $site, $entry)
                    : sprintf('Mignuti Consent (site "%s"): invalid category in "%s" – catalog value "%s" is used. Allowed: %s.', $site, $entry, $fallback, implode(', ', self::CATEGORIES)));
            }
        } catch (\Throwable $e) {
        }
    }

    /** @param mixed $v */
    private static function lang($v, string $lang): string
    {
        if (\is_array($v)) {
            return (string) ($v[$lang] ?? $v['en'] ?? '');
        }

        return (string) $v;
    }

    /** @param mixed $v */
    private static function str($v, int $max): string
    {
        $v = \is_scalar($v) ? trim((string) $v) : '';
        $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '';

        return mb_substr($v, 0, $max);
    }

    public static function cookieName(string $name): string
    {
        $name = trim($name);

        return preg_match('/^[\x21-\x7E]{1,100}$/', $name) === 1 && strpbrk($name, ';,="\\<>') === false ? $name : '';
    }
}
