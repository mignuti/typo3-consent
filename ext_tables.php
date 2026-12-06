<?php

declare(strict_types=1);

defined('TYPO3') or die();

// TYPO3 11.5 only: backend module System → Mignuti Consent (12.4+ uses Configuration/Backend/Modules.php).
if ((new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() < 12) {
    \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addModule(
        'system',
        'mignuticonsent',
        'bottom',
        '',
        [
            'routeTarget' => \Mignuti\Consent\Controller\LogModuleController::class . '::handleRequest',
            'access' => 'user,group',
            'name' => 'system_mignuticonsent',
            'iconIdentifier' => 'mignuti-consent-module',
            'labels' => 'LLL:EXT:mignuti_consent/Resources/Private/Language/locallang_mod.xlf',
            'workspaces' => 'online',
        ]
    );
}
