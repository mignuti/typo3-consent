<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Short-lived counters for the rate limit of the consent log endpoint (HMAC keys, one hour). Never the IP itself.
// File backend (WORD-145): needs no database table, so cache:flush and "Flush all caches" also work on
// installations where nobody ran extension:setup / the database compare after a deployment.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['mignuti_consent'] ??= [
    'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
    'backend' => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
    'options' => ['defaultLifetime' => 3600],
    'groups' => ['system'],
];
