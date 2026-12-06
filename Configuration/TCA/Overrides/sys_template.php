<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Static TypoScript template ("Include static (from extensions)" / "Include TypoScript sets"). Must live in
// TCA/Overrides: addStaticFile() writes to $GLOBALS['TCA'], which is not loaded yet in ext_localconf.php.
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addStaticFile(
    'mignuti_consent',
    'Configuration/TypoScript',
    'Mignuti Consent (cookie banner)'
);
