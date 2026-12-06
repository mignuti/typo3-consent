<?php

declare(strict_types=1);

namespace Mignuti\Consent\Scan;

use Mignuti\Consent\Frontend\ServiceCatalog;
use Psr\Http\Message\ServerRequestInterface;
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
 * Site scan (WORD-124): fetches up to MAX_PAGES pages of one site over HTTP (own host only), finds catalog services
 * and other third-party hosts (Detector) and suggests the services. The pages are fetched with a signed header so
 * that the middleware leaves the HTML untouched. State per site in sys_registry. Used by the backend module (in
 * steps) and by the console command mignuti-consent:scan (schedulable).
 */
final class Scanner
{
    public const HEADER = 'X-Mignuti-Consent-Scan';
    /** Gate key for the Pro part (scheduled scan with report); not wired before the launch. */
    public const PRO_GATE = 'consent_scan';
    private const NS = 'tx_mignuticonsent';
    private const MAX_PAGES = 40;
    private const MAX_HOSTS = 60;
    private const MAX_PAGES_PER_HIT = 5;
    private const MAX_BYTES = 1500000;

    /** HTTP status of the last failed fetch (0 = no response). */
    private int $lastCode = 0;

    public static function token(int $offset = 0): string
    {
        $key = (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');

        return hash_hmac('sha256', 'mignuti_consent_scan|' . (intdiv(time(), 600) + $offset), $key . '|mignuti_consent');
    }

    /** Page fetch of the site scan (valid signed header)? Then the middleware leaves the HTML untouched. */
    public static function isScanRequest(ServerRequestInterface $request): bool
    {
        $sent = $request->getHeaderLine(self::HEADER);
        if ($sent === '' || ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '') === '') {
            return false;
        }

        return hash_equals(self::token(), $sent) || hash_equals(self::token(-1), $sent);
    }

    /** @return array<string, mixed> */
    public function state(string $siteId): array
    {
        $s = GeneralUtility::makeInstance(Registry::class)->get(self::NS, 'scan.' . $siteId, []);

        return \is_array($s) ? $s : [];
    }

    /** @param array<string, mixed> $state */
    private function save(string $siteId, array $state): void
    {
        GeneralUtility::makeInstance(Registry::class)->set(self::NS, 'scan.' . $siteId, $state);
    }

    private function site(string $siteId): Site
    {
        return GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
    }

    private static function host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, \PHP_URL_HOST)));
    }

    private function selfHost(Site $site): string
    {
        return self::host((string) $site->getBase());
    }

    private function isOwn(Site $site, string $url): bool
    {
        $h = self::host($url);

        return $h !== '' && $h === $this->selfHost($site) && preg_match('#^https?://#i', $url) === 1;
    }

    /**
     * Pages of the site: root page of every language, then standard pages of the tree (newest first).
     *
     * @return list<string>
     */
    public function collectUrls(Site $site): array
    {
        $router = $site->getRouter();
        $urls = [];
        foreach ($site->getLanguages() as $language) {
            try {
                $urls[] = (string) $router->generateUri($site->getRootPageId(), ['_language' => $language]);
            } catch (\Throwable $e) {
            }
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $rows = $qb->select('uid', 'fe_group')->from('pages')
            ->where(
                $qb->expr()->eq('doktype', 1),
                $qb->expr()->eq('sys_language_uid', 0)
            )
            ->orderBy('tstamp', 'DESC')
            ->setMaxResults(400)
            ->executeQuery()
            ->fetchAllAssociative();
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        foreach ($rows as $row) {
            if (\count($urls) >= self::MAX_PAGES * 2) {
                break;
            }
            if (!\in_array((string) $row['fe_group'], ['', '0'], true)) {
                continue; // access-restricted pages are not reachable for the scan
            }
            try {
                if ($finder->getSiteByPageId((int) $row['uid'])->getIdentifier() !== $site->getIdentifier()) {
                    continue;
                }
                $urls[] = (string) $router->generateUri((int) $row['uid']);
            } catch (\Throwable $e) {
            }
        }
        $out = [];
        foreach ($urls as $u) {
            if ($this->isOwn($site, $u) && !\in_array($u, $out, true)) {
                $out[] = $u;
            }
        }

        return \array_slice($out, 0, self::MAX_PAGES);
    }

    /** @return array<string, mixed> */
    public function start(string $siteId): array
    {
        $site = $this->site($siteId);
        $state = [
            'status' => 'running',
            'started' => time(),
            'finished' => 0,
            'urls' => $this->collectUrls($site),
            'pos' => 0,
            'scanned' => 0,
            'failed' => 0,
            'failedUrls' => [],
            'codes' => [],
            'found' => [],
            'hosts' => [],
        ];
        if ((string) parse_url((string) $site->getBase(), \PHP_URL_HOST) === '') {
            $state['status'] = 'done';
            $state['finished'] = time();
            $state['error'] = 'base';
        }
        $this->save($siteId, $state);

        return $state;
    }

    /**
     * Next pages until the time budget is used up.
     *
     * @return array<string, mixed>
     */
    public function step(string $siteId, float $budget = 10.0): array
    {
        $state = $this->state($siteId);
        if (($state['status'] ?? '') !== 'running') {
            return $state;
        }
        $site = $this->site($siteId);
        $detector = new Detector(Detector::rules(ServiceCatalog::catalog()), $this->selfHost($site));
        $factory = GeneralUtility::makeInstance(RequestFactory::class);
        $token = self::token();
        $t0 = microtime(true);
        $urls = (array) $state['urls'];
        while ((int) $state['pos'] < \count($urls) && microtime(true) - $t0 < $budget) {
            $url = (string) $urls[(int) $state['pos']];
            $state['pos'] = (int) $state['pos'] + 1;
            $html = $this->fetch($factory, $site, $url, $token);
            if ($html === null) {
                ++$state['failed'];
                $state['codes'][(string) $this->lastCode] = (int) ($state['codes'][(string) $this->lastCode] ?? 0) + 1;
                if (\count($state['failedUrls']) < 10) {
                    $state['failedUrls'][] = $url;
                }
                continue;
            }
            ++$state['scanned'];
            $hit = $detector->detect($html);
            foreach ($hit['services'] as $key => $evidence) {
                $row = $state['found'][$key] ?? ['count' => 0, 'pages' => [], 'evidence' => $evidence];
                ++$row['count'];
                if (\count($row['pages']) < self::MAX_PAGES_PER_HIT) {
                    $row['pages'][] = $url;
                }
                $state['found'][$key] = $row;
            }
            foreach ($hit['hosts'] as $host => $label) {
                if (!isset($state['hosts'][$host]) && \count($state['hosts']) >= self::MAX_HOSTS) {
                    continue;
                }
                $row = $state['hosts'][$host] ?? ['count' => 0, 'pages' => [], 'label' => $label];
                ++$row['count'];
                if (\count($row['pages']) < self::MAX_PAGES_PER_HIT) {
                    $row['pages'][] = $url;
                }
                $state['hosts'][$host] = $row;
            }
        }
        if ((int) $state['pos'] >= \count($urls)) {
            $state['status'] = 'done';
            $state['finished'] = time();
        }
        $this->save($siteId, $state);

        return $state;
    }

    /** Runs the whole scan (console command). @return array<string, mixed> */
    public function run(string $siteId): array
    {
        $state = $this->start($siteId);
        while (($state['status'] ?? '') === 'running') {
            $state = $this->step($siteId, 30.0);
        }

        return $state;
    }

    private function fetch(RequestFactory $factory, Site $site, string $url, string $token): ?string
    {
        for ($hop = 0; $hop < 2; ++$hop) {
            if (!$this->isOwn($site, $url)) {
                $this->lastCode = 0;

                return null;
            }
            try {
                $resp = $factory->request($url, 'GET', [
                    'headers' => [self::HEADER => $token, 'User-Agent' => 'MignutiConsent-Scan/1.0'],
                    'allow_redirects' => false,
                    'http_errors' => false,
                    'timeout' => 8,
                    'connect_timeout' => 4,
                ]);
            } catch (\Throwable $e) {
                $this->lastCode = 0;

                return null;
            }
            $code = $resp->getStatusCode();
            $this->lastCode = $code;
            if ($code >= 300 && $code < 400 && $resp->getHeaderLine('Location') !== '') {
                $url = (string) $resp->getHeaderLine('Location');
                if (str_starts_with($url, '/')) {
                    $base = parse_url((string) $site->getBase());
                    $url = ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '') . $url;
                }
                continue;
            }
            if ($code < 200 || $code >= 300) {
                return null;
            }

            return (string) $resp->getBody()->read(self::MAX_BYTES);
        }

        return null;
    }

    /** True when pages of the last scan answered 401/403 (e.g. HTTP Basic Auth on a staging system). */
    public static function needsAuth(array $state): bool
    {
        $codes = (array) ($state['codes'] ?? []);

        return (int) ($codes['401'] ?? 0) + (int) ($codes['403'] ?? 0) > 0;
    }

    /**
     * Current service list of the site and where it is stored: site settings (settings.yaml) or constants.
     *
     * @return array{source: string, value: list<string>}
     */
    public function configured(string $siteId): array
    {
        $site = $this->site($siteId);
        $tpl = $this->rootTemplate($site);
        // TYPO3 11 has no site settings: always the constants.
        if ((new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() < 12) {
            return ['source' => $tpl !== null ? 'constants' : 'none', 'value' => $this->constantsValue($tpl, $site)];
        }
        $yaml = $this->settingsFile($site);
        $data = is_file($yaml) ? Yaml::parseFile($yaml) : [];
        $fromYaml = $data['plugin']['tx_mignuticonsent']['services'] ?? $data['plugin.tx_mignuticonsent.services'] ?? null;
        if (\is_array($fromYaml) && $fromYaml !== []) {
            return ['source' => 'site', 'value' => array_values(array_map('strval', $fromYaml))];
        }
        $fromConstants = $this->constantsValue($tpl, $site);
        if ($fromConstants !== [] && $tpl !== null) {
            return ['source' => 'constants', 'value' => $fromConstants];
        }
        // No list yet: with the site set (13.4+) into the site settings; classic setups keep their list in the
        // constants (the renderer reads settings.yaml first from TYPO3 12 on, then the constants – WORD-132).
        if ($this->usesSiteSet($site)) {
            return ['source' => 'site', 'value' => []];
        }

        return ['source' => $tpl !== null ? 'constants' : 'none', 'value' => []];
    }

    /**
     * Found catalog services with the category in effect and whether they are configured.
     *
     * @return list<array<string, mixed>>
     */
    public function suggestions(string $siteId): array
    {
        $state = $this->state($siteId);
        $catalog = ServiceCatalog::catalog();
        $parsed = ServiceCatalog::parse($this->configured($siteId)['value']);
        $out = [];
        foreach ((array) ($state['found'] ?? []) as $key => $row) {
            if (!isset($catalog[$key]) || $key === 'mignuti_consent') {
                continue;
            }
            $out[] = [
                'key' => (string) $key,
                'name' => (string) $catalog[$key]['name'],
                'category' => $parsed['cats'][$key] ?? (string) ($catalog[$key]['category'] ?? 'marketing'),
                'active' => \in_array($key, $parsed['keys'], true),
                'count' => (int) $row['count'],
                'pages' => (array) $row['pages'],
                'firstPage' => (string) ($row['pages'][0] ?? ''),
                'evidence' => (string) $row['evidence'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['active'], -$a['count']] <=> [$b['active'], -$b['count']]);

        return $out;
    }

    /**
     * Adds the selected services (with category) to the setting "services" of the site: in the site settings
     * (settings.yaml) or – sites configured by constants – in the constants of the root template.
     *
     * @param list<string>          $keys
     * @param array<string, string> $cats
     * @return string where it was written: site|constants|'' (nothing)
     */
    public function apply(string $siteId, array $keys, array $cats): string
    {
        $catalog = ServiceCatalog::catalog();
        $conf = $this->configured($siteId);
        $parsed = ServiceCatalog::parse($conf['value']);
        $list = [];
        foreach ($parsed['keys'] as $k) {
            $list[$k] = $parsed['cats'][$k] ?? '';
        }
        $added = 0;
        foreach ($keys as $k) {
            $k = strtolower(trim((string) $k));
            if (!isset($catalog[$k]) || $k === 'mignuti_consent') {
                continue;
            }
            $cat = (string) ($cats[$k] ?? '');
            $default = (string) ($catalog[$k]['category'] ?? 'marketing');
            $list[$k] = \in_array($cat, ServiceCatalog::CATEGORIES, true) && $cat !== $default ? $cat : '';
            ++$added;
        }
        if ($added === 0) {
            return '';
        }
        $value = [];
        foreach ($list as $k => $cat) {
            $value[] = $cat !== '' ? $k . ':' . $cat : $k;
        }
        $site = $this->site($siteId);
        if ($conf['source'] === 'site') {
            $file = $this->settingsFile($site);
            $data = is_file($file) ? (array) Yaml::parseFile($file) : [];
            unset($data['plugin.tx_mignuticonsent.services']);
            $data['plugin']['tx_mignuticonsent']['services'] = $value;
            if (class_exists(\TYPO3\CMS\Core\Configuration\SiteWriter::class)) {
                GeneralUtility::makeInstance(\TYPO3\CMS\Core\Configuration\SiteWriter::class)->writeSettings($siteId, $data); // 13.1+
            } elseif (method_exists(\TYPO3\CMS\Core\Configuration\SiteConfiguration::class, 'writeSettings')) {
                GeneralUtility::makeInstance(\TYPO3\CMS\Core\Configuration\SiteConfiguration::class)->writeSettings($siteId, $data);
            } else {
                GeneralUtility::writeFile($file, Yaml::dump($data, 99, 2)); // TYPO3 11
            }
            $where = 'site';
        } else {
            $tpl = $this->rootTemplate($site);
            if ($tpl === null) {
                return '';
            }
            $line = 'plugin.tx_mignuticonsent.services = ' . implode(',', $value);
            $constants = (string) $tpl['constants'];
            $count = 0;
            $constants = preg_replace('/^plugin\.tx_mignuticonsent\.services\s*=.*$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $constants, 1, $count) ?? $constants;
            if ($count === 0) {
                $constants = \Mignuti\Consent\Import\Importer::appendGlobal($constants, $line);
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

    /** @return list<list<string>> rows for the CSV export */
    public function reportRows(string $siteId): array
    {
        $rows = [['type', 'service/host', 'category', 'status', 'pages', 'example page', 'evidence']];
        foreach ($this->suggestions($siteId) as $s) {
            $rows[] = ['service', $s['name'], $s['category'], $s['active'] ? 'configured' : 'suggested', (string) $s['count'], $s['firstPage'], $s['evidence']];
        }
        foreach ((array) ($this->state($siteId)['hosts'] ?? []) as $host => $r) {
            $rows[] = ['host', (string) $host, '', 'unknown', (string) $r['count'], (string) ($r['pages'][0] ?? ''), (string) $r['label']];
        }

        return $rows;
    }

    /**
     * The setting "services" from the effective TypoScript constants of the root page (incl. @import of site package
     * files, static templates and conditions – 1.0.1), otherwise from the constants field of the root template.
     *
     * @param array{uid: int, constants: string}|null $tpl
     * @return list<string>
     */
    private function constantsValue(?array $tpl, ?Site $site = null): array
    {
        $effective = $site !== null ? \Mignuti\Consent\Backend\SiteConstants::forSite($site) : null;
        if ($effective !== null) {
            return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', trim((string) ($effective['services'] ?? ''))) ?: [])));
        }
        if ($tpl === null || preg_match('/^plugin\.tx_mignuticonsent\.services\s*=\s*(.*)$/m', $tpl['constants'], $m) !== 1) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', trim($m[1])) ?: [])));
    }

    private function settingsFile(Site $site): string
    {
        return Environment::getConfigPath() . '/sites/' . $site->getIdentifier() . '/settings.yaml';
    }

    private function usesSiteSet(Site $site): bool
    {
        $conf = $site->getConfiguration();

        return \in_array('mignuti/consent', (array) ($conf['dependencies'] ?? []), true);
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
