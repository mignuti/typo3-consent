<?php

declare(strict_types=1);

/*
 * Content Security Policy (TYPO3 12.3+). The extension loads nothing from other hosts; only the inline Google
 * Consent Mode default needs to be allowed. Its content is static, so its SHA-256 hash is added to script-src
 * (works on cached and statically cached pages). In addition the middleware mignuti/consent/html puts the
 * request nonce on the extension's scripts. TYPO3 11 / 12.0–12.2 do not read this file.
 */

use Mignuti\Consent\Frontend\Renderer;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Directive;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\HashValue;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Mutation;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\MutationCollection;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\MutationMode;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Scope;
use TYPO3\CMS\Core\Type\Map;

if (!class_exists(Scope::class) || !class_exists(Map::class) || !class_exists(HashValue::class)) {
    return [];
}

return Map::fromEntries([
    Scope::frontend(),
    new MutationCollection(
        new Mutation(MutationMode::Extend, Directive::ScriptSrc, HashValue::hash(Renderer::CONSENT_MODE_JS)),
        new Mutation(MutationMode::Extend, Directive::ScriptSrc, HashValue::hash(Renderer::UET_JS)),
    ),
]);
