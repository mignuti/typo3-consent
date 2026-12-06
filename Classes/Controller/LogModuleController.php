<?php

declare(strict_types=1);

namespace Mignuti\Consent\Controller;

use Mignuti\Consent\Frontend\Renderer;
use Mignuti\Consent\Frontend\ServiceCatalog;
use Mignuti\Consent\Import\Importer;
use Mignuti\Consent\Log\LogRepository;
use Mignuti\Consent\Log\UnclassifiedRepository;
use Mignuti\Consent\Scan\Scanner;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\FormProtection\AbstractFormProtection;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Fluid\View\StandaloneView;

/**
 * Backend module System → Mignuti Consent: status cards and tabs (server side, ?tab=): overview (30-day chart, rate,
 * "ask everyone again"), consent proofs (filters, CSV export, hash chain), services & cookies (per category, unclassified
 * names), site scan and import (administrators only). Works in TYPO3 11.5 (StandaloneView +
 * ModuleTemplate::setContent) and 12.4–14 (ModuleTemplate::renderResponse with the core "Module" layout).
 */
final class LogModuleController
{
    public const ROUTE = 'system_mignuticonsent';
    private const PER_PAGE = 50;
    private const PERIODS = ['30', '7', '90', '365', 'all'];
    private const LL = 'LLL:EXT:mignuti_consent/Resources/Private/Language/locallang.xlf:';
    private const TABS = ['overview', 'log', 'services', 'scan', 'import'];
    private const ADMIN_TABS = ['scan', 'import'];
    /** Chart colours (SVG fill attributes, no inline styles – backend CSP). Contrast ≥ 3:1 on white. */
    private const COLORS = ['accept' => '#2e7d32', 'save' => '#1565c0', 'reject' => '#c62828', 'api' => '#5f6368', 'implied' => '#8d6e00'];

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), \is_array($request->getParsedBody()) ? $request->getParsedBody() : []);
        $filter = $this->filter($params);
        $repo = GeneralUtility::makeInstance(LogRepository::class);
        $protection = $this->formProtection($request);

        if ($request->getMethod() === 'POST' && ($params['export'] ?? '') === '1') {
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_consent', 'export')) {
                return new HtmlResponse('Invalid form token', 403);
            }

            // Without the log table (database compare not run yet) there is nothing to export.
            return $this->safe(fn (): ResponseInterface => $this->csv($repo, $filter), new HtmlResponse('Consent log table missing: run mignuti-consent:setup (Scheduler or CLI) or Analyze Database Structure.', 503));
        }

        $moduleUrl = (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute(self::ROUTE);
        $ucAction = (string) ($params['uc_action'] ?? '');
        if ($request->getMethod() === 'POST' && $ucAction !== '') {
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_consent', 'unclassified')) {
                return new HtmlResponse('Invalid form token', 403);
            }
            $done = $this->unclassifiedAction($ucAction, (int) ($params['uc_uid'] ?? 0), (string) ($params['uc_service'] ?? ''));
            if (\method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }

            return new RedirectResponse($this->url($moduleUrl, ['tab' => 'services', 'scan_site' => (string) ($params['scan_site'] ?? ''), 'uc' => $done]) . '#mc-unclassified', 303);
        }

        // Site scan (WORD-124): start / next step / take over / CSV.
        $scanSites = $this->scanSites();
        $scanSite = \in_array((string) ($params['scan_site'] ?? ''), $scanSites, true) ? (string) $params['scan_site'] : ($scanSites[0] ?? '');
        $scanAction = (string) ($params['scan_action'] ?? '');
        if ($scanAction !== '' && $scanSite !== '') {
            $token = (string) ($params['formToken'] ?? $params['scan_token'] ?? '');
            if (!$protection->validateToken($token, 'mignuti_consent', 'scan')) {
                return new HtmlResponse('Invalid form token', 403);
            }
            if (\method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }
            $scanner = GeneralUtility::makeInstance(Scanner::class);
            $back = ['tab' => 'scan', 'scan_site' => $scanSite];
            switch ($scanAction) {
                case 'start':
                    $scanner->start($scanSite);
                    $scanner->step($scanSite, 8.0);
                    break;
                case 'step':
                    $scanner->step($scanSite, 8.0);
                    break;
                case 'apply':
                    if ($request->getMethod() !== 'POST') {
                        return new HtmlResponse('Method not allowed', 405);
                    }
                    $keys = array_map('strval', (array) ($params['scan_keys'] ?? []));
                    $cats = array_map('strval', (array) ($params['scan_cat'] ?? []));
                    $where = $scanner->apply($scanSite, $keys, $cats);
                    $back['scan_done'] = $where !== '' ? $where : 'none';
                    break;
                case 'csv':
                    return $this->scanCsv($scanner->reportRows($scanSite));
            }

            return new RedirectResponse($this->url($moduleUrl, $back) . '#mc-scan', 303);
        }

        // Import from Cookiebot / sg_cookie_optin (WORD-125): preview → apply.
        $importAction = (string) ($params['import_action'] ?? '');
        if ($importAction !== '' && $scanSite !== '' && $request->getMethod() === 'POST') {
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_consent', 'import')) {
                return new HtmlResponse('Invalid form token', 403);
            }
            if (\method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }
            $importer = GeneralUtility::makeInstance(Importer::class);
            $back = ['tab' => 'import', 'scan_site' => $scanSite];
            try {
                if ($importAction === 'preview') {
                    $source = (string) ($params['import_source'] ?? '');
                    if ($source === 'sg') {
                        $data = $importer->readSg(GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($scanSite)->getRootPageId());
                    } else {
                        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($scanSite);
                        $referer = trim((string) ($params['import_referer'] ?? '')) ?: $site->getBase()->getHost();
                        $data = Importer::parseCookiebot($importer->fetchCookiebot(trim((string) ($params['import_cbid'] ?? '')), $referer));
                    }
                    $preview = $importer->preview($scanSite, $source === 'sg' ? 'sg_cookie_optin' : 'cookiebot', $data);
                    $back['import_done'] = $preview['rows'] === [] ? 'empty' : 'preview';
                } elseif ($importAction === 'apply') {
                    $res = $importer->apply($scanSite, array_map('intval', (array) ($params['import_pick'] ?? [])), !empty($params['import_texts']), !empty($params['import_color']));
                    $back['import_done'] = 'applied';
                    $back['import_n'] = $res['catalog'] . '-' . $res['custom'];
                }
            } catch (\Throwable $e) {
                $back['import_done'] = 'error';
            }

            return new RedirectResponse($this->url($moduleUrl, $back) . '#mc-import', 303);
        }

        // "Ask everyone again" (WORD-148): configVersion + 1 for one site. Administrators only, POST + token + confirmation.
        $allSites = $this->allSites();
        $siteId = \in_array((string) ($params['scan_site'] ?? ''), $allSites, true) ? (string) $params['scan_site'] : ($allSites[0] ?? '');
        if ($request->getMethod() === 'POST' && ($params['renew_action'] ?? '') === '1') {
            if (!$this->isAdmin()) {
                return new HtmlResponse('Forbidden', 403);
            }
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_consent', 'renew')) {
                return new HtmlResponse('Invalid form token', 403);
            }
            if (\method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }
            $back = ['tab' => 'overview', 'scan_site' => $siteId];
            if (($params['renew_confirm'] ?? '') !== '1') {
                $back['renew_done'] = 'confirm';
            } else {
                $res = $this->safe(static fn (): array => GeneralUtility::makeInstance(Importer::class)->bumpVersion($siteId), ['to' => '', 'where' => '']);
                $back['renew_done'] = $res['where'] === 'shadowed' ? 'shadowed' : ($res['where'] !== '' ? 'ok' : 'error');
                $back['renew_v'] = $res['to'];
            }

            return new RedirectResponse($this->url($moduleUrl, $back) . '#mc-renew', 303);
        }

        // WORD-147: the log table exists only after the database compare / extension:setup. Deployments often skip
        // that – show a notice instead of an exception, the other sections (scan, unclassified) keep working.
        $setupMissing = $this->safe(static function () use ($repo): bool {
            $repo->count(['period' => 'all', 'action' => '', 'id' => '', 'site' => '']);

            return false;
        }, true);
        $isAdmin = $this->isAdmin();
        $tab = $this->tab($params, $isAdmin);
        $page = max(1, (int) ($params['p'] ?? 1));
        $total = $setupMissing ? 0 : $repo->count($filter);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $rows = $setupMissing || $tab !== 'log' ? [] : array_map(static function (array $r): array {
            $r['date'] = date('Y-m-d H:i:s', (int) $r['crdate']);

            return $r;
        }, $repo->search($filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE));

        $stats = $setupMissing ? array_fill_keys(LogRepository::ACTIONS, 0) : $repo->stats(time() - 30 * 86400);
        $statsTotal = array_sum($stats);
        $chain = null;
        if (!$setupMissing && ($params['verify'] ?? '') === '1') {
            $chain = $repo->verifyChain();
            $chain['firstDateText'] = $chain['firstDate'] > 0 ? date('Y-m-d H:i', $chain['firstDate']) : '';
        }

        $hidden = [];
        parse_str((string) parse_url($moduleUrl, \PHP_URL_QUERY), $hidden);
        $base = $hidden + ['tab' => 'log', 'period' => $filter['period'], 'decision' => $filter['action'], 'id' => $filter['id'], 'site' => $filter['site']];
        $lang = $this->backendLanguage();
        $importer = GeneralUtility::makeInstance(Importer::class);
        $settings = $siteId !== '' ? $this->safe(static fn (): ?array => $importer->settingsFor($siteId, $lang), null) : null;
        $showImplied = $stats['implied'] > 0;
        foreach ($allSites as $id) {
            $showImplied = $showImplied || !\in_array((string) $this->safe(static fn () => $importer->setting($id, 'impliedConsent'), 'off'), ['', 'off'], true);
        }
        $ucNew = $this->safe(static fn (): int => GeneralUtility::makeInstance(UnclassifiedRepository::class)->countNew(), 0);
        $scanState = $siteId !== '' ? $this->safe(static fn (): array => GeneralUtility::makeInstance(Scanner::class)->state($siteId), []) : [];

        $vars = [
            'tab' => $tab,
            'tabs' => $this->tabLinks($moduleUrl, $tab, $isAdmin, $siteId),
            'isAdmin' => $isAdmin,
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'prevUrl' => $page > 1 ? $this->url($moduleUrl, $base + ['p' => $page - 1]) : '',
            'nextUrl' => $page < $pages ? $this->url($moduleUrl, $base + ['p' => $page + 1]) : '',
            'verifyUrl' => $this->url($moduleUrl, $base + ['verify' => '1']),
            'stats' => $stats,
            'statsTotal' => $statsTotal,
            'showImplied' => $showImplied,
            'chain' => $chain,
            'filter' => $filter,
            'periods' => array_map(fn (string $p): array => ['value' => $p, 'label' => $this->label('period.' . $p), 'selected' => $p === $filter['period']], self::PERIODS),
            'actions' => array_map(fn (string $a): array => ['value' => $a, 'label' => $this->label('filter.action.' . ($a !== '' ? $a : 'all')), 'selected' => $a === $filter['action']], array_merge([''], LogRepository::ACTIONS)),
            'sites' => array_map(static fn (string $s): array => ['value' => $s, 'selected' => $s === $filter['site']], $setupMissing ? [] : $repo->sites()),
            'setupMissing' => $setupMissing,
            'moduleUrl' => $moduleUrl,
            'hiddenFields' => array_map(static fn ($k, $v): array => ['name' => (string) $k, 'value' => (string) $v], array_keys($hidden), $hidden),
            'formToken' => $protection->generateToken('mignuti_consent', 'export'),
            'ucRows' => $tab === 'services' ? $this->unclassifiedRows() : [],
            'ucNew' => $ucNew,
            'ucToken' => $protection->generateToken('mignuti_consent', 'unclassified'),
            'serviceWarnings' => $this->serviceWarnings(),
            'ucDone' => \in_array($params['uc'] ?? '', ['assign', 'ignore', 'reset', 'delete'], true) ? (string) $params['uc'] : '',
            'site' => $this->siteVars($allSites, $siteId, $settings, $scanState),
            'cards' => $this->cards($siteId, $settings, $stats, $statsTotal, $ucNew, $scanState),
            'chart' => $tab === 'overview' && !$setupMissing ? $this->chart($repo->daily(strtotime('today') - 29 * 86400), $showImplied) : null,
            'renew' => [
                'token' => $isAdmin ? $protection->generateToken('mignuti_consent', 'renew') : '',
                'ok' => ($params['renew_done'] ?? '') === 'ok',
                'ok' => ($params['renew_done'] ?? '') === 'ok',
                'done' => \in_array($params['renew_done'] ?? '', ['ok', 'error', 'confirm', 'shadowed'], true) ? (string) $params['renew_done'] : '',
                'version' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['renew_v'] ?? '')),
            ],
            'services' => $tab === 'services' && $settings !== null ? $this->services($settings, $siteId, $lang) : [],
            'schedule' => $this->scheduleVars($siteId),
            'brand' => $this->brandVars($lang),
        ] + ($tab === 'scan' ? $this->scanVars($scanSites, $scanSite, $moduleUrl, $protection->generateToken('mignuti_consent', 'scan'), (string) ($params['scan_done'] ?? '')) : ['scan' => null])
          + ($tab === 'import' ? $this->importVars($scanSite, $protection->generateToken('mignuti_consent', 'import'), (string) ($params['import_done'] ?? ''), (string) ($params['import_n'] ?? '')) : ['import' => null]);
        if (\method_exists($protection, 'persistSessionToken')) {
            $protection->persistSessionToken();
        }

        return $this->render($request, $vars);
    }

    private function isAdmin(): bool
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return \is_object($user) && \method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    /**
     * Active tab: ?tab=, otherwise derived from older links/redirects (scan_done, import_done, uc, filter parameters).
     * Scan and import are for administrators only.
     *
     * @param array<string, mixed> $params
     */
    private function tab(array $params, bool $isAdmin): string
    {
        $tab = (string) ($params['tab'] ?? '');
        if (!\in_array($tab, self::TABS, true)) {
            $tab = match (true) {
                isset($params['scan_done']) || isset($params['scan_action']) => 'scan',
                isset($params['import_done']) => 'import',
                isset($params['uc']) => 'services',
                isset($params['verify']) || isset($params['p']) || isset($params['period']) || isset($params['decision']) || isset($params['id']) => 'log',
                default => 'overview',
            };
        }

        return !$isAdmin && \in_array($tab, self::ADMIN_TABS, true) ? 'overview' : $tab;
    }

    /** @return list<array{id: string, label: string, url: string, active: bool}> */
    private function tabLinks(string $moduleUrl, string $tab, bool $isAdmin, string $siteId): array
    {
        $out = [];
        foreach (self::TABS as $t) {
            if (!$isAdmin && \in_array($t, self::ADMIN_TABS, true)) {
                continue;
            }
            $out[] = ['id' => $t, 'label' => $this->label('tab.' . $t), 'url' => $this->url($moduleUrl, ['tab' => $t] + ($siteId !== '' ? ['scan_site' => $siteId] : [])), 'active' => $t === $tab];
        }

        return $out;
    }

    /** @return list<string> identifiers of all sites (every user of the module) */
    private function allSites(): array
    {
        return $this->safe(static fn (): array => array_map('strval', array_keys(GeneralUtility::makeInstance(SiteFinder::class)->getAllSites())), []);
    }

    /**
     * Footer line (1.0.4/1.0.5): version, "a product of Mignuti Media", help link. Logo is a file of the extension,
     * plain links with UTM parameters – nothing is loaded from outside, nothing is sent.
     *
     * @return array<string, string>
     */
    private function brandVars(string $lang): array
    {
        $version = $this->safe(static function (): string {
            $emconf = (string) @file_get_contents(ExtensionManagementUtility::extPath('mignuti_consent') . 'ext_emconf.php');

            return preg_match("/'version'\s*=>\s*'([0-9][0-9.]*)'/", $emconf, $m) ? $m[1] : '';
        }, '');
        $de = $lang === 'de';
        $utm = 'utm_source=typo3-mignuti-consent&utm_medium=backend&utm_campaign=module';

        return [
            'version' => $version,
            'home' => 'https://mignuti.com/' . ($de ? 'de/' : '') . '?' . $utm,
            'contact' => ($de ? 'https://mignuti.com/de/kontakt/' : 'https://mignuti.com/contact/') . '?plugin=consent&platform=typo3&' . $utm,
        ];
    }

    private function backendLanguage(): string
    {
        $lang = $GLOBALS['LANG'] ?? null;
        $code = \is_object($lang) && isset($lang->lang) ? (string) $lang->lang : '';

        return $code === 'de' ? 'de' : 'en';
    }

    /**
     * Site selection, banner URL and the link to the settings.
     *
     * @param list<string>              $sites
     * @param array<string, mixed>|null $settings
     * @param array<string, mixed>      $scanState
     * @return array<string, mixed>
     */
    private function siteVars(array $sites, string $siteId, ?array $settings, array $scanState): array
    {
        $bannerUrl = '';
        if ($siteId !== '') {
            $bannerUrl = $this->safe(static function () use ($siteId): string {
                $base = (string) GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId)->getBase();

                return ($base !== '' ? rtrim($base, '/') . '/' : '/') . '#consent-settings';
            }, '');
        }

        return [
            'id' => $siteId,
            'multi' => \count($sites) > 1,
            'options' => array_map(static fn (string $id): array => ['value' => $id, 'selected' => $id === $siteId], $sites),
            'bannerUrl' => $bannerUrl,
            'enabled' => $settings === null || !empty($settings['enable']),
            'version' => (string) ($settings['version'] ?? '1'),
            'settings' => $siteId !== '' ? $this->settingsLink($siteId) : ['url' => '', 'hint' => 'none'],
            'source' => $siteId !== '' ? $this->safe(static fn (): string => GeneralUtility::makeInstance(Importer::class)->settingsSource($siteId), 'unknown') : 'unknown',
        ];
    }

    /**
     * Link "Change settings": site settings editor (13: site_settings.edit, 14: site_configuration.editSettings),
     * constant editor of the root page (12–14 with a static template), TYPO3 11: module web_ts. A route that does not
     * exist gives a text hint instead.
     *
     * @return array{url: string, hint: string}
     */
    private function settingsLink(string $siteId): array
    {
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
            $source = GeneralUtility::makeInstance(Scanner::class)->configured($siteId)['source'];
        } catch (\Throwable $e) {
            return ['url' => '', 'hint' => 'none'];
        }
        $major = (new Typo3Version())->getMajorVersion();
        $root = $site->getRootPageId();
        if ($source === 'site') {
            $candidates = $major >= 13 ? [['site_configuration.editSettings', ['site' => $siteId]], ['site_settings.edit', ['site' => $siteId]]] : [];
            $hint = $major >= 13 ? 'site' : 'yaml';
        } elseif ($source === 'constants') {
            $candidates = $major >= 12
                ? [['web_typoscript_constanteditor', ['id' => $root, 'selectedCategory' => 'mignuti consent']]]
                : [['web_ts', ['id' => $root, 'SET' => ['function' => 'TYPO3\\CMS\\Tstemplate\\Controller\\TypoScriptTemplateConstantEditorModuleFunctionController', 'constant_editor_cat' => 'mignuti consent']]]];
            $hint = 'constants';
        } else {
            return ['url' => '', 'hint' => 'none'];
        }
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        foreach ($candidates as [$route, $args]) {
            try {
                return ['url' => (string) $uriBuilder->buildUriFromRoute($route, $args), 'hint' => $hint];
            } catch (\Throwable $e) {
                // route not available in this version → next candidate / text hint
            }
        }

        return ['url' => '', 'hint' => $hint];
    }

    /**
     * Status cards: banner, consent rate (30 days), services, last site scan.
     *
     * @param array<string, mixed>|null $settings
     * @param array<string, int>        $stats
     * @param array<string, mixed>      $scanState
     * @return array<string, mixed>
     */
    private function cards(string $siteId, ?array $settings, array $stats, int $statsTotal, int $ucNew, array $scanState): array
    {
        $catalog = 0;
        $custom = 0;
        if ($settings !== null) {
            $catalog = \count(ServiceCatalog::parse($settings['services'])['keys']);
            $custom = \count(ServiceCatalog::custom((string) $settings['custom']));
        }
        $status = (string) ($scanState['status'] ?? '');

        return [
            'rate' => $statsTotal > 0 ? (int) round($stats['accept'] * 100 / $statsTotal) : null,
            'accept' => $stats['accept'],
            'decisions' => $statsTotal,
            'catalog' => $catalog,
            'custom' => $custom,
            'unknown' => $ucNew,
            'scan' => $status === 'running' ? 'running' : (!empty($scanState['finished']) ? 'done' : 'never'),
            'scanDate' => !empty($scanState['finished']) ? date('Y-m-d H:i', (int) $scanState['finished']) : '',
            'scanAuth' => Scanner::needsAuth($scanState),
            'scanNew' => $status === 'done' && $siteId !== '' ? \count(array_filter($this->safe(static fn (): array => GeneralUtility::makeInstance(Scanner::class)->suggestions($siteId), []), static fn (array $s): bool => !$s['active'])) : 0,
        ];
    }

    /**
     * Daily bar chart (stacked) as SVG geometry, computed here so the template needs no arithmetic and no inline
     * styles. Plus the rows of the data table for screen readers and the 30-day totals.
     *
     * @param array<string, array<string, int>> $days
     * @return array<string, mixed>
     */
    private function chart(array $days, bool $showImplied): array
    {
        $actions = ['accept', 'save', 'reject', 'api'];
        if ($showImplied) {
            $actions[] = 'implied';
        }
        $max = 1;
        foreach ($days as $d) {
            $max = max($max, array_sum(array_intersect_key($d, array_flip($actions))));
        }
        // round the scale up to a "nice" number
        $step = 10 ** max(0, (int) floor(log10($max)));
        $scale = (int) (ceil($max / $step) * $step);
        $scale = $scale === $max && $max < 4 ? 4 : max($scale, 1);
        $left = 44;
        $top = 8;
        $height = 160;
        $slot = 22;
        $barW = 14;
        $bars = [];
        $rows = [];
        $i = 0;
        foreach ($days as $date => $d) {
            $x = $left + $i * $slot + ($slot - $barW) / 2;
            $y = $top + $height;
            $segments = [];
            foreach ($actions as $a) {
                $n = (int) ($d[$a] ?? 0);
                if ($n === 0) {
                    continue;
                }
                $h = round($n * $height / $scale, 2);
                $y -= $h;
                $segments[] = ['y' => round($y, 2), 'h' => $h, 'fill' => self::COLORS[$a], 'title' => $this->label('action.' . $a) . ': ' . $n];
            }
            $ts = strtotime($date);
            $sum = array_sum(array_intersect_key($d, array_flip($actions)));
            $bars[] = [
                'x' => $x,
                'segments' => $segments,
                'title' => date('d.m.', $ts) . ' – ' . $sum,
                'label' => $i % 5 === 0 || $i === \count($days) - 1 ? date('d.m.', $ts) : '',
                'labelX' => $x + $barW / 2,
            ];
            $rows[] = ['date' => date('Y-m-d', $ts), 'values' => array_map(static fn (string $a): int => (int) ($d[$a] ?? 0), $actions), 'sum' => $sum];
            ++$i;
        }
        $grid = [];
        foreach ([0, 0.5, 1] as $f) {
            $grid[] = ['y' => $top + $height - $f * $height, 'textY' => $top + $height - $f * $height + 4, 'value' => (string) round($scale * $f, 1)];
        }

        return [
            'width' => $left + \count($days) * $slot + 22,
            'height' => $top + $height + 24,
            'left' => $left,
            'textX' => $left - 6,
            'right' => $left + \count($days) * $slot,
            'labelY' => $top + $height + 18,
            'barW' => $barW,
            'bars' => $bars,
            'grid' => $grid,
            'rows' => $rows,
            'legend' => array_map(fn (string $a): array => ['id' => $a, 'label' => $this->label('action.' . $a), 'fill' => self::COLORS[$a]], $actions),
            'empty' => array_sum(array_column($rows, 'sum')) === 0,
        ];
    }

    /**
     * Services of the banner/dialog per category (same data as the cookie table: ServiceCatalog::payload()).
     *
     * @param array<string, mixed> $settings
     * @return list<array<string, mixed>>
     */
    private function services(array $settings, string $siteId, string $lang): array
    {
        $payload = $this->safe(static fn (): array => ServiceCatalog::payload($settings, $siteId), ['cats' => []]);
        $customNames = array_map(static fn (array $c): string => (string) $c['n'], ServiceCatalog::custom((string) $settings['custom']));
        $types = ServiceCatalog::LABELS[$lang]['types'];
        $byCat = [];
        foreach ($payload['cats'] as $cat) {
            $byCat[(string) $cat['id']] = $cat['services'];
        }
        $out = [];
        foreach (ServiceCatalog::CATEGORIES as $cat) {
            $services = [];
            foreach ($byCat[$cat] ?? [] as $svc) {
                $services[] = [
                    'name' => (string) $svc['n'],
                    'provider' => (string) ($svc['p'] ?? ''),
                    'origin' => \in_array((string) $svc['n'], $customNames, true) ? 'custom' : 'catalog',
                    'cookies' => array_map(static fn (array $k): array => ['name' => (string) $k[0], 'type' => $types[(string) $k[1]] ?? (string) $k[1], 'duration' => (string) ($k[2] ?? '')], (array) ($svc['k'] ?? [])),
                ];
            }
            // Category names as the banner shows them (texts of the site in the backend language, 1.0.1).
            $label = trim((string) ($settings['texts'][$cat . 'Label'] ?? ''));
            $out[] = ['id' => $cat, 'label' => $label !== '' ? $label : $this->label('scan.cat.' . $cat), 'enabled' => isset($byCat[$cat]), 'services' => $services, 'count' => \count($services)];
        }

        return $out;
    }

    /**
     * Instructions for the scheduled site scan.
     *
     * @return array<string, mixed>
     */
    private function scheduleVars(string $siteId): array
    {
        $bin = Environment::isComposerMode() ? 'vendor/bin/typo3' : 'typo3/sysext/core/bin/typo3';

        return [
            'command' => $bin . ' mignuti-consent:scan' . ($siteId !== '' ? ' ' . $siteId : '') . ' --mail=datenschutz@example.org',
            'site' => $siteId,
            'sender' => trim((string) ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? '')),
        ];
    }

    /**
     * Template variables of the section "Import" (WORD-125).
     *
     * @return array<string, mixed>
     */
    private function importVars(string $site, string $token, string $done, string $n): array
    {
        if ($site === '') {
            return ['import' => null];
        }
        $preview = $this->safe(static fn (): ?array => GeneralUtility::makeInstance(Importer::class)->lastPreview($site), null);
        $rows = [];
        foreach ((array) ($preview['rows'] ?? []) as $r) {
            $r['id'] = 'mc-import-' . (int) $r['i'];
            $r['catLabel'] = $this->label('scan.cat.' . $r['category']);
            $rows[] = $r;
        }
        $nums = array_map('intval', explode('-', $n . '-0'));

        return [
            'import' => [
                'site' => $site,
                'token' => $token,
                'rows' => $rows,
                'source' => (string) ($preview['source'] ?? ''),
                'title' => (string) ($preview['data']['title'] ?? ''),
                'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) ($preview['data']['color'] ?? '')) === 1 ? (string) $preview['data']['color'] : '',
                'doneMsg' => \in_array($done, ['preview', 'applied', 'empty', 'error'], true) ? $done : '',
                'nCatalog' => $nums[0],
                'nCustom' => $nums[1],
            ],
        ];
    }

    /** @return list<string> identifiers of all sites */
    private function scanSites(): array
    {
        // Site scan and import change the configuration of whole sites (settings.yaml / root template constants):
        // administrators only. Editors with access to the module see the log and the unclassified cookies.
        return $this->isAdmin() ? $this->allSites() : [];
    }

    /**
     * Template variables of the section "Site scan".
     *
     * @param list<string> $sites
     * @return array<string, mixed>
     */
    private function scanVars(array $sites, string $site, string $moduleUrl, string $token, string $done): array
    {
        if ($site === '') {
            return ['scan' => null];
        }
        $scanner = GeneralUtility::makeInstance(Scanner::class);
        $state = $this->safe(static fn (): array => $scanner->state($site), []);
        $status = (string) ($state['status'] ?? '');
        $suggestions = $status === 'done' ? $this->safe(static fn (): array => $scanner->suggestions($site), []) : [];
        foreach ($suggestions as &$s) {
            $s['id'] = 'mc-scan-' . $s['key'];
            $s['path'] = (string) parse_url($s['firstPage'], \PHP_URL_PATH);
            $s['catLabel'] = $this->label('scan.cat.' . $s['category']);
            $cur = $s['category'];
            $s['catOptions'] = array_map(fn (string $c): array => ['value' => $c, 'label' => $this->label('scan.cat.' . $c), 'selected' => $c === $cur], ServiceCatalog::CATEGORIES);
        }
        unset($s);
        $hosts = [];
        foreach ((array) ($state['hosts'] ?? []) as $host => $r) {
            $hosts[] = ['host' => (string) $host, 'label' => (string) $r['label'], 'count' => (int) $r['count'], 'path' => (string) parse_url((string) ($r['pages'][0] ?? ''), \PHP_URL_PATH), 'page' => (string) ($r['pages'][0] ?? '')];
        }
        $total = \count((array) ($state['urls'] ?? []));

        return [
            'scan' => [
                'site' => $site,
                'sites' => array_map(static fn (string $id): array => ['value' => $id, 'selected' => $id === $site], $sites),
                'multi' => \count($sites) > 1,
                'status' => $status,
                'running' => $status === 'running',
                'done' => $status === 'done',
                'error' => (string) ($state['error'] ?? ''),
                'pos' => (int) ($state['pos'] ?? 0),
                'total' => $total,
                'scanned' => (int) ($state['scanned'] ?? 0),
                'failed' => (int) ($state['failed'] ?? 0),
                'auth' => Scanner::needsAuth($state),
                'finished' => !empty($state['finished']) ? date('Y-m-d H:i', (int) $state['finished']) : '',
                'suggestions' => $suggestions,
                'hasNew' => array_filter($suggestions, static fn (array $s): bool => !$s['active']) !== [],
                'hosts' => $hosts,
                'source' => $this->safe(static fn (): string => $scanner->configured($site)['source'], 'none'),
                'token' => $token,
                'stepUrl' => $this->url($moduleUrl, ['tab' => 'scan', 'scan_action' => 'step', 'scan_site' => $site, 'scan_token' => $token]),
                'doneMsg' => \in_array($done, ['site', 'constants', 'none'], true) ? $done : '',
            ],
        ];
    }

    /** @param list<list<string>> $rows */
    private function scanCsv(array $rows): ResponseInterface
    {
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $cells) {
            $cells = array_map(static fn ($c): string => preg_match('/^[=+\-@\t\r]/', (string) $c) === 1 ? "'" . $c : (string) $c, $cells);
            fputcsv($out, $cells, ';', '"', '\\');
        }
        rewind($out);
        $body = new Stream('php://temp', 'w+b');
        $body->write((string) stream_get_contents($out));
        fclose($out);

        return (new Response())->withBody($body)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="mignuti-consent-scan-' . date('Y-m-d') . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array<string, mixed> $params
     * @return array{period: string, action: string, id: string, site: string, since: int}
     */
    private function filter(array $params): array
    {
        $period = (string) ($params['period'] ?? '30');
        $period = \in_array($period, self::PERIODS, true) ? $period : '30';
        $action = (string) ($params['decision'] ?? '');
        $id = strtolower(trim((string) ($params['id'] ?? '')));

        return [
            'period' => $period,
            'action' => \in_array($action, LogRepository::ACTIONS, true) ? $action : '',
            'id' => preg_match('/^[a-f0-9]{1,32}$/', $id) === 1 ? $id : '',
            'site' => substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($params['site'] ?? '')) ?? '', 0, 64),
            'since' => $period === 'all' ? 0 : time() - (int) $period * 86400,
        ];
    }

    /** @param array<string, mixed> $filter */
    private function csv(LogRepository $repo, array $filter): ResponseInterface
    {
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for spreadsheet programs
        fputcsv($out, ['time_utc', 'site', 'consent_id', 'banner_version', 'preferences', 'statistics', 'marketing', 'action', 'language', 'page', 'entry_hash'], ';', '"', '\\');
        $repo->each($filter, static function (array $r) use ($out): void {
            $cells = [gmdate('Y-m-d\TH:i:s\Z', (int) $r['crdate']), $r['site'], $r['consent_id'], $r['config_version'],
                $r['preferences'], $r['statistics'], $r['marketing'], $r['action'], $r['language'], $r['page'], $r['entry_hash'] ?? ''];
            // No formula injection when the file is opened in a spreadsheet program.
            $cells = array_map(static fn ($c): string => preg_match('/^[=+\-@\t\r]/', (string) $c) === 1 ? "'" . $c : (string) $c, $cells);
            fputcsv($out, $cells, ';', '"', '\\');
        });
        rewind($out);
        $body = new Stream('php://temp', 'w+b');
        $body->write((string) stream_get_contents($out));
        fclose($out);

        return (new Response())->withBody($body)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="mignuti-consent-log-' . date('Y-m-d') . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $vars */
    private function render(ServerRequestInterface $request, array $vars): ResponseInterface
    {
        $container = GeneralUtility::getContainer();
        $factory = $container->has(ModuleTemplateFactory::class) ? $container->get(ModuleTemplateFactory::class) : GeneralUtility::makeInstance(ModuleTemplateFactory::class);
        /** @var ModuleTemplate $moduleTemplate */
        $moduleTemplate = $factory->create($request);
        $title = $this->label('module.title');
        if (\method_exists($moduleTemplate, 'setTitle')) {
            $moduleTemplate->setTitle($title);
        }
        if (\method_exists($moduleTemplate, 'renderResponse')) {
            $moduleTemplate->assignMultiple($vars); // TYPO3 12.4+

            return $moduleTemplate->renderResponse('LogModule/Index');
        }
        // TYPO3 11.5
        $view = GeneralUtility::makeInstance(StandaloneView::class);
        $view->setTemplateRootPaths(['EXT:mignuti_consent/Resources/Private/Templates/']);
        $view->setPartialRootPaths(['EXT:mignuti_consent/Resources/Private/Partials/']);
        $view->setTemplate('LogModule/Index11');
        $view->assignMultiple($vars);
        $moduleTemplate->setContent($view->render());

        return new HtmlResponse($moduleTemplate->renderContent());
    }

    /** Assign / ignore / reset / delete one unclassified name. Returns the action done ('' = nothing). */
    private function unclassifiedAction(string $action, int $uid, string $service): string
    {
        $repo = GeneralUtility::makeInstance(UnclassifiedRepository::class);
        $row = null;
        foreach ($repo->list() as $r) {
            if ((int) $r['uid'] === $uid) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            return '';
        }
        switch ($action) {
            case 'assign':
                if (!isset($this->choices((string) $row['site'])[$service])) {
                    return '';
                }
                $repo->setStatus($uid, UnclassifiedRepository::ASSIGNED, $service);
                break;
            case 'ignore':
                $repo->setStatus($uid, UnclassifiedRepository::IGNORED);
                break;
            case 'reset':
                $repo->setStatus($uid, UnclassifiedRepository::NEW);
                break;
            case 'delete':
                $repo->delete($uid);
                break;
            default:
                return '';
        }
        // The dialog data (static JSON referenced from the cached pages) is rebuilt with the next page rendering.
        try {
            GeneralUtility::makeInstance(CacheManager::class)->flushCachesInGroup('pages');
        } catch (\Throwable $e) {
        }

        return $action;
    }

    /** @return list<array<string, mixed>> */
    private function unclassifiedRows(): array
    {
        $rows = $this->safe(static fn (): array => GeneralUtility::makeInstance(UnclassifiedRepository::class)->list(), []);
        $cache = [];
        foreach ($rows as &$r) {
            $site = (string) $r['site'];
            $cache[$site] ??= $this->choices($site);
            $r['firstText'] = date('Y-m-d H:i', (int) $r['first_seen']);
            $r['lastText'] = date('Y-m-d H:i', (int) $r['last_seen']);
            $r['serviceName'] = (int) $r['status'] === UnclassifiedRepository::ASSIGNED ? ($cache[$site][(string) $r['service']] ?? (string) $r['service']) : '';
            $r['choices'] = array_map(static fn ($k, $n): array => ['key' => (string) $k, 'name' => $n], array_keys($cache[$site]), $cache[$site]);
        }
        unset($r);

        return $rows;
    }

    /**
     * Services a name of this site can be assigned to: those of the site settings (site set), otherwise – sites
     * configured by constants – the whole catalog.
     *
     * @return array<string, string>
     */
    private function choices(string $site): array
    {
        $settings = ['services' => [], 'custom' => ''];
        try {
            $s = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($site)->getSettings();
            $v = Renderer::siteSetting($s, 'services');
            $settings['services'] = \is_array($v) ? $v : (string) $v;
            $settings['custom'] = (string) ($s->get(Renderer::PREFIX . 'customServices') ?? '');
        } catch (\Throwable $e) {
        }
        if (ServiceCatalog::keys($settings['services']) === []) {
            $settings['services'] = array_keys(ServiceCatalog::catalog());
        }

        return ServiceCatalog::choices($settings);
    }

    /**
     * Invalid entries in the setting "services" of all sites (site settings): unknown keys, invalid categories.
     *
     * @return list<array{site: string, entry: string, kind: string, fallback: string}>
     */
    private function serviceWarnings(): array
    {
        $out = [];
        try {
            foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
                $v = Renderer::siteSetting($site->getSettings(), 'services');
                foreach (ServiceCatalog::parse(\is_array($v) ? $v : (string) $v)['warnings'] as [$entry, $kind, $fallback]) {
                    $out[] = ['site' => $site->getIdentifier(), 'entry' => $entry, 'kind' => $kind, 'fallback' => $fallback];
                }
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @param T $default
     * @return T
     */
    private function safe(callable $fn, $default)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return $default; // table not created yet
        }
    }

    private function formProtection(ServerRequestInterface $request): AbstractFormProtection
    {
        if (\method_exists(FormProtectionFactory::class, 'createFromRequest')) {
            return GeneralUtility::getContainer()->get(FormProtectionFactory::class)->createFromRequest($request);
        }

        return FormProtectionFactory::get(); // TYPO3 11
    }

    /** @param array<string, mixed> $params */
    private function url(string $moduleUrl, array $params): string
    {
        // Keep the query of the module URL (route token): without it TYPO3 13/14 treat the link as a deep link and
        // load the whole backend into the module frame.
        $path = (string) strtok($moduleUrl, '?');
        $query = [];
        parse_str((string) parse_url($moduleUrl, \PHP_URL_QUERY), $query);

        return $path . '?' . http_build_query(array_merge($query, $params));
    }

    private function label(string $key): string
    {
        $lang = $GLOBALS['LANG'] ?? null;
        $v = \is_object($lang) && \method_exists($lang, 'sL') ? (string) $lang->sL(self::LL . $key) : '';

        return $v !== '' ? $v : $key;
    }
}
