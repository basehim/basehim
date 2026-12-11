<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use App\Core\Application;
use App\Core\Helpers;
use App\Core\HookRegistry;
use App\Core\Request;
use App\Core\Response;

/**
 * The request side of the redirect system (1.4.0), called by the Router.
 *
 *   beforeRoute()  normalize the path (slash, //, /index.php) and answer a
 *                  forced rule: public GET/HEAD only, one 301
 *   lowercase()    /About → /about, for core's content routes only
 *   onMiss()       a request that would be a 404: rules, then old
 *                  addresses, then (in the Router) route.miss
 *   notFound()     a 404 was answered: the `route.not_found` action, for
 *                  an app that keeps a list of them (core keeps none)
 *
 * The host and scheme (layer 2) stay in App\Services\CanonicalHost, which
 * runs first and builds its 301 with the normalized path, so a wrong host
 * and a trailing slash are one hop, not two.
 *
 * Filters and actions:
 *   redirect.resolve (filter) — ($answer, $path, $request): change or veto
 *                    (return null) a match before it is sent
 *   redirect.served  (action) — ($answer, $path) after a redirect is sent
 *   route.not_found  (action) — ($path, $request, $info) after a public GET
 *                    answered 404; $info: query, user_agent, referrer, host
 */
final class RedirectEngine
{
    /** Core controllers that serve stored content, whose paths are case-insensitive slugs. */
    public const CONTENT_HANDLERS = [
        'App\\Http\\Controllers\\Web\\PostController',
        'App\\Http\\Controllers\\Web\\PageController',
        'App\\Http\\Controllers\\Web\\TaxonomyController',
        'App\\Http\\Controllers\\Web\\ContentTypeController',
        'App\\Http\\Controllers\\Web\\ResolveController',
    ];

    /** Paths these layers never touch. */
    public const EXEMPT = ['/admin', Request::AJAX_PATH, '/api', '/mcp', '/oauth', '/.well-known', '/csp-report',
                           '/uploads', '/content', '/storage', '/install.php'];

    private ?array $settings = null;

    public function __construct(
        private RedirectService $rules,
        private UrlHistory $history
    ) {}

    public static function exempt(string $path): bool
    {
        $l = strtolower($path);
        foreach (self::EXEMPT as $p) {
            if ($l === $p || str_starts_with($l, rtrim($p, '/') . '/')) return true;
        }
        return false;
    }

    private function settings(): array
    {
        return $this->settings ??= $this->rules->settings();
    }

    /** The path as the visitor sent it, without the install base or query. */
    private static function rawPath(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        // Not parse_url(): it reads "//x" as a host and loses the path.
        $q = strpos($uri, '?');
        $p = $q === false ? $uri : substr($uri, 0, $q);
        if ($p === '' || $p[0] !== '/') $p = '/';
        $base = defined('BASEHIM_BASE') ? (string) BASEHIM_BASE : '';
        if ($base !== '' && str_starts_with($p, $base)) $p = substr($p, strlen($base)) ?: '/';
        return $p;
    }

    private static function query(): string
    {
        return (string) ($_SERVER['QUERY_STRING'] ?? '');
    }

    private static function isRead(Request $r): bool
    {
        $m = strtoupper($r->method);
        return $m === 'GET' || $m === 'HEAD';
    }

    /** Layer 3 (normalization) and forced rules, before routing. */
    public function beforeRoute(Request $request, string $path): ?Response
    {
        if (!self::isRead($request) || self::exempt($path)) return null;

        $raw = self::rawPath();
        $norm = UrlNormalizer::path($raw, $this->slashMode(), false);
        if ($norm !== $raw && !self::exempt($norm)) {
            return $this->redirect(Helpers::link($norm) . (self::query() !== '' ? '?' . self::query() : ''), 301, 'normalize');
        }

        $forced = $this->rules->matchForced($path, self::query(), self::host());
        if ($forced !== null) return $this->fromRule($forced, $path, $request);
        return null;
    }

    /** /About → /about for core content routes, when switched on. */
    public function lowercase(Request $request, string $path): ?Response
    {
        if (!self::isRead($request) || ($this->settings()['lowercase'] ?? '1') !== '1') return null;
        if (!UrlNormalizer::hasUpper($path) || self::exempt($path)) return null;
        $lower = UrlNormalizer::lowerAscii($path);
        return $this->redirect(Helpers::link($lower) . (self::query() !== '' ? '?' . self::query() : ''), 301, 'lowercase');
    }

    /** Before a 404: rules, then old addresses. */
    public function onMiss(Request $request, string $path): ?Response
    {
        if (!self::isRead($request) || self::exempt($path)) return null;

        $match = $this->rules->match($path, self::query(), self::host());
        if ($match !== null) return $this->fromRule($match, $path, $request);

        $h = $this->history->resolve($path, (string) ($this->settings()['deleted_content'] ?? '404'));
        if ($h !== null) {
            $answer = ['status' => $h['status'], 'location' => $h['location'], 'layer' => 'history'];
            if ($answer['location'] !== null && self::query() !== '') $answer['location'] .= '?' . self::query();
            return $this->send($answer, $path, $request);
        }
        return null;
    }

    /**
     * A public GET answered 404: tell listeners (a redirect manager's 404
     * list, an analytics app). Nothing is stored by core. Listeners run
     * after the page is built, inside the request: keep them quick.
     */
    public function notFound(Request $request, string $path): void
    {
        if (strtoupper($request->method) !== 'GET' || self::exempt($path)) return;
        try {
            $hooks = Application::getInstance()->make(HookRegistry::class);
            if (!$hooks->hasAction('route.not_found')) return;
            $hooks->doAction('route.not_found', $path, $request, [
                'query'      => self::query(),
                'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
                'referrer'   => substr((string) ($_SERVER['HTTP_REFERER'] ?? ''), 0, 2048),
                'host'       => self::host(),
            ]);
        } catch (\Throwable) {}
    }

    private function slashMode(): string
    {
        return ($this->settings()['trailing_slash'] ?? 'remove') === 'ignore' ? UrlNormalizer::SLASH_IGNORE : UrlNormalizer::SLASH_REMOVE;
    }

    /** Normalize a request URI for CanonicalHost's one-hop redirect. */
    public function normalizeUri(string $uri): string
    {
        $qp = strpos($uri, '?');
        $path = $qp === false ? $uri : substr($uri, 0, $qp);
        $q = $qp === false ? '' : substr($uri, $qp);
        $base = defined('BASEHIM_BASE') ? (string) BASEHIM_BASE : '';
        $rel = ($base !== '' && str_starts_with($path, $base)) ? (substr($path, strlen($base)) ?: '/') : $path;
        if (self::exempt($rel)) return $uri;
        return $base . UrlNormalizer::path($rel, $this->slashMode(), false) . $q;
    }

    private static function host(): string
    {
        return strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    }

    private function fromRule(array $m, string $path, Request $request): ?Response
    {
        return $this->send(['status' => (int) $m['status'], 'location' => $m['location'], 'layer' => 'rule', 'rule' => $m['rule']['id'] ?? null], $path, $request);
    }

    private function send(array $answer, string $path, Request $request): ?Response
    {
        try {
            $answer = Application::getInstance()->make(HookRegistry::class)->applyFilters('redirect.resolve', $answer, $path, $request);
        } catch (\Throwable) {}
        if (!is_array($answer)) return null;

        $status = (int) ($answer['status'] ?? 301);
        if ($status === 410 || $status === 451) {
            $r = $this->gonePage($status);
        } else {
            $loc = (string) ($answer['location'] ?? '');
            if ($loc === '') return null;
            // Hop guard: never send a visitor to the address they asked for.
            if (UrlNormalizer::key($loc) === UrlNormalizer::key($path) && !preg_match('#^https?://#i', $loc)) return null;
            $r = $this->redirect($loc, $status, (string) ($answer['layer'] ?? 'rule'));
        }
        try {
            Application::getInstance()->make(HookRegistry::class)->doAction('redirect.served', $answer, $path);
        } catch (\Throwable) {}
        return $r;
    }

    private function redirect(string $location, int $status, string $layer): Response
    {
        $r = Response::redirect($location, $status);
        $r->header('X-Redirect-By', 'Basehim');
        // A temporary redirect must not be cached by browsers or CDNs.
        if ($status === 302 || $status === 307) $r->header('Cache-Control', 'no-store');
        return $r;
    }

    /** The theme's 404 page, answered with 410 Gone or 451. */
    private function gonePage(int $status): Response
    {
        $c = new \App\Http\Controllers\Web\GoneController();
        $r = $c->page($status === 451 ? 'This page is unavailable for legal reasons.' : 'This page has been removed.');
        $r->status($status);
        $r->header('X-Redirect-By', 'Basehim');
        return $r;
    }

    // ── "Test a URL" ─────────────────────────────────────────────────────────

    /**
     * Which layer answers a URL, and every hop to the final address, worked
     * out in-process (nothing is fetched). For the Rules tab, REST and MCP.
     *
     * @return array{hops:list<array{url:string,status:int,layer:string,detail:string}>, final:string, loop:bool}
     */
    public function test(string $url): array
    {
        $hops = [];
        $origin = \App\Services\CanonicalOrigin::configured();
        $current = trim($url);
        if (!preg_match('#^https?://#i', $current)) {
            $current = rtrim((string) ($origin['origin'] ?? Helpers::url('')), '/') . '/' . ltrim($current, '/');
        }
        $seen = [];
        for ($i = 0; $i < 6; $i++) {
            if (isset($seen[$current])) return ['hops' => $hops, 'final' => $current, 'loop' => true];
            $seen[$current] = true;
            $step = $this->step($current);
            $hops[] = ['url' => $current] + $step;
            if ($step['location'] === null) break;
            $current = $step['location'];
        }
        return ['hops' => array_map(static function ($h) { unset($h['location']); return $h; }, $hops), 'final' => $current, 'loop' => false];
    }

    /** One step of test(): what this URL answers. */
    private function step(string $url): array
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        // The host as written, port included, for the next hop's URL.
        $hostPort = $host . (isset($p['port']) ? ':' . (int) $p['port'] : '');
        $scheme = strtolower((string) ($p['scheme'] ?? 'https'));
        $path = (string) ($p['path'] ?? '/');
        $query = (string) ($p['query'] ?? '');
        $origin = \App\Services\CanonicalOrigin::configured();
        $pref = '';
        try { $pref = (string) Application::getInstance()->make(\App\Services\SettingService::class)->get('permalinks', 'canonical_host', 'none'); } catch (\Throwable) {}

        if (self::exempt($path)) return ['status' => 200, 'layer' => 'exempt', 'detail' => 'Basehim\'s own area: never redirected', 'location' => null];

        if ($origin['host'] !== null && in_array($pref, ['www', 'root'], true)) {
            $other = ($this->settings()['other_hosts'] ?? 'redirect') === 'allow';
            $bare = preg_replace('/^www\./', '', (string) $origin['host']);
            $sameName = $host === $bare || $host === 'www.' . $bare;
            if ($host !== '' && $host !== $origin['host'] && (!$other || $sameName)) {
                $loc = $origin['origin'] . $this->normalizeUri($path . ($query !== '' ? '?' . $query : ''));
                return ['status' => 301, 'layer' => 'host', 'detail' => "{$host} isn't the site's address", 'location' => $loc];
            }
            if ($origin['scheme'] === 'https' && $scheme === 'http') {
                return ['status' => 301, 'layer' => 'scheme', 'detail' => 'plain HTTP (answered by the server rules)', 'location' => 'https://' . $hostPort . $path . ($query !== '' ? '?' . $query : '')];
            }
        }

        $norm = UrlNormalizer::path($path, $this->slashMode(), false);
        if ($norm !== $path) {
            return ['status' => 301, 'layer' => 'normalize', 'detail' => 'trailing slash, // or /index.php', 'location' => $scheme . '://' . $hostPort . $norm . ($query !== '' ? '?' . $query : '')];
        }

        $router = Application::getInstance()->make(\App\Core\Router::class);
        $route = $router->routeFor($path);
        if ($route !== null && $router->isContentRoute($route) && ($this->settings()['lowercase'] ?? '1') === '1' && UrlNormalizer::hasUpper($path)) {
            return ['status' => 301, 'layer' => 'lowercase', 'detail' => 'capital letters in a content address', 'location' => $scheme . '://' . $hostPort . UrlNormalizer::lowerAscii($path) . ($query !== '' ? '?' . $query : '')];
        }

        $live = $this->rules->liveContent($path);
        if ($live !== null) {
            $forced = $this->rules->matchForced($path, $query, $host);
            if ($forced === null) return ['status' => 200, 'layer' => 'content', 'detail' => $live, 'location' => null];
            return $this->ruleStep($forced, $scheme, $hostPort, 'rule saved over a live page');
        }
        if ($route !== null && !$router->isContentRoute($route)) {
            return ['status' => 200, 'layer' => 'route', 'detail' => 'served by ' . (($route['owner'] ?? null) ?: 'Basehim'), 'location' => null];
        }

        $m = $this->rules->match($path, $query, $host);
        if ($m !== null) return $this->ruleStep($m, $scheme, $hostPort, 'redirect #' . $m['rule']['id']);
        $h = $this->history->resolve($path, (string) ($this->settings()['deleted_content'] ?? '404'));
        if ($h !== null) {
            $loc = $h['location'] !== null ? $this->absolute($h['location'], $scheme, $hostPort) : null;
            return ['status' => $h['status'], 'layer' => 'history', 'detail' => 'an old address of ' . $h['row']['object_type'] . ' #' . $h['row']['object_id'], 'location' => $loc];
        }
        return ['status' => 404, 'layer' => 'none', 'detail' => 'nothing answers this address', 'location' => null];
    }

    private function ruleStep(array $m, string $scheme, string $host, string $detail): array
    {
        $loc = $m['location'] !== null ? $this->absolute((string) $m['location'], $scheme, $host) : null;
        return ['status' => (int) $m['status'], 'layer' => 'rule', 'detail' => $detail, 'location' => $loc];
    }

    private function absolute(string $loc, string $scheme, string $host): string
    {
        return preg_match('#^https?://#i', $loc) ? $loc : $scheme . '://' . $host . $loc;
    }
}
