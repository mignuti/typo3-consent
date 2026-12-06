<?php

declare(strict_types=1);

return [
    'frontend' => [
        // POST <site base>/mignuti-consent/log – before authentication, so no frontend session/cookie is created.
        'mignuti/consent/log' => [
            'target' => \Mignuti\Consent\Middleware\LogEndpoint::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/base-redirect-resolver'],
        ],
        // Innermost: sees the rendered (or cached) HTML before TYPO3 adds the CSP header, so the nonce it uses counts.
        'mignuti/consent/html' => [
            'target' => \Mignuti\Consent\Middleware\HtmlFilter::class,
            'after' => ['typo3/cms-frontend/csp-headers', 'typo3/cms-frontend/output-compression'],
        ],
    ],
];
