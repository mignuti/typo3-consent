<?php

declare(strict_types=1);

namespace Mignuti\Consent\Frontend;

/**
 * Cookie table and privacy policy text from the services in use (WORD-126): one table per active category with
 * provider, purpose, cookies and storage, recipient / third country, legal basis and privacy link; optional text
 * block per service and a "change privacy settings" button. Same data as the dialog tab "Details"
 * (ServiceCatalog::payload()). Rendered by Renderer->table (content element / lib.mignutiConsentTable).
 */
final class CookieTable
{
    public const LABELS = [
        'de' => [
            'service' => 'Dienst',
            'provider' => 'Anbieter',
            'purpose' => 'Zweck',
            'cookies' => 'Cookies und Speicher',
            'recipient' => 'Empfänger / Drittland',
            'legal' => 'Rechtsgrundlage',
            'privacy' => 'Datenschutzerklärung',
            'button' => 'Datenschutz-Einstellungen ändern',
            'legalNecessary' => 'Für den Betrieb der Website erforderlich: § 25 Abs. 2 Nr. 2 TDDDG, Art. 6 Abs. 1 lit. f DSGVO.',
            'legalConsent' => 'Ihre Einwilligung: § 25 Abs. 1 TDDDG, Art. 6 Abs. 1 lit. a DSGVO. Sie können sie jederzeit mit Wirkung für die Zukunft widerrufen.',
            'noCountry' => 'Der Anbieter nennt keine Übermittlung in ein Drittland.',
            'dpf' => '%s. Der Anbieter gibt an, unter dem EU-US Data Privacy Framework zertifiziert zu sein (Angemessenheitsbeschluss, Art. 45 DSGVO).',
            'safeguards' => '%s. Garantien für die Übermittlung: siehe Datenschutzerklärung des Anbieters.',
            'art49' => '%s. Die Übermittlung beruht auf Ihrer Einwilligung (Art. 49 Abs. 1 lit. a DSGVO).',
            'intro' => 'Cookies und ähnliche Technologien. Auf dieser Website setzen wir die unten aufgeführten Dienste ein. Dienste der Kategorie „Notwendig“ laufen ohne Einwilligung, weil die Website sonst nicht wie gewünscht funktioniert. Alle anderen Dienste nutzen wir erst nach Ihrer Einwilligung, die Sie jederzeit in den Datenschutz-Einstellungen ändern oder widerrufen können; der Widerruf wirkt für die Zukunft.',
            'para' => '%1$s (Kategorie „%2$s“), Anbieter: %3$s.',
            'paraPurpose' => 'Zweck: %s',
            'paraLegal' => 'Rechtsgrundlage: %s',
            'paraCookies' => 'Cookies und Speicher: %s.',
            'paraRecipient' => 'Empfänger / Drittland: %s',
            'paraPrivacy' => 'Datenschutzerklärung des Anbieters: %s',
        ],
        'en' => [
            'service' => 'Service',
            'provider' => 'Provider',
            'purpose' => 'Purpose',
            'cookies' => 'Cookies and storage',
            'recipient' => 'Recipient / third country',
            'legal' => 'Legal basis',
            'privacy' => 'Privacy policy',
            'button' => 'Change privacy settings',
            'legalNecessary' => 'Necessary for the operation of the website: Section 25(2) no. 2 TDDDG, Art. 6(1)(f) GDPR.',
            'legalConsent' => 'Your consent: Section 25(1) TDDDG, Art. 6(1)(a) GDPR. You can withdraw it at any time with effect for the future.',
            'noCountry' => 'No transfer to a third country stated by the provider.',
            'dpf' => '%s. The provider states that it is certified under the EU-US Data Privacy Framework (adequacy decision, Art. 45 GDPR).',
            'safeguards' => '%s. Safeguards for the transfer: see the privacy policy of the provider.',
            'art49' => '%s. The transfer is based on your consent (Art. 49(1)(a) GDPR).',
            'intro' => 'Cookies and similar technologies. We use the services listed below on this website. Services in the category "Necessary" run without consent because the website would otherwise not work as intended. We use all other services only after your consent, which you can change or withdraw at any time in the privacy settings; the withdrawal applies to the future.',
            'para' => '%1$s (category "%2$s"), provider: %3$s.',
            'paraPurpose' => 'Purpose: %s',
            'paraLegal' => 'Legal basis: %s',
            'paraCookies' => 'Cookies and storage: %s.',
            'paraRecipient' => 'Recipient / third country: %s',
            'paraPrivacy' => 'Privacy policy of the provider: %s',
        ],
    ];

    /**
     * @param array<string, mixed> $payload ServiceCatalog::payload()
     */
    public static function render(array $payload, string $lang, bool $withText, bool $withButton, string $cssUrl): string
    {
        $l = self::LABELS[$lang === 'de' ? 'de' : 'en'];
        $t = (array) $payload['t'];
        $heads = [$l['service'], $l['provider'], $l['purpose'], $l['cookies'], $l['recipient'], $l['legal'], $l['privacy']];
        $h = ($cssUrl !== '' ? '<link rel="stylesheet" href="' . self::e($cssUrl) . '">' : '')
            . '<div class="mig-consent-table" data-nosnippet>';
        foreach ((array) $payload['cats'] as $cat) {
            $id = (string) $cat['id'];
            $h .= '<div class="mig-consent-table__wrap" role="region" tabindex="0" aria-label="' . self::e((string) $cat['label']) . '">'
                . '<table class="mig-consent-table__table" role="table"><caption>' . self::e((string) $cat['label'])
                . '<span class="mig-consent-table__desc">' . self::e((string) $cat['desc']) . '</span></caption>';
            $services = (array) $cat['services'];
            if ($services === []) {
                $h .= '<tbody role="rowgroup"><tr role="row"><td role="cell">' . self::e((string) $t['none']) . '</td></tr></tbody></table></div>';
                continue;
            }
            $h .= '<thead role="rowgroup"><tr role="row">';
            foreach ($heads as $head) {
                $h .= '<th scope="col" role="columnheader">' . self::e($head) . '</th>';
            }
            $h .= '</tr></thead><tbody role="rowgroup">';
            foreach ($services as $svc) {
                $cookies = self::cookies($svc, $t);
                $h .= '<tr role="row"><th scope="row" role="rowheader" data-label="' . self::e($heads[0]) . '">' . self::e((string) $svc['n']) . '</th>'
                    . '<td role="cell" data-label="' . self::e($heads[1]) . '">' . self::e((string) $svc['p']) . '</td>'
                    . '<td role="cell" data-label="' . self::e($heads[2]) . '">' . self::e((string) $svc['u']) . '</td>'
                    . '<td role="cell" data-label="' . self::e($heads[3]) . '">';
                if ($cookies === []) {
                    $h .= self::e((string) $t['noCookies']);
                } else {
                    $h .= '<ul class="mig-consent-table__cookies">';
                    foreach ($cookies as $c) {
                        $h .= '<li>' . self::e($c) . '</li>';
                    }
                    $h .= '</ul>';
                }
                $h .= '</td><td role="cell" data-label="' . self::e($heads[4]) . '">' . self::e(self::thirdCountry($svc, $id, $l)) . '</td>'
                    . '<td role="cell" data-label="' . self::e($heads[5]) . '">' . self::e(self::legal($id, $l)) . '</td>'
                    . '<td role="cell" data-label="' . self::e($heads[6]) . '">'
                    . ((string) $svc['l'] !== ''
                        ? '<a href="' . self::e((string) $svc['l']) . '" rel="noopener noreferrer" target="_blank">' . self::e((string) $t['privacyLink']) . '<span class="visually-hidden sr-only"> (' . self::e((string) $svc['n']) . ')</span></a>'
                        : self::e((string) $t['notStated']))
                    . '</td></tr>';
            }
            $h .= '</tbody></table></div>';
        }
        if ($withButton) {
            $h .= '<p class="mig-consent-table__actions"><button type="button" class="mig-consent-open mig-consent-table__open" aria-haspopup="dialog">' . self::e($l['button']) . '</button></p>';
        }
        if ($withText) {
            $h .= '<div class="mig-consent-table__text">';
            foreach (self::paragraphs($payload, $lang) as $p) {
                $h .= '<p>' . self::e($p) . '</p>';
            }
            $h .= '</div>';
        }

        return $h . '</div>';
    }

    /**
     * Text block for the privacy policy (one paragraph per service).
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    public static function paragraphs(array $payload, string $lang): array
    {
        $l = self::LABELS[$lang === 'de' ? 'de' : 'en'];
        $t = (array) $payload['t'];
        $out = [$l['intro']];
        foreach ((array) $payload['cats'] as $cat) {
            foreach ((array) $cat['services'] as $svc) {
                $parts = [sprintf($l['para'], (string) $svc['n'], (string) $cat['label'], (string) $svc['p'] !== '' ? (string) $svc['p'] : (string) $t['notStated'])];
                if ((string) $svc['u'] !== '') {
                    $parts[] = sprintf($l['paraPurpose'], rtrim((string) $svc['u'], '.') . '.');
                }
                $parts[] = sprintf($l['paraLegal'], self::legal((string) $cat['id'], $l));
                $cookies = self::cookies($svc, $t);
                $parts[] = $cookies === [] ? (string) $t['noCookies'] : sprintf($l['paraCookies'], implode('; ', $cookies));
                $parts[] = sprintf($l['paraRecipient'], self::thirdCountry($svc, (string) $cat['id'], $l));
                if ((string) $svc['l'] !== '') {
                    $parts[] = sprintf($l['paraPrivacy'], (string) $svc['l']);
                }
                $out[] = implode(' ', $parts);
            }
        }

        return $out;
    }

    /** @param array<string, string> $l */
    private static function legal(string $category, array $l): string
    {
        return $category === 'necessary' ? $l['legalNecessary'] : $l['legalConsent'];
    }

    /**
     * @param array<string, mixed>  $svc
     * @param array<string, string> $l
     */
    private static function thirdCountry(array $svc, string $category, array $l): string
    {
        $country = trim((string) ($svc['x'] ?? ''));
        if ($country === '') {
            return $l['noCountry'];
        }
        if (!empty($svc['f'])) {
            return sprintf($l['dpf'], $country);
        }

        return sprintf($category === 'necessary' ? $l['safeguards'] : $l['art49'], $country);
    }

    /**
     * @param array<string, mixed> $svc
     * @param array<string, mixed> $t
     * @return list<string>
     */
    private static function cookies(array $svc, array $t): array
    {
        $out = [];
        foreach ((array) ($svc['k'] ?? []) as $c) {
            $c = array_values((array) $c);
            $type = (string) ($t['types'][(string) ($c[1] ?? 'cookie')] ?? ($c[1] ?? ''));
            $out[] = sprintf('%s (%s, %s)', (string) ($c[0] ?? ''), $type, (string) ($c[2] ?? '') !== '' ? (string) $c[2] : (string) $t['notStated']);
        }

        return $out;
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
