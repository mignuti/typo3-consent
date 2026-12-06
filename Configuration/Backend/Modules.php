<?php

declare(strict_types=1);

// Backend module System → Mignuti Consent (TYPO3 12.4+; 11.5 registers it in ext_tables.php).
// access "user": admins always, editors only when the module is granted in their backend group.
return [
    'system_mignuticonsent' => [
        'parent' => 'system',
        'position' => ['bottom'],
        'access' => 'user',
        'workspaces' => 'live',
        'iconIdentifier' => 'mignuti-consent-module',
        'path' => '/module/system/mignuti-consent',
        'labels' => 'LLL:EXT:mignuti_consent/Resources/Private/Language/locallang_mod.xlf',
        'routes' => [
            '_default' => [
                'target' => \Mignuti\Consent\Controller\LogModuleController::class . '::handleRequest',
                'methods' => ['GET', 'POST'],
            ],
        ],
    ],
];
