<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Content elements "Cookie table" and "Cookie table with text" (WORD-126): rendered by
// tt_content.mignuticonsent_table / _tabletext (Configuration/TypoScript/setup.typoscript, lib.mignutiConsentTable).
(static function (): void {
    $ll = 'LLL:EXT:mignuti_consent/Resources/Private/Language/locallang.xlf:';
    $modern = (new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() >= 12;
    foreach (['mignuticonsent_table' => 'ce.table', 'mignuticonsent_tabletext' => 'ce.tabletext'] as $ctype => $key) {
        $item = $modern
            ? ['label' => $ll . $key, 'value' => $ctype, 'icon' => 'mignuti-consent-module', 'group' => 'special', 'description' => $ll . $key . '.description']
            : [$ll . $key, $ctype, 'mignuti-consent-module'];
        \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTcaSelectItem('tt_content', 'CType', $item);
        $GLOBALS['TCA']['tt_content']['ctrl']['typeicon_classes'][$ctype] = 'mignuti-consent-module';
        $GLOBALS['TCA']['tt_content']['types'][$ctype] = [
            'showitem' => '--palette--;;general, header, --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access, --palette--;;hidden, --palette--;;access',
        ];
    }
})();
