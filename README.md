# Mignuti Consent (TYPO3 extension `mignuti_consent`)

Self-hosted, lightweight cookie consent banner for TYPO3 11.5 – 14.3 (PHP 8.1+). Port of the WordPress plugin
*Mignuti Consent* 1.0.3.

- **Opt-in** categories: necessary (always), preferences, statistics, marketing. Pre-selection = rejected.
- **First layer:** "Accept", "Reject" and "Settings" with identical size and style. Slim bar at the bottom on
  phones, settings dialog as bottom sheet; optional box at the bottom left on large screens.
- **Withdrawal at any time:** floating privacy button, or any element with `data-mignuti-consent-open`,
  `href="#consent-settings"` or class `mig-consent-open` – no TypoScript/Fluid needed.
- **Dialog with tabs** "Zustimmung / Consent", "Details" (services, providers, third countries, cookies and storage
  items per category, from a built-in catalog plus own services) and "Über Cookies / About cookies" (editable text);
  consent ID with copy button. The details are loaded only when the dialog is opened.
- **Unclassified cookies:** browsers report names of cookies / storage keys that no configured service declares
  (names only, at most once a day); assign or ignore them in the backend module.
- **Google Consent Mode v2:** `consent default` (all denied, `security_storage` granted, `wait_for_update: 500`)
  as the first script in `<head>`; returning visitors get the `update` in the same snippet, i.e. before GTM.
- **Microsoft UET Consent Mode** (optional): `ad_storage` denied by default, updated with the marketing choice.
- **Cookiebot compatibility mode** for templates written for Cookiebot (see below).
- **Consent log** without IP address or user agent, own table, automatic deletion.
- **Accessible:** focus trap, `inert` background, Esc, visible focus, `aria-*`, WCAG 2.2 AA contrast with
  automatic correction of the accent colour, reduced motion, forced colours.
- **No external request**, nothing render-blocking: one inline snippet (~0.8 KB), one deferred script
  (18.6 KB, 7.0 KB gzip), the stylesheet (9.3 KB, 2.4 KB gzip) is loaded by the script only when the banner or
  dialog is needed (as `media="print"`, switched on load). The service details are a separate static JSON file that
  is fetched only when the dialog opens. Banner and dialog are fixed overlays (no layout shift).

## Installation

```bash
composer require mignuti/typo3-consent
vendor/bin/typo3 extension:setup        # creates the tables tx_mignuticonsent_*
# or only the tables of this extension (also schedulable: Scheduler → "Execute console commands"):
vendor/bin/typo3 mignuti-consent:setup
```

Without Composer: Admin Tools → Extensions → *Upload Extension* with `mignuti_consent_<version>.zip`
(built by `typo3/tools/build-mignuti_consent.py` in the suite repository).
- TYPO3 11.5: works with the default setting, the extension is installed and its tables are created directly.
  The Extensions module is only shown to *system maintainers*.
- TYPO3 12.4 / 13.4: switch off "Install extensions automatically after download from TER or file upload"
  first (otherwise the core rolls the upload back with "Extension … is not available"), then activate the
  extension in the list and run *Analyze Database Structure* (or `typo3 extension:setup -e mignuti_consent`).

Tested (0.99.2): TYPO3 11.5.41 (classic, ZIP), 12.4.45 (classic, ZIP), 13.4.40 (Composer and classic, ZIP),
14.3 (Composer); PHP 8.2 / 8.4, syntax checked with PHP 8.1.

Then **either**

- **Site set** (TYPO3 13.4 / 14): Site Management → Sites → edit site → *Sets for this Site* → add
  "Mignuti Consent (cookie banner)". Settings: Site Management → Settings (14: Sites → Setup → *Edit settings*),
  category "Mignuti Consent".
- **or static template** (TYPO3 11/12, or 13 with a TypoScript record on the root page): TypoScript record →
  *Include TypoScript sets* / *Include static (from extensions)* → "Mignuti Consent (cookie banner)". Settings in
  the Constant Editor, category "Mignuti Consent". Site settings (`config/sites/<site>/settings.yaml`, same keys,
  nested `plugin: tx_mignuticonsent: …` or flat `plugin.tx_mignuticonsent.…`) win over constants – from TYPO3 12 on,
  also without the site set. TYPO3 11 has no site settings: there only the constants count.
  Order: `settings.yaml` → constants → defaults. TYPO3 caches the site configuration: after editing `settings.yaml`
  by hand, flush the caches (Maintenance → *Flush TYPO3 and PHP Cache* or `typo3 cache:flush`); saving in the
  backend, the site scan and the import do that themselves.

Note: TYPO3 13 does not load set TypoScript while the root page has its own TypoScript record – then use the static
template. If your PAGE object is not called `page`, copy `page.headerData.1704` / `page.footerData.1704` from
`Configuration/TypoScript/setup.typoscript` to your object.

## Settings (`plugin.tx_mignuticonsent.*`)

| Key | Default | Meaning |
|---|---|---|
| `enable` | true | Output on/off |
| `configVersion` | `1` | Raise to ask everybody again (new services, new texts) |
| `lifetimeDays` | 365 | Lifetime of the consent cookie (1–730) |
| `privacyPage`, `imprintPage` | 0 | Page IDs linked in banner and dialog |
| `enablePreferences`, `enableStatistics`, `enableMarketing` | true | Offer the category (off = always denied) |
| `floatingButton` | true | Privacy button bottom left after a decision |
| `consentMode` | true | Google Consent Mode v2 |
| `cookiebotCompat` | true | Cookiebot markup + `window.Cookiebot` |
| `removeCookiebot` | true | Remove the Cookiebot loader from the HTML (with `cookiebotCompat`) |
| `originalLink` | true | Plain link to the original below blocked YouTube/Vimeo/Google Maps iframes ("Open on YouTube"), hidden once the category is allowed |
| `services` | – | Catalog keys of the services in use, optionally `key:category`, shown in the tab "Details" (site settings: list; constant: comma separated) |
| `customServices` | – | Own services as JSON or YAML (see below; as a constant: one line of JSON) |
| `unclassified` | true | Report names of unclassified cookies / storage keys (see below) |
| `uetConsentMode` | false | Microsoft UET Consent Mode |
| `log` | true | Consent log |
| `logRetentionDays` | 1095 | Delete log rows older than this (0 = keep) |
| `accentColor`, `colorScheme` (light/dark/auto), `layout` (bar/box), `cornerRadius` (sharp/soft/round) | | Design |
| `secondaryStyle` | `filled` | `outline` = the banner button "Settings" as an outline button (accent text and border on the banner background, contrast corrected like the other colours) |
| `rejectOnFirstLayer` | true | ⚠ Off = no "Reject" button in the banner, only "Accept" and "Settings"; "Reject all" stays in the dialog. Rejecting should be as easy as accepting (EDPB, DSK) – switch off only on the explicit instruction of the operator |
| `impliedConsent` | `off` | ⚠ `scroll` / `navigate`: implied consent, see below. **Not valid consent under the EDPB Guidelines 05/2020; observe the Google EU user consent policy. Activate only on the explicit instruction of the operator.** |
| `text.de.<key>`, `text.en.<key>` | empty = built-in text | All visible texts per language (German for `de` site languages, English for all others) |

Text keys: `bannerTitle, bannerText, accept, reject, settings, dialogTitle, dialogText, save, acceptAll, rejectAll,
necessaryLabel, necessaryDesc, preferencesLabel, preferencesDesc, statisticsLabel, statisticsDesc, marketingLabel,
marketingDesc, privacyLink, imprintLink, fabLabel, aboutText, impliedText` (`aboutText`: tab "About cookies", paragraphs
separated by an empty line; `impliedText`: note in the banner when `impliedConsent` is on, the default depends on the
mode). The settings files are generated from one list:
`typo3/tools/mignuti_consent-settings.mjs` in the suite repository.

## Tab "Details": services and cookies

Catalog keys (`services`): `gtm` Google Tag Manager, `ga4` Google Analytics 4, `gads` Google Ads / Conversion Linker,
`gmaps` Google Maps, `youtube` YouTube (youtube-nocookie.com), `vimeo` Vimeo, `metapixel` Meta Pixel, `linkedin` LinkedIn
Insight Tag, `hubspot` HubSpot, `matomo` Matomo (self-hosted), `clarity` Microsoft Clarity, `msads` Microsoft
Advertising UET, `hotjar` Hotjar, `chatbot` Mignuti Chatbot. Append `:category` to override the catalog
category, e.g. `services: [gtm:marketing, ga4:marketing, chatbot:necessary]` (constant: `gtm:marketing, ga4:marketing`);
allowed are `necessary`, `preferences`, `statistics`, `marketing`. Unknown keys are ignored and invalid categories fall
back to the catalog value – both are written to the TYPO3 log (warning) and listed in the backend module. The consent tool itself (cookie `mignuti_consent`,
`lifetimeDays`, and the localStorage flag `mignuti_consent_scan` when `unclassified` is on) is always listed.

The catalog (`Resources/Private/Data/services.json`) uses only facts from the providers' public cookie documentation
(link per service and cookie, checked 2026-11-30). Where a provider documents no duration, the dialog says
"laut Anbieter / per provider" and links the provider's cookie page. Check the list against your own tag setup – a GTM
container can load further tags.

Own services (`customServices`), JSON or YAML:

```yaml
- name: Calendly
  provider: Calendly LLC, USA
  category: marketing            # necessary | preferences | statistics | marketing
  purpose: Appointment booking
  privacy: https://calendly.com/privacy
  country: USA
  cookies:
    - { name: __cf_bm, type: cookie, duration: 30 minutes, purpose: Bot protection }
    - "lsKey | localStorage | until deleted | Example"   # short form: name | type | duration | purpose
```

The dialog data is written once per configuration as a static file `typo3temp/assets/mignuti_consent/services-<hash>.json`
and fetched by the browser only when the dialog opens (about 8 KB for six services, not part of the page load).

## Site scan

Backend module → *Site scan* (or `vendor/bin/typo3 mignuti-consent:scan [site] [--apply] [--mail=a@example.org,b@example.org]`,
also as a Scheduler task "Execute console commands"). The server fetches up to 40 pages of the site – the start page of every language
and the newest standard pages without access restriction – from its own base URL (it must be reachable from the
server; other hosts and redirects to other hosts are never fetched). It detects the catalog services by host and by
snippet and lists the other third-party hosts (e.g. Google Fonts, Cookiebot, CDNs) with the pages they were found on.

*Take over selected services* writes them, with the chosen category (`key:category` when it differs from the
catalog), into the setting `services`: into `config/sites/<site>/settings.yaml` when the site uses the site set /
site settings, otherwise into `plugin.tx_mignuticonsent.services` in the constants of the root template. The page
cache is cleared. *Download result as CSV* exports services and hosts. The result is kept per site in
`sys_registry` (namespace `tx_mignuticonsent`).

**Scheduled with a mail report:** System → Scheduler → new task "Execute console commands", command
`mignuti-consent:scan`, frequency e.g. monthly (`0 6 1 * *`); after saving once enter the argument `site` and tick
the option `mail` with the addresses (comma separated). Or as a cron job:

```
vendor/bin/typo3 mignuti-consent:scan main --mail=privacy@example.org
```

The report (plain text, German when the default language of the site is German, otherwise English) lists the pages
scanned, services found that are not configured yet and other third-party hosts. Sender is
`$GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress']` (transport as configured in TYPO3). Without a sender,
with an invalid address or when sending fails the command prints a message and ends with exit code 1. The time of the
last scan is shown in the backend module (status card and tab *Site scan*).

Behind HTTP Basic Auth (staging systems) the pages answer 401 and cannot be checked – the module, the command
output and the mail say so; run the scan on the live system or allow the server's own IP address. The command ends
with exit code 1 when no page could be checked.

The pages are requested with the header `X-Mignuti-Consent-Scan` (HMAC of the TYPO3 encryption key and a 10-minute
window); only with a valid value does the middleware return the HTML unchanged, so the scan sees embeds and the
Cookiebot loader as a visitor without the blocker would. Nothing leaves the server except these requests to the
site itself.

## Import from Cookiebot or sg_cookie_optin

Backend module → *Import*, or on the console:

```
vendor/bin/typo3 mignuti-consent:import <site> --cookiebot=<cbid> [--referer=www.example.org]   # preview
vendor/bin/typo3 mignuti-consent:import <site> --sg --apply --texts --color                     # write
```

- **Cookiebot:** the server reads the public configuration of the domain group
  (`https://consent.cookiebot.com/<cbid>/cc.js`, the same file every visitor's browser loads). Cookiebot answers
  only for a domain registered in the group – give it with `--referer` (default: host of the site). Its cookie
  tables are grouped by provider and mapped to catalog services by name, host and cookie names; Cookiebot's own
  `CookieConsent` cookies are dropped. Offline: `--cookiebot-file=cc.js`.
- **sg_cookie_optin:** reads the opt-in record of the site root, its groups, scripts (the catalog detection rules
  run on the script code) and cookies – also when the extension is already uninstalled but its tables remain.
  `--texts` / `--color` take over header, description and the colour of the accept button.

Catalog services are added to `services` (with `:category` where it differs), everything else is appended to
`customServices` (JSON), in the same place the site scan writes (site settings or constants). The other tool is
never changed; remove it after checking the result. The preview is kept per site in `sys_registry`.

## Cookie table for the privacy policy

Content elements *Cookie table (Mignuti Consent)* and *Cookie table with text (Mignuti Consent)* (CType
`mignuticonsent_table` / `mignuticonsent_tabletext`), or in Fluid
`<f:cObject typoscriptObjectPath="lib.mignutiConsentTable" />` (options `showText = 1`, `showButton = 0`). One table per
active category: service, provider, purpose, cookies and storage (name, type, duration), recipient / third country
(with the provider's statement on the EU-US Data Privacy Framework, for information), legal basis and privacy link;
below a "Change privacy settings" button. *With text* adds one paragraph per service – a draft for the privacy
policy, not legal advice: check and complete it. The table follows the setting `services`, own services and
assigned names; its stylesheet (`Css/mignuti-consent-table.min.css`, 1.6 KB) loads only on pages with a table.

## Unclassified cookies – what is stored

After a decision (and on later visits, at most once a day per browser: localStorage key `mignuti_consent_scan` with
the date) the script reads the NAMES of the cookies visible to JavaScript and the keys of localStorage and
sessionStorage – never their values – and compares them with the names and patterns of the services in the dialog
and the ignored names. Unknown names (at most 40) are sent to `POST <site base>/mignuti-consent/unclassified`.

Table `tx_mignuticonsent_unclassified`: site, name, type (`c` cookie, `l` localStorage, `s` sessionStorage), first and
last report, counter, status (new / assigned / ignored) and the assigned service. **Not stored:** values, IP address,
user agent, consent ID, page. The endpoint validates strictly (JSON, names of printable ASCII without `;,="\<>`,
at most 100 characters, at most 40 names) and allows 10 requests per hour and client (HMAC of IP + hour in the cache
for one hour, as for the log); at most 500 rows per site. HttpOnly cookies (e.g. `fe_typo3_user`) are invisible to
JavaScript and therefore never reported.

Backend module → section "Unclassified cookies": assign a name to a service (it then appears in the tab "Details"
under that service) or ignore it (it is no longer reported); both clear the page cache so the dialog data is rebuilt.

## Blocking content

Own markup (always available):

```html
<script type="text/plain" data-mignuti-consent="statistics">…</script>
<script type="text/plain" data-mignuti-consent="marketing" src="https://…"></script>
<iframe data-mignuti-src="https://www.youtube-nocookie.com/embed/…" data-mignuti-consent="marketing" title="…"></iframe>
<div class="mig-consent-optout-marketing">Please <a href="#consent-settings">allow marketing</a> to watch the video.</div>
<div class="mig-consent-optin-statistics" style="display:none">…</div>
```

Several categories: `data-mignuti-consent="statistics, marketing"` (all must be granted). Elements without a
category stay blocked. Released scripts run in document order; external scripts without `async` are awaited
before the next one runs. If consent for a category that already ran on the page is withdrawn, the page reloads
(scripts cannot be unloaded).

### Cookiebot compatibility mode

With `cookiebotCompat` the same engine also understands the Cookiebot markup, so templates written for Cookiebot
need no change:

- `<script type="text/plain" data-cookieconsent="marketing">` (inline or `src`), several categories comma separated,
  `data-cookieconsent="ignore"` is left alone;
- `data-cookieblock-src` on `iframe`, `img`, `video`, `source`, … → `src` after consent;
- `.cookieconsent-optin-<category>` shown with consent, `.cookieconsent-optout-<category>` shown without
  (categories `necessary, preferences, statistics, marketing`);
- `window.Cookiebot`: `consent.necessary/preferences/statistics/marketing`, `consent.method`, `consent.stamp`,
  `consented`, `declined`, `hasResponse`, `consentID`, `renew()`, `show()`, `hide()`, `withdraw()`,
  `submitCustomConsent(p, s, m)`, `runScripts()`, `getScript(url, async, cb)`;
- window events `CookiebotOnLoad` (every page view), `CookiebotOnConsentReady`, `CookiebotOnAccept` /
  `CookiebotOnDecline` (on page view for returning visitors and after every decision), `CookiebotOnDialogDisplay`,
  `CookiebotOnTagsExecuted`, plus `window.CookiebotCallback_On…` functions;
- dataLayer events `cookie_consent_preferences|statistics|marketing` and `cookie_consent_update` (for GTM
  triggers built for Cookiebot);
- links `href="javascript:Cookiebot.renew()"` open the settings dialog (also under a CSP that forbids
  `javascript:` URLs);
- with `removeCookiebot` the middleware removes `<script … src="https://consent.cookiebot.com/uc.js">`,
  preconnect/preload links to `consent(cdn).cookiebot.com|eu` and replaces the cookie declaration
  `<script id="CookieDeclaration" …cd.js>` – on the privacy page (`privacyPage`) with the cookie table (see "Cookie table
  for the privacy policy"), on other pages with a "change privacy settings" button.

Not emulated: Cookiebot's automatic blocking (`data-blockingmode="auto"` blocks unmarked scripts itself) – only
marked elements are blocked, and the Cookiebot cookie `CookieConsent` is not written.

## Microsoft UET Consent Mode

With `uetConsentMode` an inline snippet in `<head>` (moved to the top with the Google snippet, own CSP hash) runs
`window.uetq = window.uetq || []; uetq.push('consent', 'default', {ad_storage: 'denied'})` and, for returning visitors
with marketing consent, `uetq.push('consent', 'update', {ad_storage: 'granted'})`. Every decision pushes an `update`
with the marketing choice. Microsoft documents `ad_storage` as the only parameter
(https://learn.microsoft.com/en-us/advertising/msa-help/hlp_ba_conc_uet_consent).

## Google Consent Mode v2

| Category | Consent Mode types |
|---|---|
| statistics | `analytics_storage` |
| marketing | `ad_storage`, `ad_user_data`, `ad_personalization` |
| preferences | `functionality_storage`, `personalization_storage` |
| – | `security_storage` always `granted` |

Order in `window.dataLayer`: `consent default` → (returning visitor) `consent update` → `gtm.js`. The
middleware `mignuti/consent/html` moves the snippet behind `<meta charset>`, before every other script; on
installations where the middleware does not run (e.g. static file cache) it stays in `headerData`.

## Content Security Policy (TYPO3 12.3+)

`Configuration/ContentSecurityPolicies.php` adds the SHA-256 hash of the (static) Consent Mode snippet to
`script-src`; the script and stylesheet are same-origin (`'self'`). Tested with
`security.frontend.enforceContentSecurityPolicy` in 13.4 and 14.3: no violation by the extension, Cache-Control
unchanged (the nonce is only taken as "optional", so pages stay cacheable). When TYPO3 sends a nonce, released
inline scripts get it.

**Note:** TYPO3 13.4/14 send no nonce on fully cacheable pages. Blocked *inline* third-party snippets (GTM,
LinkedIn, Meta as `type="text/plain"`) are then refused by the browser after consent – exactly as with Cookiebot.
Sites that enforce a frontend CSP must allow them in their own `csp.yaml` (hashes of the snippets, plus the hosts
of the services, e.g. `https://www.googletagmanager.com`).

## Implied consent (`impliedConsent`, off by default)

> ⚠ Under the EDPB Guidelines 05/2020 on consent (para. 86) scrolling or browsing on is **no valid consent**, and
> the Google EU user consent policy requires consent for Consent Mode "granted". The option exists only for operators
> who decide this themselves, in writing; Mignuti Media does not recommend it. Keep it `off` otherwise.

- `scroll`: all categories count as accepted when the visitor scrolls about one screen height (90 % of the viewport,
  at least 200 px, counted from the first wheel/touch/key/pointer input – scroll restoration and `#fragment` jumps
  do not count) **or** opens another page of the site.
- `navigate`: only when the visitor opens another page (click on an internal link, or the next page view in the same
  tab – the path of the page that showed the banner is kept in `sessionStorage` `mignuti_consent_seen` until a
  decision, then removed).
- Never on the privacy policy and imprint pages (`privacyPage`, `imprintPage`), links to them and links inside the
  banner/dialog do not count, never while the settings dialog is open.
- Afterwards exactly as "Accept": consent cookie, Consent Mode / UET "update" granted, Cookiebot events, banner
  closed, floating button. The banner shows the note `impliedText`. The log stores the action `implied`.
- Performance: passive listeners, at most one `scrollY` read per animation frame, removed after the decision.

## Consent log – what is stored and for how long

Each decision (accept, reject, saving the dialog, API call) is sent by the browser (`navigator.sendBeacon`,
same origin) to `POST <site base>/mignuti-consent/log` and stored as one row in `tx_mignuticonsent_log`:

| Column | Content |
|---|---|
| `crdate` | Time of the decision (server time, Unix timestamp) |
| `site` | Site identifier |
| `consent_id` | Random 128-bit ID generated in the browser (`crypto.getRandomValues`), also stored in the consent cookie and shown to the visitor in the settings dialog. Not derived from any personal data. |
| `config_version` | Banner version (`configVersion`) the visitor saw |
| `preferences`, `statistics`, `marketing` | Choice (0/1) |
| `action` | `accept`, `reject`, `save`, `api` (all by click or script) or `implied` (scrolling / next page, see "Implied consent") |
| `language` | Page language (`de`, `en`, …) |
| `page` | Path of the page without query string (e.g. `/studium/`) |
| `prev_hash`, `entry_hash` | Hash chain (see below) |

**Not stored:** IP address, user agent, referrer, query strings, any user ID. The endpoint runs before TYPO3's
authentication, sets no cookie and starts no session. For the rate limit (30 requests per hour and client) an
HMAC of IP + hour (secret: TYPO3 encryption key) is kept as a counter key in the cache `mignuti_consent` for at
most one hour; the IP itself is never written anywhere.

**Retention:** rows older than `logRetentionDays` (default 1095 days = 3 years, matching the regular limitation
period) are deleted on write (about every 50th request) and by the command
`vendor/bin/typo3 mignuti-consent:cleanup` (schedulable: Scheduler → "Execute console commands", e.g. daily).
`vendor/bin/typo3 mignuti-consent:show [<consent-id>]` lists rows, e.g. to answer a request for proof.

**Hash chain (tamper evidence):** every row stores the hash of its predecessor and
`entry_hash = SHA-256(prev_hash | time | site | consent id | version | categories | action | language | page)`; the
first row chains to an anchor derived from the TYPO3 encryption key. Changing, inserting or deleting a row in the
middle (directly in the database) breaks the chain from that row on. Deleting the oldest rows (retention) only
shortens the chain – the check reports where it starts. Rows written before 0.99.0 have no hash and are reported
as "not checked". The chain does not protect against someone who knows the encryption key and rewrites the whole
table; for that, export the CSV regularly to a separate archive.

**In the browser:** one first-party cookie `mignuti_consent` (`<version>|<consent id>|<p><s><m>|<time>`,
`SameSite=Lax`, `Secure` on HTTPS, lifetime `lifetimeDays`). With `unclassified` on, the localStorage key
`mignuti_consent_scan` holds the date of the last check (no personal data). No other cookies.

## Backend module (System → Mignuti Consent)

At the top four status cards for the selected site (selection when there are several sites): **Banner** (on/off,
banner version, *View banner* opens the start page with `#consent-settings`, i.e. directly with the dialog, and
*Change settings* leads to the place where the site keeps its settings: site settings editor in TYPO3 13/14 with the
site set, constant editor of the root page with the static template, module *Template* in TYPO3 11 – where a route
does not exist, a text hint is shown), **consent rate** of the last 30 days ("Accept all" / all decisions),
**services** (catalog + own services, unknown cookies to check) and the **last site scan**. If the tables of the
extension are missing (database compare not run after a deploy), a notice is shown above the cards.

Below, tabs (links with `?tab=`, rendered on the server, no JavaScript):

- **Overview:** decisions per day of the last 30 days as a stacked bar chart (accepted / saved selection / rejected /
  API, implied consent when used) – SVG drawn on the server without inline styles or scripts (backend CSP), plus a
  data table for screen readers – and the totals with the consent rate. Administrators find **Ask all visitors
  again** here: raises `configVersion` of the site by one (POST with form token and a confirmation checkbox), writes
  it where the import writes (site settings `settings.yaml` resp. constants of the root template) and flushes the
  page cache; every visitor sees the banner again.
- **Consent proofs:** filters in one line – period (7/30/90 days, 12 months, all), action, site, consent ID (full ID
  or its beginning; visitors see their ID in the settings dialog) – list (50 per page, newest first), *Export CSV* of
  the current filter (POST with a form token, semicolon separated, UTF-8 with BOM, time in UTC, cells that could start
  a formula are prefixed with `'`) and *Verify hash chain* (see above). The column/figure "implied" appears only when
  such entries exist or `impliedConsent` is switched on.
- **Services & cookies:** first the unclassified cookies (see above), then per category (with the category names of
  the site) every service the banner dialog and the cookie table list, with provider, cookies (name, type, duration)
  and source (catalog / own service). Same data as the cookie table. The settings are read like the frontend reads
  them: site settings, otherwise the effective TypoScript constants of the root page – template record, static
  templates, constants files of a site package included with `@import`, conditions for the current application
  context. The tab names the source.
- **Site scan** and **Import** (administrators only, see the sections above), including instructions for the
  scheduled scan with a mail report.
- Access: administrators; editors only when the module "Mignuti Consent" is granted in their backend group
  (Access lists → Modules) – they see overview, consent proofs and services & cookies. Labels in English and German
  (backend language).

Footer (1.0.5): the module shows its version and a help/contact link of Mignuti Media. Logo is part of the extension,
nothing is loaded from outside.

## JavaScript API

```js
MignutiConsent.has('statistics');      // true/false
MignutiConsent.getState();             // {necessary, preferences, statistics, marketing, decided, id, version}
MignutiConsent.open(); MignutiConsent.show(); MignutiConsent.acceptAll(); MignutiConsent.denyAll();
MignutiConsent.set('marketing', true);
document.addEventListener('mignuti:consent:changed', (e) => console.log(e.detail));
```

## Development

Source `Resources/Public/JavaScript/mignuti-consent.js`, `Resources/Public/Css/mignuti-consent.css`; minify:

```bash
npx terser@5 mignuti-consent.js -c passes=2 -m --comments '/^!/' -o mignuti-consent.min.js
npx clean-css-cli@5 -O1 -o mignuti-consent.min.css mignuti-consent.css
```

The inline Consent Mode snippet lives in `Classes/Frontend/Renderer.php` (`CONSENT_MODE_JS`); its hash is computed
at runtime, so it can be changed freely.

## License

GPL-2.0-or-later. © Mignuti Media (Eduard Ditler), media@mignuti.com
