<?php

/**
 * Extension Manager configuration for "mignuti_consent".
 */
$EM_CONF['mignuti_consent'] = [
    'title' => 'Mignuti Consent',
    'description' => 'Self-hosted, lightweight cookie consent banner for TYPO3: opt-in categories (necessary, preferences, statistics, marketing), Google Consent Mode v2, consent log without IP addresses, accessible dialog (WCAG 2.2 AA) and a Cookiebot compatibility mode (data-cookieconsent, data-cookieblock-src, window.Cookiebot). Configured via site set or static template, no template changes.',
    'category' => 'fe',
    'author' => 'Mignuti Media (Eduard Ditler)',
    'author_email' => 'media@mignuti.com',
    'author_company' => 'Mignuti Media',
    'state' => 'stable',
    'version' => '1.0.6',
    'constraints' => [
        'depends' => [
            'typo3' => '11.5.0-14.3.99',
            'php' => '8.1.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
    'autoload' => [
        'psr-4' => ['Mignuti\\Consent\\' => 'Classes/'],
    ],
];
