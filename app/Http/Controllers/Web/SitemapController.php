<?php
declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Cache;
use App\Core\Database;
use App\Core\Env;
use App\Core\Helpers;
use App\Core\Request;
use App\Core\Response;
use App\Http\Controllers\Controller;
use App\Repositories\PostRepository;
use App\Services\SettingService;
use App\Services\TaxonomyService;

/**
 * XML sitemaps (1.2.76, CR-20).
 *
 * /sitemap.xml is a sitemap index. It lists:
 *   /sitemap-content-1.xml, -2, …  published content of every type (and the home
 *                                   page in the first), PAGE_SIZE per file;
 *   /sitemap-terms.xml              term archives of every public taxonomy
 *                                   (core's and apps') that have published
 *                                   content, at their own addresses (1.3.1);
 *   /sitemap-authors.xml            author archives, when they are on.
 *
 * Before 1.2.76 it was one file capped at 2,000 entries, so a larger site
 * silently lost the rest, and it ran one query per post for its category.
 * Content files are read by id ranges (keyset, no OFFSET), each file looks up
 * its posts' primary categories in one query, and every file is cached for
 * CACHE_TTL seconds and rebuilt after any save.
 *
 * Addresses use APP_URL, not the request's Host header, so a request with a
 * forged Host can neither show nor cache foreign URLs.
 */
class SitemapController extends Controller
{
    public const PAGE_SIZE = 10000;
    public const CACHE_TTL = 600;

    public function index(Request $request): Response
    {
        if (!$this->enabled()) return Response::make('Sitemap disabled', 404);
        // Apps' sitemaps are asked for on every request (cheap) and keyed into
        // the cache, so switching an app on or off shows at once.
        $appSitemaps = $this->appSitemaps($this->origin());
        return $this->cached('index' . ($appSitemaps ? '.' . md5(implode('|', $appSitemaps)) : ''), function () use ($appSitemaps): string {
            $o = $this->origin();
            $files = [];
            foreach ($this->contentStarts() as $n => $_) $files[] = $o . '/sitemap-content-' . ($n + 1) . '.xml';
            $files[] = $o . '/sitemap-terms.xml';
            if ($this->authorsOn()) $files[] = $o . '/sitemap-authors.xml';
            $files = array_merge($files, $appSitemaps);
            $lastmod = $this->db()->selectOne(
                "SELECT MAX(updated_at) AS m FROM {posts} WHERE status = 'published' AND deleted_at IS NULL AND " . $this->typeSql()
            )['m'] ?? null;

            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
            foreach ($files as $loc) {
                $xml .= "  <sitemap>\n    <loc>" . htmlspecialchars($loc, ENT_XML1) . "</loc>\n";
                if ($lastmod && str_contains($loc, '/sitemap-content-')) {
                    $xml .= '    <lastmod>' . self::w3c((string) $lastmod) . "</lastmod>\n";
                }
                $xml .= "  </sitemap>\n";
            }
            return $xml . '</sitemapindex>';
        });
    }

    /**
     * Sitemaps apps add to the index (1.2.90, BH-054), through the
     * `sitemap.index` filter: a list of absolute URLs of this site. The second
     * argument is the site's origin (with the install's base path):
     *
     *     $this->addFilter('sitemap.index', fn(array $l, string $origin) => [...$l, $origin . '/tools/sitemap.xml'], 10, 2);
     *
     * Only http(s) URLs on this site's origin are kept (a sitemap index may not
     * point elsewhere), at most 100, without duplicates.
     *
     * @return string[]
     */
    private function appSitemaps(string $origin): array
    {
        try {
            $list = $this->app->make(\App\Core\HookRegistry::class)->applyFilters('sitemap.index', [], $origin);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($list) ? $list : [] as $url) {
            if (!is_string($url) || !str_starts_with($url, $origin . '/') || preg_match('/[\s<>"]/', $url)) continue;
            $out[$url] = $url;
            if (count($out) >= 100) break;
        }
        return array_values($out);
    }

    /** /sitemap-{name}.xml: content-N, terms, authors. */
    public function part(Request $request, string $name): Response
    {
        if (!$this->enabled()) return Response::make('Sitemap disabled', 404);
        if (preg_match('/^content-([1-9]\d{0,5})$/', $name, $m)) {
            $n = (int) $m[1];
            $starts = $this->contentStarts();
            if (!isset($starts[$n - 1])) return Response::make('Not found', 404);
            return $this->cached('content-' . $n, fn() => $this->contentFile($n, $starts));
        }
        if ($name === 'terms') {
            // Keyed by the registered taxonomies, so switching an app on or off
            // changes the file at once rather than after CACHE_TTL.
            $tax = $this->termTaxonomies();
            return $this->cached('terms.' . md5((string) json_encode($tax)), fn() => $this->termsFile($tax));
        }
        if ($name === 'authors' && $this->authorsOn()) return $this->cached('authors', fn() => $this->authorsFile());
        return Response::make('Not found', 404);
    }

    // ------------------------------------------------------------------

    /**
     * Only content with a public address (1.2.94): posts, pages and app
     * types that are public and have a URL prefix. Before 1.2.94 every
     * published row was listed, templates and non-public types included,
     * each at an address that answered 404.
     */
    private function typeSql(string $column = 'type'): string
    {
        $types = ['post', 'page'];
        try {
            $reg = $this->app->make(\App\Services\PostTypeRegistry::class);
            foreach ($reg->custom() as $slug => $_) if ($reg->hasUrls($slug)) $types[] = $slug;
        } catch (\Throwable) {}
        // Type keys are [a-z0-9_-] (PostTypeRegistry), so they can be quoted inline.
        $types = array_filter($types, fn($t) => (bool) preg_match('/^[a-z0-9_-]+$/', $t));
        return "{$column} IN ('" . implode("','", $types) . "')";
    }

    /**
     * The id each content file starts after: [0, id₁, id₂, …]. File n holds
     * the next PAGE_SIZE published items after starts[n-1]. One indexed step
     * per file, cached with the index.
     *
     * @return int[]
     */
    private function contentStarts(): array
    {
        $key = $this->cacheKey('starts-' . md5($this->typeSql()));
        $hit = $this->cache()->get($key);
        if (is_array($hit)) return $hit;
        $starts = [0];
        $after = 0;
        for ($i = 0; $i < 5000; $i++) {
            $row = $this->db()->selectOne(
                "SELECT id FROM {posts}
                  WHERE status = 'published' AND deleted_at IS NULL AND id > :a AND " . $this->typeSql() . "
                  ORDER BY id LIMIT 1 OFFSET " . (self::PAGE_SIZE - 1),
                ['a' => $after]
            );
            if (!$row) break;
            $after = (int) $row['id'];
            // Another file only if something follows this one's last item.
            $more = $this->db()->selectOne(
                "SELECT id FROM {posts} WHERE status = 'published' AND deleted_at IS NULL AND id > :a AND " . $this->typeSql() . " LIMIT 1",
                ['a' => $after]
            );
            if (!$more) break;
            $starts[] = $after;
        }
        $this->cache()->set($key, $starts, self::CACHE_TTL);
        return $starts;
    }

    private function contentFile(int $n, array $starts): string
    {
        $after = (int) $starts[$n - 1];
        $upTo = $starts[$n] ?? null;
        $sql = "SELECT id, slug, type, updated_at FROM {posts}
                 WHERE status = 'published' AND deleted_at IS NULL AND id > :a AND " . $this->typeSql();
        $params = ['a' => $after];
        if ($upTo !== null) { $sql .= ' AND id <= :b'; $params['b'] = (int) $upTo; }
        $rows = $this->db()->select($sql . ' ORDER BY id LIMIT ' . self::PAGE_SIZE, $params);

        $cats = Helpers::permalinkStructure() === 'category' ? $this->primaryCategories($rows) : [];
        $o = $this->origin();
        $xml = self::open();
        if ($n === 1) $xml .= self::url($o . '/', null, 'daily', '1.0');
        foreach ($rows as $p) {
            $cat = $p['type'] === 'post' ? ($cats[(int) $p['id']] ?? '') : '';
            $xml .= self::url($o . Helpers::postUrl($p, '', $cat), $p['updated_at'], 'weekly', '0.8');
        }
        return $xml . '</urlset>';
    }

    /**
     * Each post's first category slug, for all of $rows in one query. A post
     * with none is left out, and postUrl() looks it up (a post not re-saved
     * since 1.2.7).
     *
     * @return array<int,string>
     */
    private function primaryCategories(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) if ($r['type'] === 'post') $ids[] = (int) $r['id'];
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', $chunk);   // integers only
            foreach ($this->db()->select(
                "SELECT pt.post_id, t.slug
                   FROM {post_term} pt
                   JOIN {terms} t ON t.id = pt.term_id
                   JOIN {taxonomies} tax ON tax.id = t.taxonomy_id AND tax.slug = 'category'
                  WHERE pt.post_id IN ({$in})
                  ORDER BY pt.post_id, pt.term_order, pt.term_id"
            ) as $r) {
                $out[(int) $r['post_id']] ??= (string) $r['slug'];
            }
        }
        return $out;
    }

    /**
     * Taxonomies whose terms have public pages: core's category and tag and
     * every app taxonomy that is public with a URL prefix, slug => prefix.
     *
     * Before 1.3.1 the terms file listed category and tag only, so the terms
     * of an app's taxonomies (project categories, frameworks, event types…)
     * never reached the sitemap, and the address was always /{taxonomy}/{slug},
     * which is wrong for a taxonomy with its own prefix.
     *
     * @return array<string,string>
     */
    private function termTaxonomies(): array
    {
        $out = ['category' => 'category', 'tag' => 'tag'];
        try {
            $reg = $this->app->make(\App\Services\TaxonomyRegistry::class);
            foreach ($reg->all() as $slug => $t) {
                $slug = (string) $slug;
                if (!preg_match('/^[a-z][a-z0-9_-]{0,59}$/', $slug)) continue;
                $url = $reg->termUrl($slug, 'x');
                if ($url === '') { unset($out[$slug]); continue; }
                $out[$slug] = trim(substr($url, 0, -2), '/');
            }
        } catch (\Throwable) {
            // Core's two still have their pages.
        }
        ksort($out);
        return $out;
    }

    /**
     * One entry per term with at least one published item of a public type,
     * most-used first, with the date of its latest item.
     *
     * Counted here rather than read from terms.count, which also counts
     * drafts, scheduled and trashed items: a term holding only drafts was
     * listed, and its page was empty.
     *
     * @param array<string,string> $taxonomies slug => URL prefix
     */
    private function termsFile(array $taxonomies): string
    {
        $o = $this->origin();
        $xml = self::open();
        if ($taxonomies === []) return $xml . '</urlset>';
        // Keys passed termTaxonomies()' pattern, so they can be quoted inline.
        $in = "'" . implode("','", array_keys($taxonomies)) . "'";
        $rows = $this->db()->select(
            "SELECT t.slug, tax.slug AS taxonomy, MAX(p.updated_at) AS lastmod, COUNT(*) AS n
               FROM {terms} t
               JOIN {taxonomies} tax ON tax.id = t.taxonomy_id AND tax.slug IN ({$in})
               JOIN {post_term} pt ON pt.term_id = t.id
               JOIN {posts} p ON p.id = pt.post_id
                AND p.status = 'published' AND p.deleted_at IS NULL AND " . $this->typeSql('p.type') . "
              GROUP BY t.id, t.slug, tax.slug
              ORDER BY n DESC, t.id
              LIMIT " . self::PAGE_SIZE
        );
        foreach ($rows as $t) {
            $prefix = $taxonomies[(string) $t['taxonomy']] ?? '';
            if ($prefix === '') continue;
            $xml .= self::url($o . '/' . $prefix . '/' . rawurlencode((string) $t['slug']), $t['lastmod'] ?? null, 'weekly', '0.6');
        }
        return $xml . '</urlset>';
    }

    private function authorsFile(): string
    {
        $o = $this->origin();
        $xml = self::open();
        try {
            /** @var \App\Services\AuthorService $authors */
            $authors = $this->app->make(\App\Services\AuthorService::class);
            foreach ($authors->authors() as $u) {
                $path = $authors->url($u);
                if ($path !== '') $xml .= self::url($o . $path, null, 'weekly', '0.5');
            }
        } catch (\Throwable) {
            // An empty file beats an error.
        }
        return $xml . '</urlset>';
    }

    // ------------------------------------------------------------------

    private function cached(string $file, \Closure $build): Response
    {
        $key = $this->cacheKey($file);
        $xml = $this->cache()->get($key);
        if (!is_string($xml)) {
            $xml = $build();
            $this->cache()->set($key, $xml, self::CACHE_TTL);
        }
        return Response::make($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /** Per origin, and new after any post is saved (PostRepository's list generation). */
    private function cacheKey(string $file): string
    {
        $gen = $this->app->make(PostRepository::class)->listGeneration();
        return 'sitemap.' . $gen . '.' . md5($this->origin()) . '.' . $file;
    }

    /**
     * scheme://host[:port] plus the install's base path, from APP_URL. The
     * request's host is used only when APP_URL is missing or still points at
     * localhost while the site is served elsewhere.
     */
    private function origin(): string
    {
        $base = defined('BASEHIM_BASE') ? (string) BASEHIM_BASE : '';
        // 1.3.2: the verified canonical origin (with or without www, as
        // chosen on Permalinks), the same one the canonical tags name.
        if (\App\Services\CanonicalOrigin::verified()) {
            return \App\Services\CanonicalOrigin::forPublicUrls();
        }
        $app = trim((string) (Env::get('APP_URL', '') ?? ''));
        if (preg_match('#^(https?://[A-Za-z0-9.\-]+(?::\d+)?)#i', $app, $m)) {
            $host = strtolower((string) parse_url($m[1], PHP_URL_HOST));
            $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            $reqHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
            if (!$local || $reqHost === '' || in_array($reqHost, ['localhost', '127.0.0.1'], true)) {
                return rtrim($m[1], '/') . $base;
            }
        }
        $https = \App\Core\Request::serverIsSecure();
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) $host = 'localhost';
        return ($https ? 'https' : 'http') . '://' . $host . $base;
    }

    private function enabled(): bool
    {
        return (bool) $this->app->make(SettingService::class)->get('seo', 'generate_sitemap', true);
    }

    private function authorsOn(): bool
    {
        try {
            return $this->app->make(\App\Services\AuthorService::class)->archivesEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    private function db(): Database
    {
        return $this->app->make(Database::class);
    }

    private function cache(): Cache
    {
        return $this->app->make(Cache::class);
    }

    private static function open(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    }

    private static function url(string $loc, ?string $lastmod, string $freq, string $priority): string
    {
        $node = "  <url>\n    <loc>" . htmlspecialchars($loc, ENT_XML1) . "</loc>\n";
        if ($lastmod) $node .= '    <lastmod>' . self::w3c($lastmod) . "</lastmod>\n";
        return $node . "    <changefreq>{$freq}</changefreq>\n    <priority>{$priority}</priority>\n  </url>\n";
    }

    /** A stored UTC time as W3C datetime. */
    private static function w3c(string $utc): string
    {
        $t = strtotime($utc . ' UTC');
        return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : '';
    }
}
