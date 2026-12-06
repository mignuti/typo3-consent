# Changelog – Mignuti Consent (TYPO3)

## 1.0.6 – 2026-12-06

- LICENSE contains the full text of the GNU GPL v2 (was a short notice with a link).

## 1.0.5 – 2026-12-04

- Backend module: the card "More from Mignuti Media" is removed again (too prominent) together with the setting
  `showProductTips`; only the footer line with version and help link stays.

## 1.0.4 – 2026-12-04

- Backend module: footer line with version, "a product of Mignuti Media" and a help/contact link, and on the
  overview tab a card "More from Mignuti Media" (trackd.one, SEO & GEO, Mignuti Chatbot). Logo is a file of the extension,
  links are plain links – nothing is loaded from outside, nothing is sent. The card can be switched off in the
  extension configuration (`showProductTips = 0`); the footer line stays. The frontend banner is unchanged.

## 1.0.3 – 2026-12-04

- New: console command `mignuti-consent:setup` creates the tables of the extension (`tx_mignuticonsent_log`,
  `tx_mignuticonsent_unclassified`) and adds missing columns – only additions for `tx_mignuticonsent_*`, nothing
  else is changed or dropped; `--dry-run` shows what is missing. It is schedulable, so administrators without
  system-maintainer rights or SSH can run it once via Scheduler → "Execute console commands" after a deployment
  (core's `extension:setup` is not offered there). The backend module's notice about the missing table names it.

## 1.0.2 – 2026-12-04

- Fix: the cookie table no longer splits words in the middle ("Privacy pol-icy") when it is shown as a table (from 1100 px of its own width) – long words now set the minimum column width, and a theme-wide hyphens:auto no longer applies to the table cells. Long cookie names still wrap at hyphens and underscores. (WORD-153)

## 1.0.1 – 2026-12-03

- Fix (WORD-148, seen on a TYPO3 13.4 site): the backend module read the settings only from the site settings and the
  constants field of the root template. Sites that keep them in a constants file of a site package (included with
  `@import`, static templates, conditions such as `[applicationContext == "Production"]`) showed "0 services" and an
  empty tab "Services & cookies", although the banner listed them. The module now evaluates the effective TypoScript
  constants of the root page like the frontend does – without HTTP, so it also works behind Basic Auth (TYPO3 12–14:
  include tree with condition matcher, TYPO3 11: TemplateService). The tab names the source (site settings / TypoScript
  constants) and warns when they cannot be evaluated. Hidden template records are ignored as in the frontend.
- Category names in "Services & cookies" come from the texts of the site (`text.de.*` / `text.en.*` by backend
  language), as in the banner.
- "Ask all visitors again" with constants: the new `configVersion` line is added after a condition block that is still
  open at the end of the template constants (`[global]` first), and the effective value is checked afterwards – if a
  constant set later overrides it, the module says so instead of reporting success.
- Site scan: the list of services already configured also comes from the effective constants, so taking over found
  services keeps the services of an `@import` file. Pages answering 401/403 (e.g. Basic Auth on a staging system) are
  reported in the module, on the command line and in the mail; `mignuti-consent:scan` ends with exit code 1 when no
  page could be checked.

## 1.0.0 – 2026-12-03

First stable version. The backend module is restructured and gets the functions known from Cookiebot (WORD-148):

- Status cards at the top: banner (on/off, version, *View banner* with `#consent-settings`, *Change settings* to the
  site settings editor / constant editor / module Template depending on the TYPO3 version and setup), consent rate of
  the last 30 days, configured services and unknown cookies, last site scan. The notice about missing tables is shown
  above them.
- Tabs via `?tab=` (server side, no JavaScript): Overview, Consent proofs, Services & cookies, Site scan, Import.
  Older links and redirects (`scan_done`, `import_done`, `uc`, filter parameters) open the matching tab.
- Overview: decisions per day of the last 30 days as a stacked SVG bar chart (no inline styles or scripts, backend
  CSP) with a data table for screen readers; totals with the consent rate. New `LogRepository::daily()` counts in
  PHP (works on MySQL/MariaDB, PostgreSQL and SQLite).
- "Ask all visitors again" (administrators, POST + form token + confirmation): raises `configVersion` of the site by
  one, written like the import (site settings or root template constants), flushes the page cache.
- Consent proofs: filters, export and hash chain check in one line; "implied" only when used.
- Services & cookies: every service of the banner per category with provider, cookies (name, type, duration) and
  source (catalog / own service), taken from the same data as the cookie table; the unclassified cookies moved here.
- `mignuti-consent:scan --mail=<addresses>` sends a short text report (new services, unknown hosts, pages scanned)
  with the TYPO3 mailer; without a sender address or when sending fails exit code 1. The scan tab explains how to
  schedule it monthly (Scheduler → "Execute console commands").
- Scan and import stay administrators only; editors with access to the module see overview, consent proofs and
  services & cookies.
- Internal: `Renderer::build()` validates settings for frontend and backend alike, `Importer::setting()`,
  `settingsFor()` and `bumpVersion()`.

## 0.99.16 – 2026-12-03

- Fix (WORD-147): the backend module no longer fails with "Table tx_mignuticonsent_log doesn't exist" when the
  database compare has not been run after deploying. It shows a notice with the one step to take (Analyze Database
  Structure / `extension:setup`); site scan and unclassified cookies keep working, the CSV export answers 503.

## 0.99.15 – 2026-12-03

- Cookie table (WORD-146): stacks into one card per service when the table's own width is below 1100 px (container
  query), not only on screens below 700 px. In a content column of about 940 px (a privacy page of a customer site) the seven
  columns broke words in the middle ("YouTu be"). The category caption spans the full width when stacked. The media
  query stays as a fallback for browsers without container queries.

## 0.99.14 – 2026-12-03

- Fix (WORD-145): the rate-limit cache `mignuti_consent` uses the file backend instead of the database backend. Before,
  `cache:flush` and "Flush all caches" failed with "Table 'cache_mignuti_consent' doesn't exist" on installations where
  the database compare / `extension:setup` had not been run after deploying the extension (seen on a CI/CD deployment
  that runs `cache:flush` right after switching the release). The consent log still needs its table
  `tx_mignuticonsent_log` (database compare); without it the banner works and logging is skipped.

## 0.99.13 – 2026-12-03

- Cookiebot migration (WORD-144): on the privacy page (`privacyPage`) the Cookiebot cookie declaration
  `<script id="CookieDeclaration" …cd.js>` is now replaced with the full cookie table (same output as the content
  element "Cookie table", incl. the "change privacy settings" button) instead of the button alone – the page keeps
  its list of cookies without editing the content. Rendered on the server, works on cached pages. On other pages the
  declaration is still replaced with the button.

## 0.99.12 – 2026-12-01

- Security (audit): site scan and import change the configuration of whole sites (settings.yaml / root template
  constants) and are now available to administrators only; editors with access to the module still see the consent
  log and the unclassified cookies.
- Security (audit): the unfiltered page delivered to the site scan (signed header) is sent with
  `Cache-Control: no-store, private`, so it cannot land in a proxy or full-page cache such as staticfilecache.

## 0.99.11 – 2026-12-01

- Fix (WORD-132, follow-up): TYPO3 12 did not find the service list (`services`) in settings.yaml – its
  `SiteSettings::get()` only knows top-level and flattened scalar keys, so a YAML list was invisible and the banner
  showed no catalog services. Lists are now read from the nested settings (frontend, backend module). Scalar settings
  were not affected.
- Fix: the import (WORD-125) no longer reads values from settings.yaml on TYPO3 11, which has no site settings (the
  constants are the only source there, as for the site scan).
- Tests: the full frontend check now also runs on the classic instances 11.5 and 12.4 (90/90 each); the import test
  writes and checks the frontend on 11–14 (sg_cookie_optin test tables, synthetic Cookiebot cc.js with `--apply`);
  the CSP run allows the test page's own inline scripts and service hosts in the site's csp.yaml, as an operator
  has to (85/85 on 13 and 14). The extension itself needs no change for a strict CSP.

## 0.99.10 – 2026-12-01

- Fix (WORD-133): the cookie table caption keeps the page text colour (`color: inherit`); themes like Bootstrap 5
  colour captions grey. Category description and the mobile column labels are less faded (opacity .9), so they keep
  ≥ 4.5:1 also on themes with grey body text (checked with axe and computed contrast on Bootstrap 5.3).

## 0.99.9 – 2026-12-01

- Docs (WORD-132): site settings in `config/sites/<site>/settings.yaml` (nested or flat keys) are read from TYPO3 12
  on, also in classic setups without the site set, and win over constants; TYPO3 11 has no site settings (constants
  only). Checked on 11 and 12: settings.yaml → constants → defaults. TYPO3 caches the site configuration, so a hand
  edit of settings.yaml needs a cache flush – the reported "TYPO3 12 ignores settings.yaml" was that cache.

## 0.99.8 – 2026-12-01

- New: the service catalog has 119 entries for TYPO3 (WORD-123), e.g. Google Fonts, reCAPTCHA, AdSense, TikTok,
  Pinterest, X, Snap, Criteo, Awin, etracker, econda, Piwik PRO, Plausible, Mailchimp, Brevo, CleverReach, Zendesk,
  Intercom, Userlike, Trustpilot, Trusted Shops, ProvenExpert, PayPal, Klarna, Stripe, Calendly, OpenStreetMap,
  Spotify, SoundCloud, Cloudflare, bugd.one and trackd.one – each with detection rules for the site scan. Provider
  addresses, the DPF note and cookie names/durations only where the provider's own pages confirm them (checked
  2026-12-01); otherwise the dialog links the provider's privacy information.
- New: import from Cookiebot and sg_cookie_optin (WORD-125). Backend module → section "Import" or
  `vendor/bin/typo3 mignuti-consent:import <site> --cookiebot=<cbid> [--referer=<domain>] | --sg [--apply] [--texts]
  [--color]`. Cookiebot: the public configuration of the domain group (`cc.js`, the file every visitor loads) is
  read on the server; cookies are grouped by provider, mapped to catalog services by name, host and cookie names,
  Cookiebot's own consent cookies are dropped. sg_cookie_optin: groups, scripts (catalog detection rules on the
  code) and cookies of the site root; optionally title, text and accent colour. Catalog services are added to
  `services` with their category, the rest to `customServices` – like the site scan in the site settings or the
  constants. The other tool is never changed.
- Fix: the settings generator (`typo3/tools/mignuti_consent-settings.mjs`) knows `originalLink`; a new run no longer
  removes it.

## 0.99.7 – 2026-12-01

- New: site scan (WORD-124). Backend module → section "Site scan" or console command `mignuti-consent:scan [site]
  [--apply]` (schedulable). Fetches up to 40 pages of the site over HTTP (start page of every language and the
  newest standard pages; own host only, no redirects to other hosts), finds catalog services by host and by snippet
  (field `detect` of the catalog: e.g. `gtag('config','G-…')`, `fbq('init')`, `_paq.push`, Hotjar) and lists other
  third-party hosts. One click adds the selected services with their category to the setting `services` – in the
  site settings (`settings.yaml`) or, for sites configured by constants, in the constants of the root template –
  and clears the page cache. Result as CSV. The pages are fetched with a signed header (HMAC of the encryption key,
  valid 10–20 minutes), so the middleware leaves their HTML untouched; without it nothing changes.
- New: cookie table for the privacy policy (WORD-126): content elements "Cookie table" and "Cookie table with text"
  (`mignuticonsent_table`, `mignuticonsent_tabletext`) and `lib.mignutiConsentTable` for Fluid. One table per
  active category with provider, purpose, cookies and storage, recipient / third country, legal basis and privacy
  link, a "Change privacy settings" button and optionally a paragraph per service as a draft for the privacy
  policy. Same data as the tab "Details"; its stylesheet loads only on pages with the table; `data-nosnippet`.

## 0.99.6 – 2026-12-01

- Performance: the stylesheet is preloaded from `<head>` (`<link rel="preload" as="style">`). Before, the script
  requested it only after it had run (HTML → JS → CSS), which Lighthouse's simulated LCP counted in full. It is
  still applied without blocking the first paint.
- New setting `originalLink` (default on): below blocked iframes from YouTube, Vimeo and Google Maps
  (`data-mignuti-src` / `data-cookieblock-src`) the middleware adds a plain link to the original ("Open on
  YouTube", watch page instead of the player). It works without JavaScript, gives search engines a real target,
  contacts the provider only when clicked and is hidden once the iframe's category is allowed.

## 0.99.5 – 2026-12-01

- SEO: the banner and the settings dialog carry `data-nosnippet`, so search engines do not use their text as the
  snippet of a page.

## 0.99.4 – 2026-12-01

- New setting `rejectOnFirstLayer` (default on): off removes "Reject" from the banner, "Reject all" stays in the
  dialog. Warning in the label: rejecting should be as easy as accepting.
- New setting `impliedConsent` (`off` default, `scroll`, `navigate`): implied consent by scrolling about one screen
  height and/or opening another page, never on the privacy policy / imprint pages or while the dialog is open; note
  in the banner (text `impliedText`, DE/EN), logged with the new action `implied` (backend module, filter, CSV,
  statistics). Warning in the label: no valid consent under the EDPB Guidelines 05/2020, Google EU user consent
  policy – only on the explicit instruction of the operator. Passive listeners, no layout read per scroll event.
- New setting `secondaryStyle` (`filled` default, `outline`): the banner button "Settings" as an outline button.

## 0.99.3 – 2026-12-01

- Performance: showing the banner no longer makes the browser restyle the whole page (a long task of about 200 ms on
  large pages in Chrome). The banner height `--mig-consent-banner-h` is now written to a constructed style sheet
  (`:root` rule, allowed under a strict CSP) instead of `<html style>`, and registered as non-inherited (`@property`).
  It is still readable with `getComputedStyle(document.documentElement)`; the `mignuti:consent:banner` event is unchanged.

## 0.99.2 – 2026-11-30

- Category per service can be overridden in the setting `services`: `key:category`, e.g. `gtm:marketing, ga4:marketing,
  chatbot:necessary` – the dialog shows what the site really does (e.g. GTM only loads with marketing consent).
  Allowed: necessary, preferences, statistics, marketing. Unknown keys are ignored, invalid categories fall back to the
  catalog value; both are logged (warning) and listed in the backend module. Assigning unclassified names keeps working.
- Catalog: Mignuti Chatbot now `necessary` by default (stores only after the chat has been opened, § 25 Abs. 2 Nr. 2
  TDDDG; override with `chatbot:preferences` if the widget waits for consent) and mentions EU data residency and the
  sub-processors in its purpose text. Meta `_fbp` 90 days and `fr` 90 days (Meta cookie policy), Clarity `_clck`
  1 year, `_clsk` 1 day, `_cltk` (sessionStorage) from Microsoft's open-source Clarity script. Microsoft UET
  `_uetsid`/`_uetvid` and Hotjar stay "laut Anbieter / per provider" (no official duration available).

## 0.99.1 – 2026-11-30

- Settings dialog with three tabs (WAI-ARIA tabs pattern, arrow keys / Home / End, roving tabindex): "Zustimmung /
  Consent", "Details", "Über Cookies / About cookies". The first layer (slim bar, three equal buttons) is unchanged.
- Tab "Details": services per category with provider, purpose, privacy policy, third country (with a note on the
  EU-US Data Privacy Framework, for information only) and their cookies / localStorage / sessionStorage items
  (name or pattern, type, duration, purpose); expandable (`details`/`summary`), counts such as "Marketing (4)".
- Built-in service catalog `Resources/Private/Data/services.json` (shared with the WordPress plugin, source:
  `tools/consent-services/services.json` in the suite repository), facts from the providers' public cookie
  documentation, "laut Anbieter / per provider" where no duration is documented.
- New settings: `services` (catalog keys), `customServices` (JSON or YAML), `unclassified`, `uetConsentMode`,
  `text.de|en.aboutText`.
- Unclassified cookies: after a decision the browser compares cookie names and storage keys (never values) with the
  configured services and reports unknown names at most once a day to `POST <site>/mignuti-consent/unclassified`
  (40 names, 10 requests per hour and client, 500 rows per site). Backend module: new section with first/last report,
  counter, assign to a service / ignore / reset / delete (form token). Run *Analyze Database Structure* /
  `extension:setup` (new table `tx_mignuticonsent_unclassified`).
- Consent ID in the dialog with a copy button.
- Optional Microsoft UET Consent Mode (`uetq` consent default `ad_storage: denied` in `<head>`, update with the
  marketing choice), off by default; second CSP hash.
- Performance: the details are a static JSON file in `typo3temp/assets/mignuti_consent/` (content hash), fetched only
  when the dialog opens. The banner is shown again at DOMContentLoaded as soon as its (non-blocking) stylesheet has
  arrived; measuring its height, focus and events follow in the next frame (0.99.0 waited for an idle callback,
  which moved the work into the busy load phase and raised Total Blocking Time on a customer site).
- Fix (development tools only): the test page script copied the site files into a nested folder on the second run.

## 0.99.0 – 2026-11-30 (release candidate for 1.0.0, "1.0.0-rc1")

- Faster first paint: the banner appears after the first paint (idle callback, at the latest 600 ms) and its stylesheet
  is never render-blocking (loaded as print, switched to all) — FCP on the test page 1.05 → 0.91 s.
- Floating buttons: while the banner is open, `<html>` has the class `mig-consent-banner-open` and the CSS variable
  `--mig-consent-banner-h` (banner height), and the event `mignuti:consent:banner` fires, so chat launchers can move up.
  Banner and dialog use the highest z-index (2147483646/7).
- New backend module System → Mignuti Consent: figures of the last 30 days, list with filters (period, action,
  site, consent ID), CSV export (form token), hash chain check. TYPO3 11.5 – 14.3, English and German.
- Consent log with hash chain (`prev_hash`, `entry_hash`) for tamper evidence, as in the WordPress plugin.
  Run *Analyze Database Structure* / `extension:setup` after the update. Older rows stay valid but are not checked.
- ZIP build script (`typo3/tools/build-mignuti_consent.py`), upload tested in the Extension Manager of 11.5, 12.4
  and 13.4 (classic mode).
- Tested in TYPO3 11.5 (static template) and 12.4 (static template + site settings) in addition to 13.4 / 14.3.

## 0.9.0 – 2026-11-30

- First version: port of the WordPress plugin Mignuti Consent 1.0.3 – banner and settings dialog, categories
  necessary / preferences / statistics / marketing, Google Consent Mode v2, Cookiebot compatibility mode,
  consent log without IP addresses, site set + static template, CSP hash for the inline snippet.
