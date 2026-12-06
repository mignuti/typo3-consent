<?php

declare(strict_types=1);

namespace Mignuti\Consent\Import;

use Mignuti\Consent\Frontend\ServiceCatalog;
use Mignuti\Consent\Scan\Detector;
use Mignuti\Consent\Scan\Scanner;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Import from other consent tools (WORD-125): Cookiebot (the public configuration cc.js of a domain group, fetched
 * on the server) and sg_cookie_optin (its tables, also while the extension is not installed any more).
 * Services are mapped to catalog entries (name, provider host or the catalog detection rules on the script code);
 * everything else becomes an own service (setting "customServices"). The other tool is never changed.
 *
 * @license GPL-2.0-or-later
 */
final class Importer
{
    private const ALIASES = [
        'facebookpixel' => 'metapixel', 'metapixel' => 'metapixel', 'googletagmanager' => 'gtm', 'googleanalytics' => 'ga4',
        'googleanalytics4' => 'ga4', 'googleads' => 'gads', 'googlemaps' => 'gmaps', 'googlefonts' => 'gfonts',
        'googlerecaptcha' => 'recaptcha', 'recaptcha' => 'recaptcha', 'youtube' => 'youtube', 'vimeo' => 'vimeo',
        'linkedin' => 'linkedin', 'linkedininsighttag' => 'linkedin', 'microsoftclarity' => 'clarity', 'clarity' => 'clarity',
        'hotjar' => 'hotjar', 'hubspot' => 'hubspot', 'matomo' => 'matomo', 'etracker' => 'etracker', 'facebook' => 'facebook',
        'instagram' => 'instagram', 'twitter' => 'x_embed', 'xtwitter' => 'x_embed', 'tiktok' => 'tiktok_pixel',
        'pinterest' => 'pinterest_tag', 'cloudflare' => 'cloudflare', 'stripe' => 'stripe', 'paypal' => 'paypal',
        'spotify' => 'spotify', 'soundcloud' => 'soundcloud', 'openstreetmap' => 'openstreetmap', 'mailchimp' => 'mailchimp',
    ];

    /** Cookiebot table → category of the catalog. */
    private const CB_TABLES = ['Necessary' => 'necessary', 'Preference' => 'preferences', 'Statistics' => 'statistics', 'Advertising' => 'marketing', 'Unclassified' => 'marketing'];

    private const SKIP = ['cookiebot', 'usercentrics', 'sgcookieoptin', 'sgalinski', 'typo3'];

    /**
     * Fetches the public Cookiebot configuration of a domain group (the same file every visitor's browser loads).
     * Cookiebot answers only for a domain of the group, hence the referer.
     */
    public function fetchCookiebot(string $cbid, string $referer): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cbid) !== 1) {
            throw new \InvalidArgumentException('cbid');
        }
        $host = (string) (parse_url(str_contains($referer, '://') ? $referer : 'https://' . $referer, PHP_URL_HOST) ?? '');
        $url = 'https://consent.cookiebot.com/' . strtolower($cbid) . '/cc.js?renew=false&referer=' . rawurlencode($host) . '&dnt=false&init=false';
        $res = GeneralUtility::makeInstance(RequestFactory::class)->request($url, 'GET', [
            'headers' => ['Referer' => 'https://' . $host . '/', 'User-Agent' => 'Mozilla/5.0 (compatible; MignutiConsent-Import)'],
            'timeout' => 20,
            'http_errors' => false,
        ]);
        if ($res->getStatusCode() !== 200) {
            throw new \RuntimeException('HTTP ' . $res->getStatusCode());
        }

        return (string) $res->getBody();
    }

    /**
     * Parses cc.js: cookie tables per category ([name, domain, purpose, expiry, type, …, source host, …]) and the
     * provider list privacyPolicies ([host, name, url]). Pure function (tested without TYPO3).
     *
     * @return array{services: list<array<string, mixed>>, title: string, text: string, color: string}
     */
    public static function parseCookiebot(string $js): array
    {
        $providers = [];
        foreach (self::jsArray($js, 'privacyPolicies') as $p) {
            if (\is_array($p) && isset($p[0], $p[1])) {
                $providers[strtolower(trim((string) $p[0]))] = ['name' => trim((string) $p[1]), 'url' => (string) ($p[2] ?? '')];
            }
        }
        $byHost = [];
        foreach (self::CB_TABLES as $table => $cat) {
            foreach (self::jsArray($js, 'cookieTable' . $table) as $row) {
                // Cookiebot's own consent cookies are replaced by ours.
                if (!\is_array($row) || ($row[0] ?? '') === '' || \in_array(strtolower((string) $row[0]), ['cookieconsent', 'cookieconsentbulkticket', 'cookieconsentbulksetting'], true)) {
                    continue;
                }
                // Several hosts come as one string separated by <br/>.
                $split = static fn ($v): array => array_values(array_filter(array_map('trim', preg_split('#<br\s*/?>|,#i', strtolower((string) $v)) ?: [])));
                $sources = $split($row[7] ?? '');
                $domains = $split($row[1] ?? '');
                $source = $sources[0] ?? '';
                $domain = $domains[0] ?? '';
                $host = $source !== '' ? $source : $domain;
                $type = strtolower((string) ($row[4] ?? ''));
                $key = $host . '|' . $cat;
                $byHost[$key] ??= ['host' => $host, 'domain' => $domain, 'hosts' => [], 'category' => $cat, 'cookies' => []];
                $byHost[$key]['hosts'] = array_values(array_unique(array_merge($byHost[$key]['hosts'], $sources, $domains)));
                $byHost[$key]['cookies'][] = [
                    'name' => str_replace('#', '*', (string) $row[0]), // Cookiebot marks variable parts with #
                    'type' => str_contains($type, 'local') ? 'localStorage' : (str_contains($type, 'session') ? 'sessionStorage' : (str_contains($type, 'indexeddb') ? 'indexedDB' : 'cookie')),
                    'duration' => (string) ($row[3] ?? ''),
                    'purpose' => trim(html_entity_decode(strip_tags((string) ($row[2] ?? '')))),
                ];
            }
        }
        $services = [];
        foreach ($byHost as $g) {
            $prov = self::provider($providers, $g['host']) ?? self::provider($providers, $g['domain']);
            $services[] = [
                'name' => $prov['name'] ?? $g['host'],
                'provider' => $prov['name'] ?? '',
                'privacy' => $prov['url'] ?? '',
                'category' => $g['category'],
                'hosts' => $g['hosts'],
                'code' => '',
                'cookies' => $g['cookies'],
            ];
        }

        return ['services' => $services, 'title' => '', 'text' => '', 'color' => ''];
    }

    /** @param array<string, array{name: string, url: string}> $providers */
    private static function provider(array $providers, string $host): ?array
    {
        for ($h = $host; $h !== '' && str_contains($h, '.'); $h = (string) substr($h, (int) strpos($h, '.') + 1)) {
            if (isset($providers[$h])) {
                return $providers[$h];
            }
        }

        return null;
    }

    /** @return list<mixed> */
    private static function jsArray(string $js, string $prop): array
    {
        if (preg_match('/CookieConsentDialog\.' . preg_quote($prop, '/') . '\s*=\s*(\[.*?\]);\s*(?:\n|CookieConsent)/s', $js, $m) !== 1) {
            return [];
        }
        $data = json_decode($m[1], true);

        return \is_array($data) ? array_values($data) : [];
    }

    /**
     * sg_cookie_optin: optin record of the site root (texts, colour), groups → scripts and cookies.
     *
     * @return array{services: list<array<string, mixed>>, title: string, text: string, color: string}
     */
    public function readSg(int $rootPid): array
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $conn = $pool->getConnectionForTable('tx_sgcookieoptin_domain_model_optin');
        $schema = method_exists($conn, 'createSchemaManager') ? $conn->createSchemaManager() : $conn->getSchemaManager();
        if (!$schema->tablesExist(['tx_sgcookieoptin_domain_model_optin', 'tx_sgcookieoptin_domain_model_group', 'tx_sgcookieoptin_domain_model_script', 'tx_sgcookieoptin_domain_model_cookie'])) {
            return ['services' => [], 'title' => '', 'text' => '', 'color' => ''];
        }
        $rows = static function (string $table, array $where) use ($pool): array {
            $qb = $pool->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll();
            $qb->select('*')->from($table)->where($qb->expr()->eq('deleted', 0), $qb->expr()->eq('sys_language_uid', 0));
            foreach ($where as $f => $v) {
                $qb->andWhere($qb->expr()->eq($f, $qb->createNamedParameter($v, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)));
            }

            return $qb->orderBy('sorting')->executeQuery()->fetchAllAssociative();
        };
        $optin = $rows('tx_sgcookieoptin_domain_model_optin', ['pid' => $rootPid])[0] ?? null;
        if ($optin === null) {
            return ['services' => [], 'title' => '', 'text' => '', 'color' => ''];
        }
        $services = [];
        $add = function (string $cat, string $groupTitle, array $scripts, array $cookies) use (&$services): void {
            $code = implode("\n", array_map(static fn (array $s): string => (string) $s['script'] . "\n" . (string) $s['html'], $scripts));
            $byProvider = [];
            foreach ($cookies as $c) {
                $byProvider[trim((string) $c['provider']) ?: $groupTitle][] = ['name' => (string) $c['name'], 'type' => 'cookie', 'duration' => (string) $c['lifetime'], 'purpose' => (string) $c['purpose']];
            }
            foreach ($scripts as $s) {
                $byProvider[(string) $s['title']] ??= [];
            }
            foreach ($byProvider as $name => $cs) {
                $services[] = ['name' => (string) $name, 'provider' => '', 'privacy' => '', 'category' => $cat, 'hosts' => [], 'code' => $code, 'cookies' => $cs];
            }
        };
        $add('necessary', 'Essential', [], $rows('tx_sgcookieoptin_domain_model_cookie', ['parent_optin' => (int) $optin['uid'], 'parent_group' => 0]));
        foreach ($rows('tx_sgcookieoptin_domain_model_group', ['parent_optin' => (int) $optin['uid']]) as $g) {
            $add(self::category($g['group_name'] . ' ' . $g['title']), (string) $g['title'], $rows('tx_sgcookieoptin_domain_model_script', ['parent_group' => (int) $g['uid']]), $rows('tx_sgcookieoptin_domain_model_cookie', ['parent_group' => (int) $g['uid']]));
        }

        return [
            'services' => $services,
            'title' => trim(strip_tags((string) ($optin['header'] ?? ''))),
            'text' => trim(strip_tags((string) ($optin['description'] ?? ''))),
            'color' => (string) ($optin['banner_color_button_accept'] ?? ''),
        ];
    }

    public static function category(string $text): string
    {
        $t = strtolower($text);

        return match (true) {
            (bool) preg_match('/essen|necess|notwendig/', $t) => 'necessary',
            (bool) preg_match('/stat|analy/', $t) => 'statistics',
            (bool) preg_match('/market|werb|advert|target/', $t) => 'marketing',
            default => 'preferences',
        };
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    }

    /**
     * Catalog key for an imported service ('' = own service, 'skip' = the consent tool itself).
     *
     * @param array<string, mixed>                 $svc
     * @param array<string, array<string, mixed>>  $catalog
     */
    public static function match(array $svc, array $catalog, ?Detector $detector = null): string
    {
        $n = self::norm((string) $svc['name']);
        foreach (self::SKIP as $s) {
            if ($n !== '' && str_contains($n, $s)) {
                return 'skip';
            }
        }
        if (isset(self::ALIASES[$n], $catalog[self::ALIASES[$n]])) {
            return self::ALIASES[$n];
        }
        $hits = [];
        foreach ($catalog as $key => $entry) {
            $cn = self::norm((string) ($entry['name'] ?? ''));
            if ($cn !== '' && ($cn === $n || self::norm($key) === $n)) {
                return $key;
            }
            if ($cn !== '' && \strlen($n) >= 5 && (str_contains($cn, $n) || str_contains($n, $cn))) {
                $hits[] = $key;
            }
        }
        if (\count($hits) === 1) {
            return $hits[0];
        }
        // Cookie names: the catalog entry that documents most of them (unique best).
        $names = array_map(static fn (array $c): string => strtolower((string) $c['name']), (array) ($svc['cookies'] ?? []));
        if ($names !== []) {
            $score = [];
            foreach ($catalog as $key => $entry) {
                foreach ((array) ($entry['cookies'] ?? []) as $c) {
                    $cn = strtolower((string) ($c['name'] ?? ''));
                    $prefix = rtrim($cn, '*');
                    foreach ($names as $n2) {
                        if ($cn !== '' && ($n2 === $cn || ($prefix !== $cn && $prefix !== '' && str_starts_with($n2, $prefix)))) {
                            $score[$key] = ($score[$key] ?? 0) + 1;
                        }
                    }
                }
            }
            arsort($score);
            $top = array_slice($score, 0, 2, true);
            if ($top !== [] && (\count($top) === 1 || array_values($top)[0] > array_values($top)[1])) {
                return (string) array_key_first($top);
            }
        }
        // Hosts (Cookiebot): the catalog hosts of exactly one service.
        $byHost = [];
        foreach ((array) ($svc['hosts'] ?? []) as $h) {
            foreach ($catalog as $key => $entry) {
                foreach ((array) ($entry['detect']['hosts'] ?? []) as $dh) {
                    $dh = strtolower((string) strtok((string) $dh, '/'));
                    if ($dh !== '' && ($h === $dh || str_ends_with((string) $h, '.' . $dh) || str_ends_with($dh, '.' . $h))) {
                        $byHost[$key] = true;
                    }
                }
            }
        }
        if (\count($byHost) === 1) {
            return (string) array_key_first($byHost);
        }
        if ($detector !== null && trim((string) ($svc['code'] ?? '')) !== '') {
            $found = array_keys($detector->detect((string) $svc['code'])['services']);
            if (\count($found) === 1) {
                return $found[0];
            }
        }

        return '';
    }

    /**
     * Preview: rows with the target (catalog key or own service). Stored in the registry for the apply step.
     *
     * @param array{services: list<array<string, mixed>>, title: string, text: string, color: string} $data
     * @return array<string, mixed>
     */
    public function preview(string $siteId, string $source, array $data): array
    {
        $catalog = ServiceCatalog::catalog();
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        $detector = new Detector(Detector::rules($catalog), (string) $site->getBase()->getHost());
        // One row per catalog service resp. per own service name; the stronger category wins, cookies are merged.
        $rank = ['necessary' => 0, 'preferences' => 1, 'statistics' => 2, 'marketing' => 3];
        $merged = [];
        foreach ($data['services'] as $svc) {
            $key = self::match($svc, $catalog, $detector);
            if ($key === 'skip') {
                continue;
            }
            $id = $key !== '' ? 'k:' . $key : 'c:' . strtolower((string) $svc['name']);
            if (!isset($merged[$id])) {
                $merged[$id] = ['key' => $key, 'svc' => $svc];
                continue;
            }
            $m = &$merged[$id]['svc'];
            if (($rank[$svc['category']] ?? 3) > ($rank[$m['category']] ?? 3)) {
                $m['category'] = $svc['category'];
            }
            $m['cookies'] = array_merge($m['cookies'], $svc['cookies']);
            $m['hosts'] = array_values(array_unique(array_merge((array) ($m['hosts'] ?? []), (array) ($svc['hosts'] ?? []))));
            unset($m);
        }
        $rows = [];
        $data['services'] = [];
        foreach (array_values($merged) as $i => $m) {
            $data['services'][$i] = $m['svc'];
            $rows[] = ['i' => $i, 'name' => (string) $m['svc']['name'], 'key' => $m['key'], 'target' => $m['key'] !== '' ? (string) $catalog[$m['key']]['name'] : '', 'category' => (string) $m['svc']['category'], 'cookies' => \count($m['svc']['cookies'])];
        }
        $preview = ['site' => $siteId, 'source' => $source, 'rows' => $rows, 'data' => $data];
        GeneralUtility::makeInstance(Registry::class)->set('mignuti_consent', 'import_' . $siteId, $preview);

        return $preview;
    }

    /** @return array<string, mixed>|null */
    public function lastPreview(string $siteId): ?array
    {
        $p = GeneralUtility::makeInstance(Registry::class)->get('mignuti_consent', 'import_' . $siteId);

        return \is_array($p) ? $p : null;
    }

    /**
     * Writes the picked services into the settings of the site (site settings or constants, like the site scan):
     * catalog keys with category to "services", the rest appended to "customServices"; optionally title, text
     * (default language) and accent colour.
     *
     * @param list<int> $pick
     * @return array{catalog: int, custom: int, where: string}
     */
    public function apply(string $siteId, array $pick, bool $texts, bool $color): array
    {
        $preview = $this->lastPreview($siteId);
        if ($preview === null) {
            return ['catalog' => 0, 'custom' => 0, 'where' => ''];
        }
        $keys = [];
        $cats = [];
        $customs = [];
        foreach ($preview['rows'] as $row) {
            if (!\in_array((int) $row['i'], $pick, true)) {
                continue;
            }
            $svc = $preview['data']['services'][(int) $row['i']];
            if ($row['key'] !== '') {
                $keys[] = $row['key'];
                $cats[$row['key']] = (string) $svc['category'];
            } else {
                $customs[] = [
                    'name' => (string) $svc['name'],
                    'provider' => (string) ($svc['provider'] ?? ''),
                    'category' => (string) $svc['category'],
                    'privacy' => (string) ($svc['privacy'] ?? ''),
                    'cookies' => array_map(static fn (array $c): array => ['name' => $c['name'], 'type' => $c['type'], 'duration' => $c['duration'], 'purpose' => $c['purpose']], \array_slice($svc['cookies'], 0, 30)),
                ];
            }
        }
        $scanner = GeneralUtility::makeInstance(Scanner::class);
        $where = $keys !== [] ? $scanner->apply($siteId, $keys, $cats) : '';
        $extra = [];
        if ($customs !== []) {
            $existing = ServiceCatalog::custom($this->current($siteId, 'customServices'));
            $names = array_map(static fn (array $c): string => strtolower((string) $c['n']), $existing);
            $old = json_decode($this->current($siteId, 'customServices'), true);
            $list = \is_array($old) ? (isset($old['name']) ? [$old] : array_values($old)) : [];
            foreach ($customs as $c) {
                if (!\in_array(strtolower($c['name']), $names, true)) {
                    $list[] = $c;
                }
            }
            $extra['customServices'] = json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $lang = $this->defaultLanguage($siteId);
        if ($texts && trim((string) $preview['data']['title']) !== '') {
            $extra['text.' . $lang . '.bannerTitle'] = mb_substr(trim((string) $preview['data']['title']), 0, 200);
        }
        if ($texts && trim((string) $preview['data']['text']) !== '') {
            $extra['text.' . $lang . '.bannerText'] = mb_substr(trim((string) $preview['data']['text']), 0, 1500);
        }
        if ($color && preg_match('/^#[0-9a-f]{6}$/i', (string) $preview['data']['color']) === 1) {
            $extra['accentColor'] = strtolower((string) $preview['data']['color']);
        }
        if ($extra !== []) {
            $where = $this->write($siteId, $extra) ?: $where;
        }
        GeneralUtility::makeInstance(Registry::class)->remove('mignuti_consent', 'import_' . $siteId);

        return ['catalog' => \count($keys), 'custom' => \count($customs), 'where' => $where];
    }

    /**
     * A setting of a site as the frontend sees it: site settings (12+, from 13 on with the defaults of the set),
     * otherwise settings.yaml resp. the constants of the root template. null = not set (default applies).
     */
    public function setting(string $siteId, string $name): mixed
    {
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        } catch (\Throwable $e) {
            return null;
        }
        if (method_exists($site, 'getSettings')) {
            $v = \Mignuti\Consent\Frontend\Renderer::siteSetting($site->getSettings(), $name);
            if ($v !== null && $v !== '' && $v !== []) {
                return $v;
            }
        }
        try {
            $v = $this->current($siteId, $name);
        } catch (\Throwable $e) {
            $v = '';
        }

        return $v !== '' ? $v : null;
    }

    /**
     * Where the backend module reads the settings of a site from: "site" (site settings / settings.yaml),
     * "typoscript" (effective constants of the root page incl. @import and conditions), "unknown" (TypoScript could
     * not be computed – values may be incomplete).
     */
    public function settingsSource(string $siteId): string
    {
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        } catch (\Throwable $e) {
            return 'unknown';
        }
        if (\Mignuti\Consent\Backend\SiteConstants::forSite($site) === null) {
            return 'unknown';
        }
        $fromSite = method_exists($site, 'getSettings') ? \Mignuti\Consent\Frontend\Renderer::siteSetting($site->getSettings(), 'services') : null;

        return $fromSite !== null && $fromSite !== '' && $fromSite !== [] ? 'site' : 'typoscript';
    }

    /**
     * Validated settings of a site (Renderer::build) for the backend module: services, own services, categories.
     *
     * @return array<string, mixed>
     */
    public function settingsFor(string $siteId, string $lang): array
    {
        $get = function (string $key) use ($siteId) {
            $v = $this->setting($siteId, $key);

            return \is_scalar($v) ? $v : null;
        };
        $services = $this->setting($siteId, 'services');

        return \Mignuti\Consent\Frontend\Renderer::build($get, \is_array($services) ? $services : [], $lang);
    }

    /**
     * "Ask everyone again": raises the setting configVersion by one (1 → 2, v3 → v4) where the site keeps its
     * settings (site settings or root template constants, like the import). Flushes the page cache.
     *
     * @return array{from: string, to: string, where: string}
     */
    public function bumpVersion(string $siteId): array
    {
        $from = trim((string) ($this->setting($siteId, 'configVersion') ?? '1'));
        if (preg_match('/^[A-Za-z0-9_-]{1,20}$/', $from) !== 1) {
            $from = '1';
        }
        if (preg_match('/^(.*?)(\d+)$/', $from, $m) === 1) {
            $to = $m[1] . ((int) $m[2] + 1);
        } else {
            $to = $from . '2';
        }
        $to = substr($to, -20);

        $where = $this->write($siteId, ['configVersion' => $to]);
        if ($where === 'constants') {
            // A constant set later (e.g. a site package file included after the template record, or a condition)
            // would override the new line: check the effective value.
            \Mignuti\Consent\Backend\SiteConstants::reset();
            if (trim((string) ($this->setting($siteId, 'configVersion') ?? '1')) !== $to) {
                $where = 'shadowed';
            }
        }

        return ['from' => $from, 'to' => $to, 'where' => $where];
    }

    private function defaultLanguage(string $siteId): string
    {
        $locale = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId)->getDefaultLanguage()->getLocale();
        $code = \is_object($locale) && method_exists($locale, 'getLanguageCode') ? (string) $locale->getLanguageCode() : (string) $locale;

        return str_starts_with(strtolower($code), 'en') ? 'en' : 'de';
    }

    /** Current value of a setting (site settings, otherwise the constants of the root template). */
    private function current(string $siteId, string $name): string
    {
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        $file = Environment::getConfigPath() . '/sites/' . $site->getIdentifier() . '/settings.yaml';
        // TYPO3 11 does not read settings.yaml – there only the constants count (same rule as Scanner::configured()).
        if (is_file($file) && (new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() >= 12) {
            $data = (array) Yaml::parseFile($file);
            $v = $data['plugin']['tx_mignuticonsent'][$name] ?? $data['plugin.tx_mignuticonsent.' . $name] ?? null;
            if (\is_string($v)) {
                return $v;
            }
        }
        // Effective TypoScript constants (sys_template, static templates / sets, @import of site package files,
        // conditions) – as the frontend sees them (1.0.1).
        $effective = \Mignuti\Consent\Backend\SiteConstants::forSite($site);
        if ($effective !== null) {
            return (string) ($effective[$name] ?? '');
        }
        $tpl = $this->rootTemplate($site);
        if ($tpl !== null && preg_match('/^plugin\.tx_mignuticonsent\.' . preg_quote($name, '/') . '\s*=\s*(.*)$/m', $tpl['constants'], $m) === 1) {
            return trim($m[1]);
        }

        return '';
    }

    /**
     * Writes settings (dotted names below plugin.tx_mignuticonsent) where the site scan writes them.
     *
     * @param array<string, string> $values
     */
    private function write(string $siteId, array $values): string
    {
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        $conf = GeneralUtility::makeInstance(Scanner::class)->configured($siteId);
        if ($conf['source'] === 'site') {
            $file = Environment::getConfigPath() . '/sites/' . $site->getIdentifier() . '/settings.yaml';
            $data = is_file($file) ? (array) Yaml::parseFile($file) : [];
            foreach ($values as $name => $v) {
                unset($data['plugin.tx_mignuticonsent.' . $name]);
                $ref = &$data['plugin']['tx_mignuticonsent'];
                foreach (explode('.', $name) as $part) {
                    $ref = &$ref[$part];
                }
                $ref = $v;
                unset($ref);
            }
            if (class_exists(\TYPO3\CMS\Core\Configuration\SiteWriter::class)) {
                GeneralUtility::makeInstance(\TYPO3\CMS\Core\Configuration\SiteWriter::class)->writeSettings($siteId, $data);
            } elseif (method_exists(\TYPO3\CMS\Core\Configuration\SiteConfiguration::class, 'writeSettings')) {
                GeneralUtility::makeInstance(\TYPO3\CMS\Core\Configuration\SiteConfiguration::class)->writeSettings($siteId, $data);
            } else {
                GeneralUtility::writeFile($file, Yaml::dump($data, 99, 2));
            }
            $where = 'site';
        } else {
            $tpl = $this->rootTemplate($site);
            if ($tpl === null) {
                return '';
            }
            $constants = (string) $tpl['constants'];
            foreach ($values as $name => $v) {
                $line = 'plugin.tx_mignuticonsent.' . $name . ' = ' . str_replace(["\r", "\n"], ' ', $v);
                $count = 0;
                $constants = preg_replace('/^plugin\.tx_mignuticonsent\.' . preg_quote($name, '/') . '\s*=.*$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $constants, 1, $count) ?? $constants;
                if ($count === 0) {
                    $constants = self::appendGlobal($constants, $line);
                }
            }
            GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('sys_template')
                ->update('sys_template', ['constants' => $constants, 'tstamp' => time()], ['uid' => (int) $tpl['uid']]);
            $where = 'constants';
        }
        \Mignuti\Consent\Backend\SiteConstants::reset();
        try {
            $cm = GeneralUtility::makeInstance(CacheManager::class);
            $cm->flushCachesInGroup('pages');
            if ($where === 'site' && $cm->hasCache('core')) {
                $cm->getCache('core')->flush();
            }
        } catch (\Throwable $e) {
        }

        return $where;
    }

    /**
     * Appends a line at the end of the constants of a template record – after a condition block that is still open
     * there, a "[global]" first, so the line always applies.
     */
    public static function appendGlobal(string $constants, string $line): string
    {
        $open = false;
        foreach (preg_split('/\R/', $constants) ?: [] as $l) {
            $l = trim($l);
            if (preg_match('/^\[(.*)\]$/', $l, $m) === 1) {
                $open = !\in_array(strtolower(trim($m[1])), ['end', 'global'], true);
            }
        }

        return rtrim($constants) . ($constants !== '' ? "\n" : '') . ($open ? "[global]\n" : '') . $line . "\n";
    }

    /** @return array{uid: int, constants: string}|null */
    private function rootTemplate(Site $site): ?array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_template');
        $row = $qb->select('uid', 'constants')->from('sys_template')
            ->where($qb->expr()->eq('pid', $site->getRootPageId()), $qb->expr()->eq('root', 1))
            ->orderBy('sorting')->setMaxResults(1)->executeQuery()->fetchAssociative();

        return \is_array($row) ? ['uid' => (int) $row['uid'], 'constants' => (string) $row['constants']] : null;
    }
}
