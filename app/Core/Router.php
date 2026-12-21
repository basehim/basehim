<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Router
 *
 * Pattern-based router with middleware groups. Captures the spec's
 * route registration, middleware pipeline, and middleware groups.
 */
final class Router
{
    /** @var array<int, array> */
    private array $routes = [];

    /**
     * Routes tried only after every normal route has missed.
     *
     * Apps boot inside bootstrap.php, before index.php loads the route files,
     * so a route an app registers with get() lands ahead of all of core's. The
     * router returns the first match, which means an app catch-all such as
     * '/{path:*}' shadows the entire site — /admin included. That is not a
     * mistake an app author can avoid by being careful; registration order is
     * simply not theirs to control.
     *
     * fallback() puts a route here instead, and this list is consulted only
     * when nothing else matched. It is the right place for the thing apps
     * actually want: "handle URLs this site would otherwise 404 on."
     *
     * @var array<int, array>
     */
    private array $fallbacks = [];

    private array $groupStack = [];

    public function __construct(private Application $app) {}

    public function get(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['GET', 'HEAD'], $pattern, $handler);
    }

    public function post(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['POST'], $pattern, $handler);
    }

    public function put(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['PUT'], $pattern, $handler);
    }

    public function patch(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['PATCH'], $pattern, $handler);
    }

    public function delete(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['DELETE'], $pattern, $handler);
    }

    public function any(string $pattern, callable|array|string $handler): self
    {
        return $this->add(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $pattern, $handler);
    }

    /**
     * A core content route (1.2.94): a GET route for content that is tried
     * after apps' own routes, just before the /{slug} catch-alls. Used for
     * app-registered content types (/events/{slug}), so an app that already
     * served those URLs itself keeps them, and its routes are not refused as
     * clashing with core.
     */
    public function content(string $pattern, callable|array|string $handler): self
    {
        $this->add(['GET', 'HEAD'], $pattern, $handler);
        $this->routes[count($this->routes) - 1]['content'] = true;
        return $this;
    }

    /**
     * Register a route that is only tried after every other route has missed.
     *
     * For apps that need to claim URLs the site does not otherwise serve —
     * imported redirects, a legacy permalink scheme, a custom 404. Registering
     * the same pattern with get() would shadow the whole site, because apps
     * boot before core's routes are loaded.
     *
     * Fallbacks are tried in registration order.
     */
    public function fallback(string $pattern, callable|array|string $handler, array $methods = ['GET', 'HEAD']): self
    {
        $this->fallbacks[] = [
            'methods'    => $methods,
            'pattern'    => '/' . ltrim($pattern, '/'),
            'handler'    => $handler,
            'middleware' => [],
            'owner'      => $this->owner,
        ];
        return $this;
    }

    /** The app whose boot() is running (AppService sets it), credited with the routes it adds. */
    private ?string $owner = null;

    /** Credit the routes added from now on to an app (null: core). Returns the previous owner. */
    public function setOwner(?string $slug): ?string
    {
        $prev = $this->owner;
        $this->owner = $slug;
        return $prev;
    }

    /**
     * Remove every route (and fallback) credited to an app, so an app whose
     * boot() failed part-way answers no URL (1.2.71, AppGuard). Returns how
     * many were removed.
     */
    public function forgetOwner(string $slug): int
    {
        $before = count($this->routes) + count($this->fallbacks);
        $this->routes = array_values(array_filter($this->routes, static fn($r) => ($r['owner'] ?? null) !== $slug));
        $this->fallbacks = array_values(array_filter($this->fallbacks, static fn($r) => ($r['owner'] ?? null) !== $slug));
        $this->reservedCache = null;
        $this->table = null;
        $this->routeKeys = [];
        $this->nameCount = [];
        foreach ($this->routes as $r) $this->remember($r);
        return $before - count($this->routes) - count($this->fallbacks);
    }

    /**
     * Every registered route, for documentation (the API reference screen):
     * [['methods' => [...], 'pattern' => '/api/v1/…', 'owner' => app slug|null,
     *   'fallback' => bool, 'protected' => bool], …]. 'protected' is true when
     * the route sits behind the Authenticate middleware.
     */
    public function routes(): array
    {
        $out = [];
        foreach ([[$this->routes, false], [$this->fallbacks, true]] as [$list, $fallback]) {
            foreach ($list as $r) {
                $mw = array_map('strval', (array) ($r['middleware'] ?? []));
                $out[] = [
                    'methods'   => array_values((array) $r['methods']),
                    'pattern'   => (string) $r['pattern'],
                    'owner'     => $r['owner'] ?? null,
                    'fallback'  => $fallback,
                    'protected' => (bool) array_filter($mw, static fn($m) => str_contains($m, 'Authenticate')),
                ];
            }
        }
        return $out;
    }

    /** @var string[]|null Cached reservedSegments(); cleared whenever a route is added. */
    private ?array $reservedCache = null;

    /** Whether the request being answered is in the admin or the AJAX gateway (set by dispatch). */
    private bool $privateArea = false;
    private ?Request $emitRequest = null;
    private string $emitPath = '/';

    /** The route being dispatched, while its middleware and handler run. */
    private ?array $current = null;

    /**
     * The app that registered the route being dispatched (its slug), or null
     * for core's routes and outside a dispatch. AdminAreaPolicy uses it to
     * guard an app's admin routes that its menu URL does not cover.
     */
    public function currentOwner(): ?string
    {
        $owner = $this->current['owner'] ?? null;
        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * The literal first path segment of every registered route: "admin",
     * "search", "feed", and those of installed apps. A page or post whose slug
     * is one of these could never be reached at /{slug} — the route answers
     * first — so PostService never hands one out, and Helpers::postUrl() keeps
     * such a legacy page at /page/{slug}.
     *
     * @return string[]
     */
    public function reservedSegments(): array
    {
        if ($this->reservedCache !== null) return $this->reservedCache;
        $out = [];
        foreach ($this->routes as $r) {
            $seg = explode('/', trim((string) ($r['pattern'] ?? ''), '/'))[0] ?? '';
            if ($seg !== '' && $seg[0] !== '{') $out[strtolower($seg)] = true;
        }
        return $this->reservedCache = array_keys($out);
    }

    public function add(array $methods, string $pattern, callable|array|string $handler): self
    {
        // Apply group stack
        $prefix = '';
        $groupMw = [];
        foreach ($this->groupStack as $group) {
            $prefix .= '/' . trim($group['prefix'] ?? '', '/');
            $groupMw = array_merge($groupMw, $group['middleware'] ?? []);
        }
        $prefix = $prefix === '' ? '' : '/' . trim($prefix, '/');
        $fullPattern = rtrim($prefix, '/') . '/' . ltrim($pattern, '/');
        $fullPattern = '/' . trim($fullPattern, '/');
        if ($fullPattern !== '/' && str_ends_with($fullPattern, '/')) {
            $fullPattern = rtrim($fullPattern, '/');
        }

        // Which area the route serves (1.2.72). Core's own routes are 'core'.
        // An app's route is 'admin' when it sits under /admin behind the
        // admin middleware (adminGet/adminPost), else it is a public route
        // added with the original helpers ('legacy').
        $area = 'core';
        if ($this->owner !== null) {
            $area = (str_starts_with($fullPattern . '/', '/admin/') && self::hasAdminAuth($groupMw)) ? 'admin' : 'legacy';
            // The same app registering the same route again (boot code run
            // twice) is not a second route.
            if ($this->isRepeat($this->owner, $area, $methods, $fullPattern)) return $this;
        }

        $this->reservedCache = null;
        $this->table = null;
        $this->routes[] = $route = [
            'methods'    => $methods,
            'pattern'    => $fullPattern,
            'handler'    => $handler,
            'middleware' => $groupMw,
            'owner'      => $this->owner,
            'area'       => $area,
            'options'    => [],
            'seq'        => ++$this->seq,
        ];
        $this->remember($route);
        return $this;
    }

    // ------------------------------------------------------------------
    // Public site routes for apps (1.2.72) — see docs/PUBLIC-ROUTES.md
    // ------------------------------------------------------------------

    /**
     * The registrar an app uses for its public pages and endpoints:
     *
     *     $site = $this->router()->site();     // in the app's boot()
     *     $site->get('/shop', [$this, 'index']);
     *     $site->get('/shop/{slug}', [$this, 'show'], ['where' => ['slug' => '[a-z0-9-]+']]);
     *     $site->post('/api/shop/cart', [$this, 'add'], ['rate' => [30, 60]]);
     *
     * Routes are credited to the app whose boot() is running. Outside an
     * app's boot nothing can be registered here.
     */
    public function site(): \App\Core\Routing\SiteRoutes
    {
        return new \App\Core\Routing\SiteRoutes($this, $this->owner);
    }

    /**
     * Store a route checked by SiteRoutes. Not for direct use.
     *
     * @internal
     */
    public function addSiteRoute(string $owner, array $methods, string $pattern, callable|array|string $handler, array $middleware, array $options): bool
    {
        if ($this->isRepeat($owner, 'site', $methods, $pattern)) return true;
        $this->reservedCache = null;
        $this->table = null;
        $this->routes[] = $route = [
            'methods'    => $methods,
            'pattern'    => $pattern,
            'handler'    => $handler,
            'middleware' => $middleware,
            'owner'      => $owner,
            'area'       => 'site',
            'options'    => $options,
            'seq'        => ++$this->seq,
        ];
        $this->remember($route);
        return true;
    }

    /** Whether a route name is taken already (by any app). */
    public function hasName(string $name): bool
    {
        return isset($this->nameCount[$name]);
    }

    /** Add a stored route to the lookups. */
    private function remember(array $r): void
    {
        $this->routeKeys[self::routeKey((string) ($r['owner'] ?? ''), (string) ($r['area'] ?? ''), $r['methods'], $r['pattern'])] = true;
        $name = $r['options']['name'] ?? null;
        if (is_string($name)) $this->nameCount[$name] = ($this->nameCount[$name] ?? 0) + 1;
    }

    private static function routeKey(string $owner, string $area, array $methods, string $pattern): string
    {
        // Methods in their given order, as the comparison this replaces did.
        return $owner . "\0" . $area . "\0" . $pattern . "\0" . implode(',', $methods);
    }

    private function isRepeat(string $owner, string $area, array $methods, string $pattern): bool
    {
        return isset($this->routeKeys[self::routeKey($owner, $area, $methods, $pattern)]);
    }

    /**
     * What a route's middleware checks (1.4.3, BH-DEC-08), for the app
     * health report: 'api' (API key or token), 'session' (signed in),
     * capabilities, and whether a group adds anything else. A route an app
     * puts in routeGroup(['middleware' => [Authenticate:api]]) was listed as
     * public with no checks.
     *
     * @return array{auth: ?string, capabilities: list<string>, other: list<string>}
     */
    public static function middlewareChecks(array $middleware): array
    {
        $out = ['auth' => null, 'capabilities' => [], 'other' => []];
        foreach ($middleware as $mw) {
            if (!is_string($mw) || $mw === '') { $out['other'][] = 'custom'; continue; }
            [$class, $arg] = array_pad(explode(':', $mw, 2), 2, '');
            $short = substr($class, (int) strrpos('\\' . $class, '\\'));
            if ($short === 'Authenticate') {
                $out['auth'] = $arg === 'api' ? 'api' : ($out['auth'] ?? 'session');
            } elseif ($short === 'CheckCapability') {
                foreach (explode(',', $arg) as $c) if (trim($c) !== '') $out['capabilities'][] = trim($c);
            } elseif ($short === 'AdminAreaPolicy') {
                $out['other'][] = 'admin area';
            } elseif (in_array($short, ['Idempotency', 'Cors', 'SiteRouteGuard'], true)) {
                continue;
            } else {
                $out['other'][] = $short;
            }
        }
        return $out;
    }

    private static function hasAdminAuth(array $middleware): bool
    {
        foreach ($middleware as $mw) {
            if (is_string($mw) && str_contains($mw, 'Middleware\\Authenticate') && !str_contains($mw, ':api')) return true;
        }
        return false;
    }

    /** Monotonic registration counter, for a stable order. */
    private int $seq = 0;

    /** @var array{routes: array, rejected: array}|null the effective route table, built on first dispatch */
    private ?array $table = null;

    /**
     * Lookups kept beside $routes (1.2.79), so registering a route is not a
     * scan of every route registered before it:
     *   $routeKeys  owner|area|pattern|methods => true  (isRepeat)
     *   $nameCount  route name => how many routes carry it  (hasName)
     */
    private array $routeKeys = [];
    private array $nameCount = [];

    /**
     * Paths only core may serve. A public app route under one of these is
     * refused: /admin needs the admin middleware (adminGet/adminPost), the
     * rest belong to core's gateway, API, OAuth and file serving.
     */
    public const RESERVED_PREFIXES = ['/admin', '/ajax', '/api/v1', '/mcp', '/oauth', '/.well-known', '/uploads', '/content', '/storage', '/install.php'];

    /**
     * Core routes an app may take over, and only by asking for it with the
     * 'replace' option: the home page and search. Every other core route
     * always wins over an app's.
     */
    public const REPLACEABLE = ['GET /', 'GET /search'];

    /**
     * The routes in the order they are tried, and the app routes that were
     * refused. Precedence (deterministic, whatever order apps boot in):
     *
     *  1. app routes that replace a replaceable core route ('replace' => true);
     *  2. core's routes whose first segment is literal (/admin/…, /api/v1/…,
     *     /search, /feed, /posts/{slug} …);
     *  3. app routes, admin and public, most specific first: more literal
     *     segments, then fewer parameters, then a wildcard last, then
     *     registration order;
     *  4. core's content catch-alls (/{slug}, /{category}/{slug}), so an app's
     *     /shop is reached before a page lookup, as before.
     *
     * Refused, with the reason logged once and shown in the app's report:
     * a public route under a reserved prefix or under /admin, one whose first
     * segment is a parameter (it would swallow every page), one a core route
     * already answers (same method and path shape), and one another app
     * registered first.
     *
     * @return array{routes: array<int, array>, rejected: array<int, array>}
     */
    public function table(): array
    {
        if ($this->table !== null) return $this->table;

        $core = [];
        $coreCatch = [];
        $coreContent = [];
        $apps = [];
        foreach ($this->routes as $r) {
            if (($r['owner'] ?? null) === null) {
                $first = explode('/', trim($r['pattern'], '/'))[0] ?? '';
                if (!empty($r['content'])) $coreContent[] = $r;
                elseif ($first !== '' && $first[0] === '{') $coreCatch[] = $r; else $core[] = $r;
            } else {
                $apps[] = $r;
            }
        }

        /*
         * Indexes (1.2.79), so each app route is checked against core's and
         * the earlier app routes by lookup, not by comparing it with every one
         * of them. With ~300 core and ~800 app routes the pairwise version ran
         * about a million regex calls per request: 0.5–4 s before any page
         * could start. Same routes, same order, same messages.
         *
         *   $shapeOf          pattern => shape, each worked out once
         *   $coreByShape      method => shape => first core route (index) with it
         *   $coreParamByFirst literal first segment => core routes with parameters
         *   $coreParamMixed   core routes with a parameter inside their first
         *                     segment (/sitemap-{name}.xml): any fixed path may match
         *   $accByShape       method => shape => first accepted app route with it
         */
        $shapeOf = [];
        $shape = static function (string $p) use (&$shapeOf): string {
            return $shapeOf[$p] ??= self::shape($p);
        };
        $coreByShape = [];
        $coreParamByFirst = [];
        $coreParamMixed = [];
        foreach ($core as $i => $c) {
            $s = $shape($c['pattern']);
            foreach ($c['methods'] as $m) $coreByShape[$m][$s] ??= $i;
            if (str_contains($c['pattern'], '{')) {
                $cFirst = explode('/', trim($c['pattern'], '/'))[0] ?? '';
                if (str_contains($cFirst, '{')) $coreParamMixed[] = $i;
                else $coreParamByFirst[$cFirst][] = $i;
            }
        }
        $coreRegex = [];
        $accByShape = [];

        $accepted = [];
        $replacing = [];
        $rejected = [];
        $reject = static function (array $r, string $reason, string $detail) use (&$rejected): void {
            $rejected[] = [
                'owner' => $r['owner'], 'area' => $r['area'], 'methods' => array_values(array_diff($r['methods'], ['HEAD'])) ?: $r['methods'],
                'pattern' => $r['pattern'], 'reason' => $reason, 'detail' => $detail,
            ];
        };

        foreach ($apps as $r) {
            $pattern = $r['pattern'];
            $public = $r['area'] !== 'admin';
            $first = explode('/', trim($pattern, '/'))[0] ?? '';

            if ($first !== '' && $first[0] === '{') {
                $reject($r, 'catch-all', 'Its first segment is a parameter, so it would answer every page of the site. Start it with a fixed word (/shop/{slug}), or use fallback() for URLs nothing else serves.');
                continue;
            }
            if ($public && ($pattern === '/admin' || str_starts_with($pattern, '/admin/'))) {
                $reject($r, 'admin-path', 'A public route cannot live under /admin, where it would skip the admin sign-in and permission checks. Register it with adminGet()/adminPost().');
                continue;
            }
            if ($pattern === Request::AJAX_PATH) {
                $reject($r, 'reserved', 'The AJAX gateway is core\'s. Register AJAX actions with ajax().');
                continue;
            }
            if ($r['area'] === 'site') {
                foreach (self::RESERVED_PREFIXES as $prefix) {
                    if ($pattern === $prefix || str_starts_with($pattern, $prefix . '/')) {
                        $reject($r, 'reserved', "Paths under {$prefix} are reserved for core.");
                        continue 2;
                    }
                }
            }

            $methods = array_diff($r['methods'], ['HEAD']) ?: $r['methods'];
            $s = $shape($pattern);

            // The first core route (in core's order) that shares a method and
            // has the same shape or, for a fixed path, matches it. A fixed core
            // path that matches has the same shape, so only core routes with
            // parameters need their regex: those under the same first segment,
            // and those with a parameter inside their first segment.
            $hitIndex = null;
            foreach ($methods as $m) {
                $i = $coreByShape[$m][$s] ?? null;
                if ($i !== null && ($hitIndex === null || $i < $hitIndex)) $hitIndex = $i;
            }
            if (!str_contains($pattern, '{')) {
                $candidates = $coreParamByFirst[$first] ?? [];
                if ($coreParamMixed) {
                    $candidates = array_merge($candidates, $coreParamMixed);
                    sort($candidates);
                }
                foreach ($candidates as $i) {
                    if ($hitIndex !== null && $i >= $hitIndex) break;
                    if (!array_intersect($methods, $core[$i]['methods'])) continue;
                    if (preg_match($coreRegex[$i] ??= self::compile($core[$i]['pattern']), $pattern)) {
                        $hitIndex = $i;
                        break;
                    }
                }
            }
            if ($hitIndex !== null) {
                $hit = $core[$hitIndex];
                $key = ($r['methods'][0] ?? 'GET') . ' ' . $hit['pattern'];
                if ($r['area'] === 'site' && !empty($r['options']['replace']) && in_array($key, self::REPLACEABLE, true) && !isset($replacing[$key])) {
                    $replacing[$key] = $r;
                    continue;
                }
                $reject($r, 'core-conflict', "Core already serves {$key}" . ($hit['pattern'] !== $pattern ? " (matches {$pattern})" : '') . '. Core routes always win' . (in_array($key, self::REPLACEABLE, true) ? "; to take this one over, register it with ['replace' => true]." : '.'));
                continue;
            }

            // The earliest accepted app route with a shared method and the same shape.
            $dup = null;
            foreach ($methods as $m) {
                $a = $accByShape[$m][$s] ?? null;
                if ($a !== null && ($dup === null || $a[0] < $dup[0])) $dup = $a;
            }
            if ($dup !== null) {
                $a = $dup[1];
                $by = $a['owner'] === $r['owner'] ? 'this app, earlier' : "the app '{$a['owner']}'";
                $reject($r, 'duplicate', "{$a['pattern']} is already registered by {$by}; the first registration is kept.");
                continue;
            }
            $n = count($accepted);
            foreach ($r['methods'] as $m) $accByShape[$m][$s] ??= [$n, $r];
            $accepted[] = $r;
        }

        $spec = [];
        foreach ($accepted as $a) $spec[$a['pattern']] ??= self::specificity($a['pattern']);
        usort($accepted, static function (array $a, array $b) use ($spec): int {
            return $spec[$b['pattern']] <=> $spec[$a['pattern']] ?: $a['seq'] <=> $b['seq'];
        });

        return $this->table = [
            'routes' => array_merge(array_values($replacing), $core, $accepted, $coreContent, $coreCatch),
            'rejected' => $rejected,
        ];
    }

    /** App routes that were refused, with the reason. */
    public function rejected(?string $owner = null): array
    {
        $all = $this->table()['rejected'];
        return $owner === null ? $all : array_values(array_filter($all, static fn($r) => $r['owner'] === $owner));
    }

    /** "/shop/{slug}" and "/shop/{id}" have the same shape: "/shop/{}". */
    private static function shape(string $pattern): string
    {
        // A wildcard ({p:*}) or optional ({p?}) segment is a different shape.
        return (string) preg_replace_callback('/\{[a-zA-Z_]\w*(\?|:\*)?\}/', static fn($m) => '{' . ($m[1] ?? '') . '}', $pattern);
    }

    /** Sort key: literal segments first, then fewer parameters, wildcards last. */
    private static function specificity(string $pattern): array
    {
        $lit = 0; $params = 0; $wild = 0;
        foreach (explode('/', trim($pattern, '/')) as $seg) {
            if ($seg === '') continue;
            if ($seg[0] !== '{') { $lit++; continue; }
            if (str_ends_with($seg, ':*}')) $wild++; else $params++;
        }
        return [$lit, -$wild, -$params];
    }

    /**
     * The regex a route pattern compiles to, shared by match() and table()
     * and kept for the request (1.2.79: each pattern was compiled again for
     * every path it was tried against).
     *
     *   {param}    one path segment ([^/]+), or what 'where' allows for it
     *   {param:*}  anything, slashes included (.+) — catch-all paths
     *   {param?}   an optional segment
     */
    private static function compile(string $pattern, array $where = []): string
    {
        static $cache = [];
        $key = $where ? $pattern . "\0" . serialize($where) : $pattern;
        if (isset($cache[$key])) return $cache[$key];
        $regex = preg_replace_callback('/\{([a-zA-Z_]\w*)(\?|:\*)?\}/', static function ($m) use ($where) {
            $name = $m[1];
            $mod = $m[2] ?? '';
            // A 'where' constraint (validated by SiteRoutes) narrows one segment.
            $seg = isset($where[$name]) ? '(?:' . $where[$name] . ')' : '[^/]+';
            if ($mod === '?') return '(?:/(?P<' . $name . '>' . $seg . '))?';
            if ($mod === ':*') return '(?P<' . $name . '>.+)';
            return '(?P<' . $name . '>' . $seg . ')';
        }, $pattern);
        // Handle optional segments cleanly.
        return $cache[$key] = '#^' . str_replace('/(?:', '(?:', (string) $regex) . '$#';
    }

    /**
     * The URL of a named route, with its parameters filled in and the install
     * base in front: $router->url('shop.item', ['slug' => 'blue-mug']).
     * Null when no accepted route has that name or a parameter is missing.
     */
    public function url(string $name, array $params = []): ?string
    {
        foreach ($this->table()['routes'] as $r) {
            if (($r['options']['name'] ?? null) !== $name) continue;
            $missing = false;
            $path = preg_replace_callback('/\{([a-zA-Z_]\w*)(\?|:\*)?\}/', function ($m) use ($params, &$missing) {
                $v = $params[$m[1]] ?? null;
                if ($v === null || $v === '') {
                    if (($m[2] ?? '') !== '?') $missing = true;
                    return '';
                }
                return ($m[2] ?? '') === ':*'
                    ? implode('/', array_map('rawurlencode', explode('/', (string) $v)))
                    : rawurlencode((string) $v);
            }, $r['pattern']);
            if ($missing) return null;
            $base = defined('BASEHIM_BASE') ? (string) BASEHIM_BASE : '';
            return $base . '/' . ltrim(rtrim((string) $path, '/'), '/');
        }
        return null;
    }

    /** The route being dispatched (methods, pattern, owner, area, options), or null. */
    /**
     * The route that would answer a GET for $path, or null (1.4.0). For the
     * redirect rules' live-page check and the "test a URL" tool.
     */
    public function routeFor(string $path, string $method = 'GET'): ?array
    {
        foreach ($this->table()['routes'] as $route) {
            if (!in_array($method, $route['methods'], true)) continue;
            if ($this->match($route['pattern'], $path, $route['options']['where'] ?? []) !== null) return $route;
        }
        return null;
    }

    /**
     * Is this one of core's content routes, whose answer depends on what is
     * stored (a post, page, term or app item), rather than a fixed page?
     */
    public function isContentRoute(array $route): bool
    {
        if (!empty($route['content'])) return true;
        if (($route['owner'] ?? null) !== null) return false;
        $h = $route['handler'] ?? null;
        $class = is_array($h) ? (string) ($h[0] ?? '') : '';
        return in_array($class, \App\Services\Redirects\RedirectEngine::CONTENT_HANDLERS, true);
    }

    public function currentRoute(): ?array
    {
        if ($this->current === null) return null;
        $r = $this->current;
        unset($r['handler']);
        return $r;
    }

    private function logAppRouteFailure(array $route, Request $request, \Throwable $e): void
    {
        $root = defined('BASEHIM_ROOT') ? (string) BASEHIM_ROOT : '';
        $where = str_replace($root . '/', '', $e->getFile()) . ':' . $e->getLine();
        $msg = sprintf("Route %s %s failed: %s: %s (%s)", $request->method, $route['pattern'], get_class($e),
            str_replace($root . '/', '', $e->getMessage()), $where);
        try { $this->app->make(\App\Services\AppLogger::class)->log((string) $route['owner'], 'error', $msg, []); } catch (\Throwable) {}
    }

    /** Write each refused route to the core log and its app's log, once a day. */
    private function logRejected(): void
    {
        $rejected = $this->table()['rejected'];
        if (!$rejected) return;
        try {
            $cache = $this->app->make(Cache::class);
            foreach ($rejected as $r) {
                $key = 'routes.rejected.' . sha1(json_encode($r));
                if ($cache->has($key)) continue;
                $cache->set($key, 1, 86400);
                $msg = sprintf("App '%s': route %s %s not registered (%s). %s", (string) $r['owner'], implode('|', $r['methods']), $r['pattern'], $r['reason'], $r['detail']);
                try { $this->app->make(Logger::class)->warning($msg, ['app' => $r['owner'], 'reason' => $r['reason']]); } catch (\Throwable) {}
                try { $this->app->make(\App\Services\AppLogger::class)->log((string) $r['owner'], 'warning', $msg, []); } catch (\Throwable) {}
            }
        } catch (\Throwable) {}
    }

    public function group(array $attributes, callable $callback): void
    {
        $this->groupStack[] = $attributes;
        $callback($this);
        array_pop($this->groupStack);
    }

    public function dispatch(): void
    {
        $request = Request::capture();
        $this->app->instance(Request::class, $request);

        $method = $request->method;
        $path = $request->path();
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        // Strip the install base prefix (set in index.php) so routes registered
        // as '/admin/login' work whether the install is at '/' or '/basehim/'.
        $base = defined('BASEHIM_BASE') ? BASEHIM_BASE : '';
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
            if ($path === '' || $path === false) {
                $path = '/';
            }
        }

        // The admin and the AJAX gateway are never for search engines (1.2.50).
        $this->privateArea = $path === '/admin' || str_starts_with($path, '/admin/') || $path === Request::AJAX_PATH;
        $this->emitRequest = $request;
        $this->emitPath = $path;

        // A path with "." or ".." segments or a NUL byte, encoded or not, is
        // never a page: refuse it before any handler sees it (1.2.72).
        if (self::malformedPath($path)) {
            $this->emit($this->errorResponse($request, 400, 'Bad Request', 'The address is not valid.'));
            return;
        }

        // One canonical host (1.3.2): a public page requested on any other
        // host (a cPanel alias, the bare or www form, the server's IP) gets
        // one 301 to the verified canonical origin. Also answers the probe
        // that verification sends. The admin, AJAX, API and MCP are exempt.
        try {
            $canonical = \App\Services\CanonicalHost::handle($request, $path);
        } catch (\Throwable) {
            $canonical = null;
        }
        if ($canonical !== null) {
            $this->emit($canonical);
            return;
        }
        // The check itself runs on an administrator's page view, once, never
        // on a visitor's: it makes one request to the site's own address.
        if ($method === 'GET' && ($path === '/admin' || str_starts_with($path, '/admin/'))
            && !str_starts_with($path, '/admin/login') && !empty($_COOKIE)) {
            \App\Services\CanonicalHost::verifyIfDue();
            try {
                $this->app->make(\App\Services\Redirects\RedirectMaintenance::class)->onAdminView();
            } catch (\Throwable) {}
        }

        // Redirects (1.4.0): one 301 for a non-canonical spelling of the
        // path (trailing slash, //, /index.php/…) and for the rare rule saved
        // over a live page on purpose. Public GET/HEAD only.
        $engine = null;
        if (!$this->privateArea) {
            try {
                $engine = $this->app->make(\App\Services\Redirects\RedirectEngine::class);
                $early = $engine->beforeRoute($request, $path);
            } catch (\Throwable) {
                $early = null;
            }
            if ($early !== null) {
                $this->emit($early);
                return;
            }
        }

        $table = $this->table()['routes'];
        $this->logRejected();

        foreach ($table as $route) {
            if (!in_array($method, $route['methods'], true)) {
                continue;
            }

            $params = $this->match($route['pattern'], $path, $route['options']['where'] ?? []);
            if ($params === null) {
                continue;
            }

            // Parameters are decoded and checked: a parameter may not smuggle
            // in a slash or a NUL byte. Public app routes since 1.2.72; core's
            // routes too since 1.2.76, so a Unicode slug (/اردو-خبریں, sent as
            // %D8%A7…) reaches its handler as the slug that is stored.
            $decoded = self::decodeParams($route['pattern'], $params);
            if ($decoded === null) {
                $this->emit($this->errorResponse($request, 400, 'Bad Request', 'A part of the address is not valid.'));
                return;
            }
            $params = $decoded;

            // /About → /about, for core's content routes only: an app's own
            // route may take a case-sensitive token.
            if ($engine !== null && $this->isContentRoute($route)) {
                try { $lower = $engine->lowercase($request, $path); } catch (\Throwable) { $lower = null; }
                if ($lower !== null) {
                    $this->emit($lower);
                    return;
                }
            }

            $this->current = $route;
            $obLevel = ob_get_level();
            try {
                $response = $this->runMiddleware($route['middleware'], $request, function ($req) use ($route, $params) {
                    return $this->callHandler($route['handler'], $req, $params);
                });
            } catch (\Throwable $e) {
                // Whatever the handler had half-rendered is dropped (1.2.86):
                // a view that threw mid-way left its output buffers open, and
                // that partial page — without the admin layout — reached the
                // browser ahead of the page meant to answer the failure.
                while (ob_get_level() > $obLevel) { if (!@ob_end_clean()) break; }
                // An app's route failed: say which app, route and kind of
                // failure in its own log, then let the error page answer
                // (core's ErrorHandler: no details for visitors).
                if (($route['owner'] ?? null) !== null) {
                    $this->logAppRouteFailure($route, $request, $e);
                    // The app needs a permission it hasn't been allowed
                    // (1.2.85): ask for it on the spot instead of a 500.
                    $pm = \App\Core\AppPermissionMissing::in($e);
                    if ($pm !== null && ($answer = \App\Http\Controllers\Admin\AppPermissionPage::answer($request, $pm)) !== null) {
                        $this->emit($answer);
                        return;
                    }
                }
                throw $e;
            }

            /*
             * A matched route that answers 404 is still a miss as far as the
             * visitor is concerned, and core's '/{slug}' catch-all matches
             * every single-segment path — so without this, `route.miss` would
             * never fire for the ordinary case of an old permalink. Only a 404
             * is offered around; any other status means the route handled it.
             */
            // The AJAX gateway's 404 is a JSON answer ("no such action"), not a
            // missing page: a redirect or custom-404 app must not replace it.
            if ($response->getStatus() === 404 && $path !== Request::AJAX_PATH) {
                $handled = $this->redirectMiss($engine, $request, $path) ?? $this->offerMiss($request, $path);
                if ($handled instanceof Response) {
                    $this->emit($handled);
                    return;
                }
                $this->logMiss($engine, $request, $path);
            }

            $this->emit($response);
            return;
        }

        // Nothing matched. Give fallback routes their turn before 404ing —
        // these were registered by apps that want the URLs this site does not
        // otherwise serve.
        foreach ($this->fallbacks as $route) {
            if (!in_array($method, $route['methods'], true)) {
                continue;
            }
            $params = $this->match($route['pattern'], $path);
            if ($params === null) {
                continue;
            }
            $this->current = $route;
            try {
                $response = $this->runMiddleware($route['middleware'], $request, function ($req) use ($route, $params) {
                    return $this->callHandler($route['handler'], $req, $params);
                });
            } catch (\Throwable $e) {
                // A broken fallback must not turn a missing page into a 500.
                try {
                    $this->app->make(Logger::class)->error('Fallback route failed: ' . $e->getMessage());
                } catch (\Throwable) {}
                continue;
            }
            // A fallback may decline by returning null, letting the next one —
            // or the 404 — have the request.
            if ($response !== null) {
                $this->emit($this->normalizeResponse($response));
                return;
            }
        }

        /*
         * Last chance before the 404: let listeners handle the miss.
         *
         * A listener returns a Response to take the request, or null to pass.
         * This is what an app needs to redirect an old URL without registering
         * a route, and it runs here — after every route has had its say — so
         * it cannot shadow a page the site can genuinely serve.
         */
        $handled = $this->redirectMiss($engine, $request, $path) ?? $this->offerMiss($request, $path);
        if ($handled instanceof Response) {
            $this->emit($handled);
            return;
        }

        // The path exists, but not for this method: 405 with the methods it
        // does take. Core's content catch-alls are left out, or every POST to
        // an unknown one-segment path would claim to be a 405 (1.2.72).
        $allowed = $this->allowedMethods($table, $path);
        if ($allowed) {
            $r = $this->errorResponse($request, 405, 'Method Not Allowed', "This address accepts " . implode(', ', $allowed) . '.');
            $r->header('Allow', implode(', ', $allowed));
            $this->emit($r);
            return;
        }

        // 404 fallback
        $this->logMiss($engine, $request, $path);
        $response = $this->notFound($request);
        $this->emit($response);
    }

    /** Redirect rules, then old addresses, before a 404 (1.4.0). */
    private function redirectMiss(?object $engine, Request $request, string $path): ?Response
    {
        if ($engine === null) return null;
        try {
            return $engine->onMiss($request, $path);
        } catch (\Throwable $e) {
            try { $this->app->make(Logger::class)->error('Redirect lookup failed: ' . $e->getMessage()); } catch (\Throwable) {}
            return null;
        }
    }

    private function logMiss(?object $engine, Request $request, string $path): void
    {
        if ($engine === null) return;
        try { $engine->notFound($request, $path); } catch (\Throwable) {}
    }

    /**
     * Last chance before a 404 is shown: let listeners claim the request.
     *
     * A listener returns a Response to take it, or null to pass. Called both
     * when no route matched and when a matched route answered 404, because
     * core's '/{slug}' catch-all means the second case is the common one.
     */
    private function offerMiss(Request $request, string $path): ?Response
    {
        try {
            $hooks = $this->app->make(HookRegistry::class);
            $handled = $hooks->applyFilters('route.miss', null, $request, $path);
            return $handled instanceof Response ? $handled : null;
        } catch (\Throwable $e) {
            try {
                $this->app->make(Logger::class)->error('route.miss listener failed: ' . $e->getMessage());
            } catch (\Throwable) {}
        }
        return null;
    }

    /** @return string[] the methods other routes accept for this path (none: it is unknown) */
    private function allowedMethods(array $table, string $path): array
    {
        $out = [];
        foreach ($table as $r) {
            if (($r['owner'] ?? null) === null) {
                $first = explode('/', trim($r['pattern'], '/'))[0] ?? '';
                if ($first !== '' && $first[0] === '{') continue;
            }
            if ($this->match($r['pattern'], $path, $r['options']['where'] ?? []) !== null) {
                foreach ($r['methods'] as $m) $out[$m] = true;
            }
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    private static function malformedPath(string $path): bool
    {
        $decoded = rawurldecode($path);
        if (str_contains($decoded, "\0") || str_contains($path, "\0")) return true;
        foreach (explode('/', $decoded) as $seg) {
            if ($seg === '.' || $seg === '..') return true;
        }
        return false;
    }

    /** @return array<string,string>|null decoded parameters, or null when one is not allowed */
    private static function decodeParams(string $pattern, array $params): ?array
    {
        $wild = [];
        if (preg_match_all('/\{([a-zA-Z_]\w*):\*\}/', $pattern, $m)) $wild = array_flip($m[1]);
        foreach ($params as $k => $v) {
            $d = rawurldecode((string) $v);
            if (str_contains($d, "\0") || (!isset($wild[$k]) && str_contains($d, '/'))) return null;
            if (!mb_check_encoding($d, 'UTF-8')) return null;
            $params[$k] = $d;
        }
        return $params;
    }

    /** A plain error answer, JSON for API-style requests, with no internals. */
    private function errorResponse(Request $request, int $status, string $title, string $detail): Response
    {
        if (str_starts_with($request->path(), '/api/') || $request->wantsJson()) {
            return Response::json(['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail], $status);
        }
        // The page every standalone answer uses (1.3.0): it had inline CSS with fixed colours.
        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        $html = \App\Core\Http\StatusPage::html($status, $title, $detail, [
            'tone' => $status >= 500 ? 'danger' : 'warning',
            'actions' => [['label' => 'Home', 'href' => $base . '/', 'primary' => true, 'icon' => 'home']],
        ]);
        return Response::html($html, $status);
    }

    private function match(string $pattern, string $path, array $where = []): ?array
    {
        // {param} one segment, {param:*} anything (slashes too), {param?} optional.
        $regex = self::compile($pattern, $where);

        if (preg_match($regex, $path, $matches)) {
            $params = [];
            foreach ($matches as $k => $v) {
                if (is_string($k)) {
                    $params[$k] = $v;
                }
            }
            return $params;
        }

        return null;
    }

    private function callHandler(callable|array|string $handler, Request $request, array $params): Response
    {
        if (is_array($handler) && count($handler) === 2) {
            [$target, $method] = $handler;
            // [$object, 'method']    -> already-bound callable (e.g. from apps).
            // [$className, 'method'] -> resolve the controller via the container.
            $controller = is_object($target) ? $target : $this->app->make($target);
            $result = $controller->{$method}($request, ...array_values($params));
        } elseif (is_string($handler) && str_contains($handler, '@')) {
            [$class, $method] = explode('@', $handler);
            $controller = $this->app->make($class);
            $result = $controller->{$method}($request, ...array_values($params));
        } elseif (is_callable($handler)) {
            $result = $handler($request, ...array_values($params));
        } else {
            throw new \RuntimeException('Invalid route handler');
        }

        return $this->normalizeResponse($result);
    }

    private function normalizeResponse(mixed $result): Response
    {
        if ($result instanceof Response) return $result;
        if (is_string($result)) return new Response($result);
        if (is_array($result) || is_object($result)) return Response::json($result);
        if ($result === null) return new Response('', 204);
        return new Response((string) $result);
    }

    private function runMiddleware(array $middleware, Request $request, \Closure $core): Response
    {
        $stack = array_reverse($middleware);
        $next = $core;
        foreach ($stack as $mw) {
            if (is_string($mw)) {
                // Support "ClassName:arg1,arg2" syntax
                if (str_contains($mw, ':')) {
                    [$cls, $argString] = explode(':', $mw, 2);
                    $args = explode(',', $argString);
                    $mwInstance = new $cls(...$args);
                } else {
                    $mwInstance = $this->app->make($mw);
                }
            } else {
                $mwInstance = $mw;
            }
            $currentNext = $next;
            $next = function (Request $req) use ($mwInstance, $currentNext) {
                return $this->normalizeResponse($mwInstance->handle($req, $currentNext));
            };
        }
        return $this->normalizeResponse($next($request));
    }

    private function emit(Response $response): void
    {
        /*
         * X-Robots-Tag on every admin and AJAX response — pages, JSON,
         * downloads and redirects alike. The meta tag in the admin layouts
         * only covers HTML, and robots.txt's "Disallow: /admin/" only asks
         * crawlers not to fetch; neither keeps an address that was linked
         * from somewhere out of an index the way this header does.
         */
        if ($this->privateArea && !isset($response->getHeaders()['X-Robots-Tag'])) {
            $response->header('X-Robots-Tag', 'noindex, nofollow');
        }
        // The frontend admin bar for signed-in users who manage the site
        // (1.2.96). Before the security headers, so its scripts get the
        // page's nonce; it never throws, and costs visitors one isset().
        \App\Core\AdminBar\AdminBarInjector::apply($response, $this->emitRequest ?? Request::capture(), $this->privateArea,
            $this->emitPath, $this->currentRoute());
        // Security headers and the page's CSP nonces (1.2.90, Settings → Security).
        \App\Services\SecurityHeaders::apply($response, $this->emitRequest ?? Request::capture(), $this->privateArea);
        $response->send();
    }

    private function notFound(Request $request): Response
    {
        if (str_starts_with($request->path(), '/api/') || $request->wantsJson()) {
            return Response::json([
                'type'   => 'https://basehim.io/errors/not-found',
                'title'  => 'Not Found',
                'status' => 404,
                'detail' => "No route matches {$request->method} {$request->path()}",
            ], 404);
        }
        return Response::view('errors.404', ['path' => $request->path()], 404);
    }
}