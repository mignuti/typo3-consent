<?php

declare(strict_types=1);

namespace Mignuti\Consent\Middleware;

use Mignuti\Consent\Frontend\Renderer;
use Mignuti\Consent\Frontend\ServiceCatalog;
use Mignuti\Consent\Log\LogRepository;
use Mignuti\Consent\Log\UnclassifiedRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * POST <site base>/mignuti-consent/log – stores one consent decision (see README "Consent log").
 * POST <site base>/mignuti-consent/unclassified – names of cookies/storage keys no configured service declares
 * (see README "Unclassified cookies"): names only, at most 40 per request, 10 requests per hour and client.
 *
 * Runs right after the site resolver and before authentication: no frontend session, no cookie is set.
 * Accepts only small same-origin JSON bodies; rate limit 30 requests per hour and client (the counter key
 * is an HMAC of IP + hour, kept only in the cache for one hour – the IP is never written to the log).
 * Always answers 204 for valid-looking requests (no information for probing).
 */
final class LogEndpoint implements MiddlewareInterface
{
    private const MAX_BODY = 2048;
    private const LIMIT_PER_HOUR = 30;
    private const ACTIONS = ['accept', 'reject', 'save', 'api', 'implied'];
    private const MAX_NAMES = 40;
    private const UNCLASSIFIED_PER_HOUR = 10;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $unclassified = str_ends_with($path, '/' . Renderer::UNCLASSIFIED_PATH);
        if (!$unclassified && !str_ends_with($path, '/' . Renderer::LOG_PATH)) {
            return $handler->handle($request);
        }
        if ($request->getMethod() !== 'POST') {
            return $this->respond(405)->withHeader('Allow', 'POST');
        }
        $fetchSite = $request->getHeaderLine('Sec-Fetch-Site');
        $origin = $request->getHeaderLine('Origin');
        if (($fetchSite !== '' && $fetchSite !== 'same-origin')
            || ($origin !== '' && parse_url($origin, \PHP_URL_HOST) !== $request->getUri()->getHost())) {
            return $this->respond(403);
        }
        $body = (string) $request->getBody();
        if ($unclassified) {
            return $this->unclassified($request, $body);
        }
        if ($body === '' || \strlen($body) > self::MAX_BODY) {
            return $this->respond(400);
        }
        $data = json_decode($body, true);
        if (!\is_array($data)) {
            return $this->respond(400);
        }
        $row = $this->validate($data);
        if ($row === null) {
            return $this->respond(400);
        }

        $site = $request->getAttribute('site');
        $siteId = \is_object($site) && \method_exists($site, 'getIdentifier') ? (string) $site->getIdentifier() : '';
        if (!$this->setting($site, 'log', true)) {
            return $this->respond(204);
        }
        if (!$this->allow($request)) {
            return $this->respond(429);
        }
        $row['site'] = substr($siteId, 0, 64);

        try {
            $repo = GeneralUtility::makeInstance(LogRepository::class);
            $repo->add($row);
            // Clean on write (about every 50th write), in addition to the command mignuti-consent:cleanup.
            if (random_int(1, 50) === 1) {
                $repo->purge($siteId, (int) $this->setting($site, 'logRetentionDays', 1095));
            }
        } catch (\Throwable $e) {
            return $this->respond(503);
        }

        return $this->respond(204);
    }

    /**
     * @param array<mixed> $d
     * @return array<string, mixed>|null
     */
    private function validate(array $d): ?array
    {
        $id = (string) ($d['id'] ?? '');
        $v = (string) ($d['v'] ?? '');
        $c = (string) ($d['c'] ?? '');
        $a = (string) ($d['a'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || preg_match('/^[A-Za-z0-9_-]{1,20}$/', $v) !== 1
            || preg_match('/^[01]{3}$/', $c) !== 1 || !\in_array($a, self::ACTIONS, true)) {
            return null;
        }
        $lang = (string) ($d['lang'] ?? '');
        $page = (string) ($d['p'] ?? '');
        $page = (string) parse_url($page, \PHP_URL_PATH);

        return [
            'consent_id' => $id,
            'config_version' => $v,
            'preferences' => (int) $c[0],
            'statistics' => (int) $c[1],
            'marketing' => (int) $c[2],
            'action' => $a,
            'language' => preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : '',
            'page' => mb_substr(preg_replace('/[^\x20-\x7E\x{A0}-\x{FFFF}]/u', '', $page) ?? '', 0, 255),
        ];
    }

    private function unclassified(ServerRequestInterface $request, string $body): ResponseInterface
    {
        if ($body === '' || \strlen($body) > 8192) {
            return $this->respond(400);
        }
        $data = json_decode($body, true);
        if (!\is_array($data) || !\is_array($data['n'] ?? null) || $data['n'] === [] || \count($data['n']) > self::MAX_NAMES) {
            return $this->respond(400);
        }
        $names = [];
        foreach ($data['n'] as $row) {
            if (!\is_array($row) || \count($row) !== 2 || !\is_string($row[0] ?? null) || !\in_array($row[1] ?? null, ['c', 'l', 's'], true)) {
                return $this->respond(400);
            }
            $name = ServiceCatalog::cookieName($row[0]);
            if ($name === '' || $name !== $row[0]) {
                return $this->respond(400);
            }
            $names[$row[1] . $name] = [$name, $row[1]];
        }
        $site = $request->getAttribute('site');
        if (!$this->setting($site, 'unclassified', true)) {
            return $this->respond(204);
        }
        if (!$this->allow($request, 'ru_', self::UNCLASSIFIED_PER_HOUR)) {
            return $this->respond(429);
        }
        $siteId = \is_object($site) && \method_exists($site, 'getIdentifier') ? substr((string) $site->getIdentifier(), 0, 64) : '';
        try {
            GeneralUtility::makeInstance(UnclassifiedRepository::class)->report($siteId, array_values($names));
        } catch (\Throwable $e) {
            return $this->respond(503);
        }

        return $this->respond(204);
    }

    private function allow(ServerRequestInterface $request, string $prefix = 'rl_', int $limit = self::LIMIT_PER_HOUR): bool
    {
        $params = $request->getAttribute('normalizedParams');
        $ip = \is_object($params) && \method_exists($params, 'getRemoteAddress')
            ? (string) $params->getRemoteAddress()
            : (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $key = $prefix . hash_hmac('sha256', $ip . '|' . gmdate('YmdH'), (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? 'mignuti_consent'));
        try {
            $cache = GeneralUtility::makeInstance(CacheManager::class)->getCache('mignuti_consent');
            $count = (int) $cache->get($key);
            if ($count >= $limit) {
                return false;
            }
            $cache->set($key, $count + 1, [], 3600);
        } catch (\Throwable $e) {
            // No cache available: do not block consent logging.
        }

        return true;
    }

    /** Site setting plugin.tx_mignuticonsent.<key> (site set), otherwise the default. */
    private function setting(mixed $site, string $key, bool|int $default): bool|int
    {
        if (!\is_object($site) || !\method_exists($site, 'getSettings')) {
            return $default;
        }
        try {
            $v = $site->getSettings()->get(Renderer::PREFIX . $key);
        } catch (\Throwable $e) {
            return $default;
        }
        if ($v === null || \is_array($v)) {
            return $default;
        }
        if (\is_bool($default)) {
            return \is_bool($v) ? $v : !\in_array(strtolower((string) $v), ['', '0', 'false'], true);
        }

        return is_numeric($v) ? max(0, (int) $v) : $default;
    }

    private function respond(int $status): ResponseInterface
    {
        return (new Response())->withStatus($status)->withHeader('Cache-Control', 'no-store');
    }
}
