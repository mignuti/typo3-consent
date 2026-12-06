<?php

declare(strict_types=1);

namespace Mignuti\Consent\Frontend;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * Builds the frontend output of Mignuti Consent from the site settings (site set) or the TypoScript
 * constants (static template), see Configuration/TypoScript/setup.typoscript:
 *  - head(): Google Consent Mode v2 default (inline, static content → CSP hash) + the deferred script,
 *  - body(): banner, settings dialog, floating button and the JSON configuration.
 * Every value is validated here and escaped on output. No external resources.
 */
final class Renderer
{
    public const PREFIX = 'plugin.tx_mignuticonsent.';
    public const COOKIE = 'mignuti_consent';
    public const LOG_PATH = 'mignuti-consent/log';
    public const UNCLASSIFIED_PATH = 'mignuti-consent/unclassified';

    /**
     * Microsoft UET Consent Mode (optional): ad_storage denied by default, "update" for returning visitors with
     * marketing consent. Static content (CSP hash in Configuration/ContentSecurityPolicies.php), see
     * https://learn.microsoft.com/en-us/advertising/msa-help/hlp_ba_conc_uet_consent
     */
    public const UET_JS = "(function(w,d){var s=d.currentScript,v=s.getAttribute('data-v'),e=s.getAttribute('data-c')||'',"
        . "m=d.cookie.match(/(?:^|; )mignuti_consent=([^;]*)/),c=m?decodeURIComponent(m[1]).split('|'):[],q=w.uetq=w.uetq||[];"
        . "q.push('consent','default',{ad_storage:'denied'});"
        . "if(c[0]===v&&c[2]&&c[2].charAt(2)==='1'&&e.charAt(2)==='1')q.push('consent','update',{ad_storage:'granted'})"
        . "})(window,document);";

    /**
     * Inline Consent Mode snippet. Must stay byte-identical (its SHA-256 is added to script-src in
     * Configuration/ContentSecurityPolicies.php). Version and enabled categories come from data attributes.
     * Cookie format: <version>|<consent id>|<preferences><statistics><marketing>|<timestamp base36>.
     */
    public const CONSENT_MODE_JS = "(function(w,d){var s=d.currentScript,v=s.getAttribute('data-v'),e=s.getAttribute('data-c')||'',"
        . "m=d.cookie.match(/(?:^|; )mignuti_consent=([^;]*)/),c=m?decodeURIComponent(m[1]).split('|'):[],D='denied',G='granted';"
        . "function g(){(w.dataLayer=w.dataLayer||[]).push(arguments)}w.gtag=w.gtag||g;"
        . "function f(i){return c[2].charAt(i)==='1'&&e.charAt(i)==='1'?G:D}"
        . "g('consent','default',{ad_storage:D,ad_user_data:D,ad_personalization:D,analytics_storage:D,functionality_storage:D,personalization_storage:D,security_storage:G,wait_for_update:500});"
        . "if(c[0]===v&&c[2])g('consent','update',{ad_storage:f(2),ad_user_data:f(2),ad_personalization:f(2),analytics_storage:f(1),functionality_storage:f(0),personalization_storage:f(0)})"
        . "})(window,document);";

    private const JSON_FLAGS = \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

    /** @var ContentObjectRenderer|null TYPO3 11 sets the property directly, 12+ calls setContentObjectRenderer(). */
    public $cObj;

    public function setContentObjectRenderer(ContentObjectRenderer $cObj): void
    {
        $this->cObj = $cObj;
    }

    /**
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function head(string $content, array $conf, ?ServerRequestInterface $request = null): string
    {
        $s = $this->settings($conf, $request);
        if (!$s['enable']) {
            return '';
        }
        $out = '';
        if ($s['consentMode']) {
            $out .= '<script data-mig-top data-mig-nonce data-v="' . $this->e($s['version']) . '" data-c="' . $s['cats'] . '">'
                . self::CONSENT_MODE_JS . '</script>' . "\n";
        }
        if ($s['uet']) {
            $out .= '<script data-mig-top data-mig-nonce data-v="' . $this->e($s['version']) . '" data-c="' . $s['cats'] . '">'
                . self::UET_JS . '</script>' . "\n";
        }

        // Preload the stylesheet from the HTML: otherwise the script discovers it only after it has run
        // (HTML → JS → CSS), and Lighthouse's simulated LCP pays for the whole chain (WORD-120).
        // The script still applies it non-blocking (media=print → all), so first paint is not delayed.
        return $out . '<link rel="preload" href="' . $this->e($this->asset('Css/mignuti-consent.min.css')) . '" as="style">'
            . '<script defer src="' . $this->e($this->asset('JavaScript/mignuti-consent.min.js')) . '" data-mig-nonce></script>';
    }

    /**
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function body(string $content, array $conf, ?ServerRequestInterface $request = null): string
    {
        $s = $this->settings($conf, $request);
        if (!$s['enable']) {
            return '';
        }
        $t = $s['texts'];
        $f = Texts::FIXED[$s['lang']];
        $links = $this->links($s, $t);
        $layout = 'mig-consent-layout-' . $s['layout'];
        // Optional implied consent (off by default, see the setting impliedConsent): a note in the banner.
        $implied = '';
        if ($s['implied'] !== 'off') {
            $note = $s['impliedTextSet'] || $s['implied'] === 'scroll' ? $t['impliedText'] : $f['impliedNavigate'];
            $implied = '<p class="mig-consent-banner__text mig-consent-banner__implied">' . $this->e($note) . '</p>';
        }
        $settingsClass = 'mig-consent-btn' . ($s['secondary'] === 'outline' ? ' mig-consent-btn--outline' : '');

        $h = '<div id="mig-consent-banner" data-nosnippet class="mig-consent-banner ' . $layout . '" role="region" aria-label="' . $this->e($f['region']) . '" tabindex="-1" hidden>'
            . '<div class="mig-consent-banner__body">'
            . '<h2 class="mig-consent-banner__title">' . $this->e($t['bannerTitle']) . '</h2>'
            . '<p class="mig-consent-banner__text">' . $this->e($t['bannerText']) . ($links !== '' ? ' ' . $links : '') . '</p>'
            . $implied
            . '</div><div class="mig-consent-banner__actions' . ($s['reject'] ? '' : ' mig-consent-banner__actions--2') . '">'
            . '<button type="button" class="mig-consent-btn" data-mc="accept">' . $this->e($t['accept']) . '</button>'
            . ($s['reject'] ? '<button type="button" class="mig-consent-btn" data-mc="reject">' . $this->e($t['reject']) . '</button>' : '')
            . '<button type="button" class="' . $settingsClass . '" data-mc="settings" aria-haspopup="dialog" aria-expanded="false">' . $this->e($t['settings']) . '</button>'
            . '</div></div>';

        $h .= '<div id="mig-consent-modal" data-nosnippet class="mig-consent-modal" role="dialog" aria-modal="true" aria-labelledby="mig-consent-modal-title" aria-describedby="mig-consent-modal-desc" hidden>'
            . '<div class="mig-consent-modal__backdrop" data-mc="close"></div>'
            . '<div class="mig-consent-modal__dialog">'
            . '<button type="button" class="mig-consent-modal__close" data-mc="close" aria-label="' . $this->e($f['close']) . '"><span aria-hidden="true">&times;</span></button>'
            . '<h2 class="mig-consent-modal__title" id="mig-consent-modal-title">' . $this->e($t['dialogTitle']) . '</h2>'
            . '<form data-mc-form>'
            . $this->tabs($f)
            . '<div class="mig-consent-panel" role="tabpanel" id="mig-consent-panel-consent" aria-labelledby="mig-consent-tab-consent">'
            . '<p class="mig-consent-modal__text" id="mig-consent-modal-desc">' . $this->e($t['dialogText']) . '</p>'
            . '<fieldset class="mig-consent-options"><legend class="mig-consent-sr">' . $this->e($f['legend']) . '</legend>'
            . $this->option('', $t['necessaryLabel'], $t['necessaryDesc']);
        foreach (['preferences', 'statistics', 'marketing'] as $i => $cat) {
            if ($s['cats'][$i] === '1') {
                $h .= $this->option($cat, $t[$cat . 'Label'], $t[$cat . 'Desc']);
            }
        }
        $h .= '</fieldset></div>'
            . '<div class="mig-consent-panel" role="tabpanel" id="mig-consent-panel-details" aria-labelledby="mig-consent-tab-details" tabindex="0" hidden>'
            . '<div class="mig-consent-details" data-mc-details data-error="' . $this->e($f['loadError']) . '"><p>' . $this->e($f['loading']) . '</p></div></div>'
            . '<div class="mig-consent-panel" role="tabpanel" id="mig-consent-panel-about" aria-labelledby="mig-consent-tab-about" tabindex="0" hidden>'
            . '<div class="mig-consent-about" data-mc-about><p>' . $this->e($f['loading']) . '</p></div></div>'
            . '<div class="mig-consent-modal__actions">'
            . '<button type="submit" class="mig-consent-btn">' . $this->e($t['save']) . '</button>'
            . '<button type="button" class="mig-consent-btn" data-mc="accept">' . $this->e($t['acceptAll']) . '</button>'
            . '<button type="button" class="mig-consent-btn" data-mc="reject">' . $this->e($t['rejectAll']) . '</button>'
            . '</div></form>'
            . '<div class="mig-consent-modal__meta"><p class="mig-consent-idbox" data-mc-idbox hidden><span data-mc-id hidden></span> '
            . '<button type="button" class="mig-consent-copy" data-mc-copy data-done="' . $this->e($f['copied']) . '"><span data-mc-copy-label aria-live="polite">' . $this->e($f['copy']) . '</span></button></p>'
            . ($links !== '' ? '<p class="mig-consent-modal__links">' . $links . '</p>' : '') . '</div>'
            . '</div></div>';

        if ($s['fab']) {
            $h .= '<button type="button" id="mig-consent-fab" class="mig-consent-fab" data-mc="open" aria-haspopup="dialog" aria-expanded="false" aria-label="' . $this->e($f['fabAria']) . '" hidden>'
                . '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 2 4 5v6c0 5.25 3.4 9.74 8 11 4.6-1.26 8-5.75 8-11V5l-8-3Zm0 2.18 6 2.25V11c0 4.2-2.63 7.86-6 8.93C8.63 18.86 6 15.2 6 11V6.43l6-2.25Z"/></svg>'
                . '<span class="mig-consent-fab__label">' . $this->e($t['fabLabel']) . '</span></button>';
        }

        $radius = Ci::RADII[$s['radius']];
        $config = [
            'v' => $s['version'],
            'c' => $s['cats'],
            'd' => $s['days'],
            'l' => $s['log'] ? $this->endpoint($request, self::LOG_PATH) : '',
            'cb' => $s['compat'] ? 1 : 0,
            'cm' => $s['consentMode'] ? 1 : 0,
            'css' => $this->asset('Css/mignuti-consent.min.css'),
            'sc' => $s['scheme'],
            'ci' => [
                'light' => Ci::vars($s['accent'], 'light', $radius),
                'dark' => Ci::vars($s['accent'], 'dark', $radius),
            ],
            't' => ['saved' => $f['saved'], 'id' => $f['idLabel'], 'change' => $f['change']],
            // Dialog tabs "Details" / "About cookies": static JSON, fetched only when the dialog opens.
            'sv' => ServiceCatalog::fileUrl($s, $this->siteId($request)),
            'u' => $s['unclassified'] ? $this->endpoint($request, self::UNCLASSIFIED_PATH) : '',
            'ue' => $s['uet'] ? 1 : 0,
        ];
        if ($s['implied'] !== 'off') {
            // Implied consent: mode + paths where it never applies (privacy policy, imprint).
            $config['ic'] = $s['implied'];
            $config['ix'] = $this->exemptPaths($s);
        }
        $json = \json_encode($config, self::JSON_FLAGS);
        if (!\is_string($json)) {
            return '';
        }
        $strip = $s['compat'] && $s['removeCookiebot'] ? ' data-mig-strip="1"' : '';
        if ($s['originalLink']) {
            // Read by the middleware: link label in the page language (WORD-122).
            $strip .= ' data-mig-origlink="' . $this->e($f['originalLink']) . '"';
        }

        return $h . '<script type="application/json" id="mig-consent-config"' . $strip . '>' . $json . '</script>'
            . $this->declarationTemplate($s, $conf, $request);
    }

    /**
     * Cookiebot migration (WORD-144): on the privacy page the Cookiebot cookie declaration (cd.js) listed all
     * cookies. The middleware replaces that script with the content of this template – the same cookie table as
     * the content element, rendered on the server (works on cached pages, no JavaScript). Other pages get the
     * plain "change settings" button as before.
     *
     * @param array<string, mixed> $s
     * @param array<string, mixed> $conf
     */
    private function declarationTemplate(array $s, array $conf, ?ServerRequestInterface $request): string
    {
        if (!$s['compat'] || !$s['removeCookiebot'] || $s['privacy'] <= 0) {
            return '';
        }
        $request = $request ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $routing = $request instanceof ServerRequestInterface ? $request->getAttribute('routing') : null;
        $pageId = \is_object($routing) && \method_exists($routing, 'getPageId') ? (int) $routing->getPageId() : 0;
        if ($pageId !== $s['privacy']) {
            return '';
        }

        return '<template id="mig-consent-declaration">' . $this->table('', $conf, $request) . '</template>';
    }

    /**
     * WAI-ARIA tabs (keyboard: arrow keys, Home, End – see the shared dialog code in the script).
     *
     * @param array<string, string> $f
     */
    /**
     * Cookie table for the privacy policy (WORD-126): content elements "mignuticonsent_table" /
     * "mignuticonsent_tabletext" and lib.mignutiConsentTable. Options: showText (1 = text block per service),
     * showButton (0 = no "change privacy settings" button).
     *
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function table(string $content, array $conf, ?ServerRequestInterface $request = null): string
    {
        $request = $request ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $s = $this->settings($conf, $request);
        $payload = ServiceCatalog::payload($s, $this->siteId($request));
        $flag = static fn (string $key, bool $default): bool => isset($conf[$key]) ? !\in_array(strtolower(trim((string) $conf[$key])), ['0', 'false', 'no', ''], true) : $default;

        // Stylesheet only once per page (several table elements on one page).
        static $cssDone = false;
        $css = $cssDone ? '' : $this->asset('Css/mignuti-consent-table.min.css');
        $cssDone = true;

        return CookieTable::render($payload, $s['lang'], $flag('showText', false), $flag('showButton', true), $css);
    }

    private function tabs(array $f): string
    {
        $out = '<div class="mig-consent-tabs" role="tablist" aria-label="' . $this->e($f['tabs']) . '">';
        foreach (['consent' => 'tabConsent', 'details' => 'tabDetails', 'about' => 'tabAbout'] as $id => $key) {
            $first = $id === 'consent';
            $out .= '<button type="button" class="mig-consent-tab" role="tab" id="mig-consent-tab-' . $id . '" aria-controls="mig-consent-panel-' . $id . '"'
                . ' aria-selected="' . ($first ? 'true' : 'false') . '" tabindex="' . ($first ? '0' : '-1') . '">' . $this->e($f[$key]) . '</button>';
        }

        return $out . '</div>';
    }

    private function siteId(?ServerRequestInterface $request): string
    {
        $request = $request ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $site = $request instanceof ServerRequestInterface ? $request->getAttribute('site') : null;

        return \is_object($site) && \method_exists($site, 'getIdentifier') ? substr((string) $site->getIdentifier(), 0, 64) : '';
    }

    private function option(string $cat, string $label, string $desc): string
    {
        $input = $cat === ''
            ? '<input type="checkbox" checked disabled>'
            : '<input type="checkbox" name="' . $cat . '" value="1" data-mc-cat>';

        return '<label class="mig-consent-option">' . $input . '<span class="mig-consent-option__text">'
            . '<span class="mig-consent-option__label">' . $this->e($label) . '</span>'
            . '<span class="mig-consent-option__desc">' . $this->e($desc) . '</span></span></label>';
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, string> $t
     */
    private function links(array $s, array $t): string
    {
        $out = [];
        foreach (['privacy' => 'privacyLink', 'imprint' => 'imprintLink'] as $key => $label) {
            $url = $this->pageUrl($s[$key]);
            if ($url !== '') {
                $out[] = '<a class="mig-consent-link" href="' . $this->e($url) . '">' . $this->e($t[$label]) . '</a>';
            }
        }

        return implode(' · ', $out);
    }

    /**
     * URL paths of the privacy policy and imprint pages (no implied consent there, links to them do not count).
     *
     * @param array<string, mixed> $s
     * @return list<string>
     */
    private function exemptPaths(array $s): array
    {
        $out = [];
        foreach (['privacy', 'imprint'] as $key) {
            $path = (string) parse_url($this->pageUrl($s[$key]), \PHP_URL_PATH);
            if ($path !== '') {
                $out[] = $path;
            }
        }

        return array_values(array_unique($out));
    }

    private function pageUrl(int $pageId): string
    {
        if ($pageId <= 0 || !$this->cObj instanceof ContentObjectRenderer) {
            return '';
        }
        try {
            return (string) $this->cObj->typoLink_URL(['parameter' => $pageId]);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Endpoint below the site base (e.g. /mignuti-consent/log), see Middleware\LogEndpoint. */
    private function endpoint(?ServerRequestInterface $request, string $path): string
    {
        $base = '/';
        $site = $request instanceof ServerRequestInterface ? $request->getAttribute('site') : null;
        if (\is_object($site) && \method_exists($site, 'getBase')) {
            $base = '/' . trim((string) $site->getBase()->getPath(), '/') . '/';
            $base = $base === '//' ? '/' : $base;
        }

        return $base . $path;
    }

    private function asset(string $file): string
    {
        $ext = 'EXT:mignuti_consent/Resources/Public/' . $file;
        $abs = GeneralUtility::getFileAbsFileName($ext);
        try {
            $url = \method_exists(PathUtility::class, 'getPublicResourceWebPath')
                ? PathUtility::getPublicResourceWebPath($ext)
                : PathUtility::getAbsoluteWebPath($abs);
        } catch (\Throwable $e) {
            $url = PathUtility::getAbsoluteWebPath($abs);
        }
        $mtime = $abs !== '' && is_file($abs) ? (int) filemtime($abs) : 0;

        return $url . ($mtime > 0 ? '?v=' . base_convert((string) $mtime, 10, 36) : '');
    }

    /**
     * Reads and validates all settings. Site settings (site set) win; the TypoScript "settings." array
     * (constants of the static template) is the fallback.
     *
     * @param array<string, mixed> $conf
     * @return array<string, mixed>
     */
    /**
     * A site setting by key below plugin.tx_mignuticonsent. TYPO3 12 keeps settings.yaml as a nested array and its
     * get() only knows top-level and flattened scalar keys, so a list (services) is not found there – walk the
     * nested array then (WORD-132). TYPO3 13+ returns the list directly.
     */
    public static function siteSetting(mixed $siteSettings, string $key): mixed
    {
        if (!\is_object($siteSettings) || !\method_exists($siteSettings, 'get')) {
            return null;
        }
        try {
            $v = $siteSettings->get(self::PREFIX . $key);
            if ($v !== null || !\method_exists($siteSettings, 'getAll')) {
                return $v;
            }
            $node = $siteSettings->getAll();
            foreach (explode('.', self::PREFIX . $key) as $part) {
                if (!\is_array($node) || !\array_key_exists($part, $node)) {
                    return null;
                }
                $node = $node[$part];
            }

            return $node;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function settings(array $conf, ?ServerRequestInterface $request): array
    {
        $request = $request ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $ts = isset($conf['settings.']) && \is_array($conf['settings.']) ? $conf['settings.'] : [];
        $site = $request instanceof ServerRequestInterface ? $request->getAttribute('site') : null;
        $siteSettings = \is_object($site) && \method_exists($site, 'getSettings') ? $site->getSettings() : null;

        $get = static function (string $key) use ($ts, $siteSettings) {
            if (\is_object($siteSettings) && \method_exists($siteSettings, 'get')) {
                try {
                    $v = $siteSettings->get(self::PREFIX . $key);
                } catch (\Throwable $e) {
                    $v = null;
                }
                if ($v !== null && !\is_array($v)) {
                    return $v;
                }
            }
            $node = $ts;
            $parts = explode('.', $key);
            $last = array_pop($parts);
            foreach ($parts as $p) {
                $node = isset($node[$p . '.']) && \is_array($node[$p . '.']) ? $node[$p . '.'] : [];
            }
            $v = $node[$last] ?? null;
            if (\is_string($v) && str_starts_with($v, '{$')) {
                return null; // constant not defined
            }

            return \is_scalar($v) ? $v : null;
        };
        // Catalog keys: list in the site settings (stringlist), comma separated string as constant.
        $services = [];
        if (\is_object($siteSettings) && \method_exists($siteSettings, 'get')) {
            try {
                $v = self::siteSetting($siteSettings, 'services');
                $services = \is_array($v) ? $v : [];
            } catch (\Throwable $e) {
                $services = [];
            }
        }

        return self::build($get, $services, $this->language($request));
    }

    /**
     * Validated settings from a value reader ($get: key below plugin.tx_mignuticonsent → scalar or null). Shared by
     * the frontend (site settings + TypoScript) and the backend module (site settings + root template constants).
     *
     * @param callable(string): mixed $get
     * @param mixed                   $services list from the site settings ([] = read "services" via $get)
     * @return array<string, mixed>
     */
    public static function build(callable $get, $services, string $lang): array
    {
        $bool = static function (string $key, bool $default) use ($get): bool {
            $v = $get($key);
            if ($v === null) {
                return $default;
            }
            if ($v === '') {
                return false; // site settings: bool false becomes an empty constant
            }
            if (\is_bool($v)) {
                return $v;
            }

            return !\in_array(strtolower(trim((string) $v)), ['0', 'false', 'off', 'no'], true);
        };
        $int = static function (string $key, int $default, int $min, int $max) use ($get): int {
            $v = $get($key);
            if ($v === null || $v === '' || !is_numeric($v)) {
                return $default;
            }

            return max($min, min($max, (int) $v));
        };
        $enum = static function (string $key, array $allowed) use ($get): string {
            $v = trim((string) ($get($key) ?? ''));

            return \in_array($v, $allowed, true) ? $v : $allowed[0];
        };

        $version = trim((string) ($get('configVersion') ?? '1'));
        if (preg_match('/^[A-Za-z0-9_-]{1,20}$/', $version) !== 1) {
            $version = '1';
        }
        $lang = $lang === 'de' ? 'de' : 'en';
        if (!\is_array($services) || $services === []) {
            $services = (string) ($get('services') ?? '');
        }
        $texts = [];
        $textSet = [];
        foreach (Texts::KEYS as $k) {
            $v = trim((string) ($get('text.' . $lang . '.' . $k) ?? ''));
            $texts[$k] = $v !== '' ? $v : Texts::DEFAULTS[$lang][$k];
            $textSet[$k] = $v !== '';
        }

        return [
            'enable' => $bool('enable', true),
            'version' => $version,
            'days' => $int('lifetimeDays', 365, 1, 730),
            'privacy' => $int('privacyPage', 0, 0, \PHP_INT_MAX),
            'imprint' => $int('imprintPage', 0, 0, \PHP_INT_MAX),
            'cats' => ($bool('enablePreferences', true) ? '1' : '0') . ($bool('enableStatistics', true) ? '1' : '0') . ($bool('enableMarketing', true) ? '1' : '0'),
            'fab' => $bool('floatingButton', true),
            'consentMode' => $bool('consentMode', true),
            'compat' => $bool('cookiebotCompat', true),
            'removeCookiebot' => $bool('removeCookiebot', true),
            'originalLink' => $bool('originalLink', true),
            'log' => $bool('log', true),
            'uet' => $bool('uetConsentMode', false),
            'unclassified' => $bool('unclassified', true),
            'services' => $services,
            'custom' => (string) ($get('customServices') ?? ''),
            'accent' => Ci::hex((string) ($get('accentColor') ?? '#0f6b5c')),
            'scheme' => $enum('colorScheme', Ci::SCHEMES),
            'layout' => $enum('layout', Ci::LAYOUTS),
            'radius' => $enum('cornerRadius', ['soft', 'sharp', 'round']),
            'reject' => $bool('rejectOnFirstLayer', true),
            'implied' => $enum('impliedConsent', ['off', 'scroll', 'navigate']),
            'secondary' => $enum('secondaryStyle', ['filled', 'outline']),
            'lang' => $lang,
            'texts' => $texts,
            'impliedTextSet' => $textSet['impliedText'],
        ];
    }

    /** "de" for German site languages, otherwise "en". TYPO3 12+: Locale object, 11: string/two-letter code. */
    private function language(?ServerRequestInterface $request): string
    {
        $language = $request instanceof ServerRequestInterface ? $request->getAttribute('language') : null;
        $code = '';
        if (\is_object($language)) {
            try {
                if (\method_exists($language, 'getLocale')) {
                    $locale = $language->getLocale();
                    $code = \is_object($locale) && \method_exists($locale, 'getLanguageCode') ? (string) $locale->getLanguageCode() : (string) $locale;
                }
                if ($code === '' && \method_exists($language, 'getTwoLetterIsoCode')) {
                    $code = (string) $language->getTwoLetterIsoCode();
                }
            } catch (\Throwable $e) {
                $code = '';
            }
        }

        return strtolower(substr($code, 0, 2)) === 'de' ? 'de' : 'en';
    }

    private function e(string $v): string
    {
        return htmlspecialchars($v, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
