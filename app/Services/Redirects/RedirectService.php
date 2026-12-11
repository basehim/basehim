<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use App\Core\Application;
use App\Core\Cache;
use App\Core\Database;
use App\Core\Helpers;
use App\Core\Request;
use App\Services\CanonicalOrigin;
use App\Services\SettingService;

/**
 * Redirect rules (1.4.0): the one service behind $this->api()->redirects().
 * Core has no screen for them: a redirect manager app (or any app) works
 * through that API. Every save runs the same checks, so a person, an
 * import, an app or an AI assistant can't create a loop, a chain, a rule
 * over a live page or a rule that matches everything.
 *
 * Matching (match()) is used by RedirectEngine only when a request would
 * otherwise be a 404, apart from the rare "forced" rule a person saved over
 * a live page on purpose.
 */
final class RedirectService
{
    public const STATUSES = [301, 302, 307, 308, 410, 451];
    public const MATCH_TYPES = ['exact', 'prefix', 'regex'];
    public const QUERY_MODES = ['ignore', 'exact', 'pass'];
    public const KINDS = ['manual', 'slug', 'structure', 'term', 'type', 'import', 'app'];

    /** Paths no rule may take: the admin, the APIs, the installer, ACME. */
    public const RESERVED = ['/admin', Request::AJAX_PATH, '/mcp', '/api', '/oauth', '/install.php',
                             '/storage', '/.well-known/acme-challenge', '/csp-report'];

    /** Settings group and its defaults. */
    public const GROUP = 'redirects';
    public const DEFAULTS = [
        'trailing_slash'  => 'remove',   // remove | ignore
        'lowercase'       => '1',
        'other_hosts'     => 'redirect', // redirect | allow
        'deleted_content' => '404',      // 404 | 410 | parent
        'server_rules'    => 'auto',     // auto | manual | off
        'allowed_hosts'   => '',         // extra hosts an absolute target may name, one per line
    ];

    private const CACHE_PATTERNS = 'redirects.patterns';
    private const CACHE_FORCED = 'redirects.forced';
    private const CACHE_HITS = 'redirects.hits';
    private const HIT_FLUSH_SECONDS = 60;
    private const MAX_HOPS = 10;

    public function __construct(private Database $db, private Cache $cache) {}

    public static function instance(): self
    {
        return Application::getInstance()->make(self::class);
    }

    // ── Settings ─────────────────────────────────────────────────────────────

    /** @return array<string,string> */
    public function settings(): array
    {
        $out = self::DEFAULTS;
        try {
            $s = Application::getInstance()->make(SettingService::class);
            foreach (self::DEFAULTS as $k => $v) {
                $out[$k] = (string) $s->get(self::GROUP, $k, $v);
            }
        } catch (\Throwable) {}
        return $out;
    }

    public function setting(string $key): string
    {
        return $this->settings()[$key] ?? (self::DEFAULTS[$key] ?? '');
    }

    /**
     * Change some of the settings (a redirect manager app's Options). Keys
     * not given keep their value; a value outside its choices is ignored.
     *
     * @return array<string,string> the settings now in force
     */
    public function saveSettings(array $in): array
    {
        $choices = ['trailing_slash' => ['remove', 'ignore'], 'lowercase' => ['0', '1'], 'other_hosts' => ['redirect', 'allow'],
                    'deleted_content' => ['404', '410', 'parent'], 'server_rules' => ['auto', 'manual', 'off']];
        $s = Application::getInstance()->make(SettingService::class);
        foreach ($choices as $k => $ok) {
            if (!array_key_exists($k, $in)) continue;
            $v = is_bool($in[$k]) ? ($in[$k] ? '1' : '0') : (string) $in[$k];
            if (in_array($v, $ok, true)) $s->set(self::GROUP, $k, $v);
        }
        if (array_key_exists('allowed_hosts', $in)) {
            $hosts = [];
            $raw = is_array($in['allowed_hosts']) ? implode("\n", $in['allowed_hosts']) : (string) $in['allowed_hosts'];
            foreach (preg_split('/[\s,]+/', strtolower($raw)) ?: [] as $h) {
                $h = trim($h);
                if ($h !== '' && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $h)) $hosts[] = $h;
            }
            $s->set(self::GROUP, 'allowed_hosts', implode("\n", array_unique($hosts)));
        }
        $this->changed();
        return $this->settings();
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    public function find(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM {redirects} WHERE id = :id', ['id' => $id]);
    }

    /**
     * @param array{kind?:string,status?:int|string,owner?:string,enabled?:int|string,search?:string} $filters
     * @return array{items:list<array>, total:int}
     */
    public function paginate(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        [$where, $params] = $this->filterSql($filters);
        $perPage = max(1, min(500, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        $total = (int) ($this->db->selectOne("SELECT COUNT(*) AS n FROM {redirects} {$where}", $params)['n'] ?? 0);
        $items = $this->db->select("SELECT * FROM {redirects} {$where} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}", $params);
        return ['items' => $items, 'total' => $total];
    }

    /** @return array{0:string,1:array} */
    private function filterSql(array $f): array
    {
        $w = [];
        $p = [];
        if (!empty($f['kind']) && in_array($f['kind'], self::KINDS, true)) { $w[] = 'source_kind = :kind'; $p['kind'] = $f['kind']; }
        if (!empty($f['status']) && in_array((int) $f['status'], self::STATUSES, true)) { $w[] = 'status = :status'; $p['status'] = (int) $f['status']; }
        if (isset($f['owner']) && $f['owner'] !== '') { $w[] = 'owner = :owner'; $p['owner'] = (string) $f['owner']; }
        if (isset($f['enabled']) && $f['enabled'] !== '') { $w[] = 'enabled = :en'; $p['en'] = (int) (bool) $f['enabled']; }
        if (!empty($f['search'])) { $w[] = '(source LIKE :q OR target LIKE :q2 OR note LIKE :q3)'; $q = '%' . addcslashes((string) $f['search'], '%_\\') . '%'; $p += ['q' => $q, 'q2' => $q, 'q3' => $q]; }
        return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
    }

    // ── Saving ───────────────────────────────────────────────────────────────

    /**
     * Create (no id) or change a rule. Same checks for every caller.
     *
     * $data: source, target, status (301), match_type (exact), query_mode
     * (pass), note, enabled (1), source_kind (manual), owner, expires_at,
     * force (save over live content).
     *
     * @return array{ok:bool, id:int, errors:list<string>, warnings:list<string>, rule:?array}
     */
    public function save(array $data, ?int $id = null, ?int $userId = null, bool $dryRun = false): array
    {
        $errors = [];
        $warnings = [];
        $existing = $id ? $this->find($id) : null;
        if ($id && !$existing) return $this->fail(['That redirect no longer exists.']);
        $data += $existing ?? [];

        $match = (string) ($data['match_type'] ?? 'exact');
        if (!in_array($match, self::MATCH_TYPES, true)) $errors[] = 'Match must be exact, prefix or regex.';
        $status = (int) ($data['status'] ?? 301);
        if (!in_array($status, self::STATUSES, true)) $errors[] = 'Status must be one of ' . implode(', ', self::STATUSES) . '.';
        $query = (string) ($data['query_mode'] ?? 'pass');
        if (!in_array($query, self::QUERY_MODES, true)) $query = 'pass';
        $kind = (string) ($data['source_kind'] ?? 'manual');
        if (!in_array($kind, self::KINDS, true)) $kind = 'manual';
        $owner = isset($data['owner']) && $data['owner'] !== '' ? substr((string) $data['owner'], 0, 80) : null;
        $force = !empty($data['force']) || !empty($data['forced']);

        $source = trim((string) ($data['source'] ?? ''));
        if ($match !== 'regex') $source = $this->cleanSource($source);
        if ($source === '' || ($match !== 'regex' && $source[0] !== '/')) {
            $errors[] = 'The source must be a path on this site, starting with /.';
        }
        if (strlen($source) > 2048) $errors[] = 'The source is too long.';

        if ($match === 'regex' && $source !== '') {
            $e = $this->regexProblem($source);
            if ($e !== null) $errors[] = $e;
        }
        if ($match === 'prefix') $source = rtrim($source, '*');
        if ($match === 'prefix' && $source !== '/' ) $source = rtrim($source, '/') . '/*';
        if ($match === 'prefix' && $source === '/*') $errors[] = 'A prefix rule for / would match every address.';

        if ($source !== '' && $match !== 'regex' && ($r = $this->reserved($source)) !== null) {
            $errors[] = "{$r} belongs to Basehim itself and can't be redirected.";
        }

        $target = trim((string) ($data['target'] ?? ''));
        if (in_array($status, [410, 451], true)) {
            $target = '';
        } else {
            $te = $this->targetProblem($target);
            if ($te !== null) $errors[] = $te;
        }

        if ($errors) return $this->fail($errors);

        $key = $this->sourceKey($source, $match, $query);
        $hash = sha1($key);

        // Duplicates: one row per normalized source; a second save edits it.
        $dupe = $this->db->selectOne('SELECT id FROM {redirects} WHERE source_hash = :h', ['h' => $hash]);
        if ($dupe && (int) $dupe['id'] !== (int) ($id ?? 0)) {
            if ($id) return $this->fail(['Another redirect already has this source (#' . $dupe['id'] . ').']);
            $id = (int) $dupe['id'];
            $existing = $this->find($id);
            $warnings[] = 'A redirect for this source already existed; it was updated.';
        }

        if ($target !== '' && $match === 'exact') {
            // Loop and chain: follow the target through the exact rules.
            $final = $this->finalTarget($target, $hash);
            if ($final === null) {
                return $this->fail(['This would make a loop: following the target comes back to ' . $source . '.']);
            }
            if ($final !== $target) {
                $warnings[] = "The target redirects again, so this rule points straight at {$final}.";
                $target = $final;
            }
            if (UrlNormalizer::key($this->targetPath($target)) === UrlNormalizer::key($source) && !$this->isExternal($target)) {
                return $this->fail(['The source and the target are the same address.']);
            }
        }

        // Live content: an exact rule never silently shadows a live page.
        $forced = 0;
        if ($match === 'exact' && $status !== 451 && ($live = $this->liveContent($source)) !== null) {
            if (!$force) {
                return $this->fail(["{$source} is a live page ({$live}). Change or remove it first, or save with \"Redirect anyway\"."]);
            }
            $forced = 1;
            $warnings[] = "{$source} is a live page ({$live}); this rule will answer for it.";
        }

        $now = gmdate('Y-m-d H:i:s');
        $row = [
            'source' => $source, 'source_hash' => $hash, 'match_type' => $match, 'query_mode' => $query,
            'target' => $target === '' ? null : $target, 'status' => $status, 'source_kind' => $kind,
            'owner' => $owner, 'enabled' => isset($data['enabled']) ? (int) (bool) $data['enabled'] : 1,
            'forced' => $forced, 'note' => substr(trim((string) ($data['note'] ?? '')), 0, 255),
            'expires_at' => !empty($data['expires_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $data['expires_at']) ?: time()) : null,
            'updated_at' => $now,
        ];
        if ($dryRun) {
            return ['ok' => true, 'id' => (int) ($id ?? 0), 'errors' => [], 'warnings' => $warnings, 'rule' => $row];
        }

        if ($id) {
            $this->db->update('redirects', $row, ['id' => $id]);
        } else {
            $row += ['created_at' => $now, 'created_by' => $userId, 'hits' => 0];
            $id = (int) $this->db->insert('redirects', $row);
        }

        // Rules that pointed at this source now point at its target: no chain.
        if ($target !== '' && $match === 'exact') {
            $repointed = $this->repointTo($source, $target, $id);
            if ($repointed > 0) $warnings[] = "{$repointed} other redirect(s) pointed at {$source} and now go straight to the new target.";
        }

        $this->changed();
        return ['ok' => true, 'id' => $id, 'errors' => [], 'warnings' => $warnings, 'rule' => $this->find($id)];
    }

    public function delete(int $id): bool
    {
        $n = $this->db->delete('redirects', ['id' => $id]);
        $this->changed();
        return $n > 0;
    }

    /** @param int[] $ids */
    public function setEnabled(array $ids, bool $enabled): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return 0;
        $n = $this->db->execute('UPDATE {redirects} SET enabled = ' . ($enabled ? 1 : 0) . ', updated_at = :t WHERE id IN (' . implode(',', $ids) . ')', ['t' => gmdate('Y-m-d H:i:s')]);
        $this->changed();
        return $n;
    }

    /** An app's rules, when it is uninstalled. */
    public function removeOwned(string $owner): int
    {
        $n = $this->db->execute('DELETE FROM {redirects} WHERE owner = :o', ['o' => $owner]);
        $this->changed();
        return $n;
    }

    /** Drop the cached pattern lists after any change. */
    public function changed(): void
    {
        $this->cache->delete(self::CACHE_PATTERNS);
        $this->cache->delete(self::CACHE_FORCED);
    }

    // ── Matching ─────────────────────────────────────────────────────────────

    /**
     * The rule for a path, if any: ['rule' => row, 'location' => ?string,
     * 'status' => int]. location is null for 410 and 451.
     */
    public function match(string $path, string $queryString = '', string $requestHost = ''): ?array
    {
        $key = UrlNormalizer::key($path);
        $now = gmdate('Y-m-d H:i:s');

        // 1. exact: one indexed lookup (two when the query is part of a rule)
        $hashes = [sha1('exact|' . $key)];
        $q = $this->normQuery($queryString);
        if ($q !== '') array_unshift($hashes, sha1('exact|' . $key . '?' . $q));
        foreach ($hashes as $h) {
            $row = $this->db->selectOne('SELECT * FROM {redirects} WHERE source_hash = :h AND enabled = 1', ['h' => $h]);
            if ($row && $this->usable($row, $now)) {
                return $this->answer($row, $path, $queryString, [], $requestHost);
            }
        }

        // 2. prefix and regex, from one cached list
        foreach ($this->patterns() as $row) {
            if (!$this->usable($row, $now)) continue;
            if ($row['match_type'] === 'prefix') {
                $p = UrlNormalizer::key(rtrim((string) $row['source'], '*'));
                if ($key === $p || str_starts_with($key, rtrim($p, '/') . '/')) {
                    $rest = ltrim(substr(UrlNormalizer::path($path), strlen(rtrim($p, '/'))), '/');
                    return $this->answer($row, $path, $queryString, [1 => $rest], $requestHost);
                }
            } else {
                $m = [];
                $ok = @preg_match($this->delimit((string) $row['source']), UrlNormalizer::path($path), $m);
                if ($ok === 1) return $this->answer($row, $path, $queryString, $m, $requestHost);
            }
        }
        return null;
    }

    /** A forced exact rule for this path (checked before routing). */
    public function matchForced(string $path, string $queryString = '', string $requestHost = ''): ?array
    {
        $forced = $this->cache->get(self::CACHE_FORCED);
        if (!is_array($forced)) {
            $forced = [];
            foreach ($this->db->select("SELECT source_hash FROM {redirects} WHERE forced = 1 AND enabled = 1 AND match_type = 'exact'") as $r) {
                $forced[$r['source_hash']] = true;
            }
            $this->cache->set(self::CACHE_FORCED, $forced, 3600);
        }
        if (!$forced) return null;
        $key = UrlNormalizer::key($path);
        $q = $this->normQuery($queryString);
        $h1 = sha1('exact|' . $key);
        $h2 = $q !== '' ? sha1('exact|' . $key . '?' . $q) : '';
        if (!isset($forced[$h1]) && ($h2 === '' || !isset($forced[$h2]))) return null;
        return $this->match($path, $queryString, $requestHost);
    }

    private function usable(array $row, string $now): bool
    {
        if (!empty($row['expires_at']) && (string) $row['expires_at'] < $now) return false;
        $owner = (string) ($row['owner'] ?? '');
        if ($owner !== '') {
            // An app's rules match only while the app is running.
            try {
                if (!Application::getInstance()->make(\App\Services\AppService::class)->isBooted($owner)) return false;
            } catch (\Throwable) {
                return false;
            }
        }
        return true;
    }

    /** @return list<array> enabled prefix and regex rules, longest prefix first */
    private function patterns(): array
    {
        $list = $this->cache->get(self::CACHE_PATTERNS);
        if (is_array($list)) return $list;
        $list = $this->db->select("SELECT * FROM {redirects} WHERE enabled = 1 AND match_type IN ('prefix','regex') ORDER BY match_type = 'regex', CHAR_LENGTH(source) DESC LIMIT 2000");
        $this->cache->set(self::CACHE_PATTERNS, $list, 3600);
        return $list;
    }

    /** Build the answer for a matched rule. */
    private function answer(array $row, string $path, string $queryString, array $captures, string $requestHost): ?array
    {
        $status = (int) $row['status'];
        $this->hit((int) $row['id']);
        if ($status === 410 || $status === 451 || empty($row['target'])) {
            return ['rule' => $row, 'location' => null, 'status' => $status];
        }
        $loc = $this->resolveTarget((string) $row['target'], $captures);
        if ($loc === null) return null;   // post:/term: target that no longer exists
        if (($row['query_mode'] ?? 'pass') === 'pass' && $queryString !== '') {
            $loc .= (str_contains($loc, '?') ? '&' : '?') . $queryString;
        }
        if (!$this->safeLocation($loc, $requestHost)) return null;
        return ['rule' => $row, 'location' => $loc, 'status' => $status];
    }

    /** A target as a URL: path (with install base), absolute URL, post:ID or term:ID. */
    public function resolveTarget(string $target, array $captures = []): ?string
    {
        if (preg_match('/^post:(\d+)$/', $target, $m)) {
            $p = $this->db->selectOne("SELECT id, type, slug, status FROM {posts} WHERE id = :id AND deleted_at IS NULL", ['id' => (int) $m[1]]);
            if (!$p || $p['status'] !== 'published') return null;
            $u = Helpers::postUrl($p);
            return $u === '' ? null : Helpers::link($u);
        }
        if (preg_match('/^term:(\d+)$/', $target, $m)) {
            $t = $this->db->selectOne('SELECT t.slug, x.slug AS taxonomy FROM {terms} t JOIN {taxonomies} x ON x.id = t.taxonomy_id WHERE t.id = :id', ['id' => (int) $m[1]]);
            if (!$t) return null;
            $u = Application::getInstance()->make(\App\Services\TaxonomyRegistry::class)->termUrl((string) $t['taxonomy'], (string) $t['slug']);
            return $u === '' ? null : Helpers::link($u);
        }
        // $1… captures, each path segment URL-encoded so a capture can't
        // change the host or add a query.
        $t = (string) preg_replace_callback('/\$(\d)/', static function ($m) use ($captures) {
            $v = (string) ($captures[(int) $m[1]] ?? '');
            return implode('/', array_map(static fn($s) => rawurlencode(rawurldecode($s)), explode('/', $v)));
        }, $target);
        if (isset($captures[1]) && !str_contains($target, '$') && $captures[1] !== '') {
            // A prefix rule without $1: the rest of the path is appended.
            $t = rtrim($t, '/') . '/' . implode('/', array_map(static fn($s) => rawurlencode(rawurldecode($s)), explode('/', (string) $captures[1])));
        }
        if (preg_match('#^https?://#i', $t)) return $t;
        return Helpers::link('/' . ltrim($t, '/'));
    }

    /** No open redirect: an absolute location must be this site or an allowed host. */
    private function safeLocation(string $loc, string $requestHost = ''): bool
    {
        if (!preg_match('#^https?://#i', $loc)) {
            return str_starts_with($loc, '/') && !str_starts_with($loc, '//');
        }
        $host = strtolower((string) parse_url($loc, PHP_URL_HOST));
        return $host !== '' && in_array($host, $this->allowedHosts($requestHost), true);
    }

    /** @return string[] */
    public function allowedHosts(string $requestHost = ''): array
    {
        $out = [];
        $c = CanonicalOrigin::configured();
        foreach ([$c['host'] ?? null, $requestHost] as $h) {
            $h = strtolower((string) $h);
            if ($h === '') continue;
            $out[] = $h;
            $out[] = str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h;
        }
        foreach (preg_split('/[\s,]+/', $this->setting('allowed_hosts')) ?: [] as $h) {
            $h = strtolower(trim($h));
            if ($h !== '') $out[] = $h;
        }
        return array_values(array_unique($out));
    }

    // ── Hits, counted in batches ─────────────────────────────────────────────

    public function hit(int $id): void
    {
        if ($id <= 0) return;
        try {
            $buf = $this->cache->get(self::CACHE_HITS);
            if (!is_array($buf)) $buf = ['since' => time(), 'n' => []];
            $buf['n'][$id] = ($buf['n'][$id] ?? 0) + 1;
            $buf['last'][$id] = gmdate('Y-m-d H:i:s');
            if (time() - (int) $buf['since'] >= self::HIT_FLUSH_SECONDS) {
                $this->cache->delete(self::CACHE_HITS);
                $this->writeHits($buf);
            } else {
                $this->cache->set(self::CACHE_HITS, $buf, 86400);
            }
        } catch (\Throwable) {}
    }

    /** Write buffered hit counts now (the scheduler, and tests). */
    public function flushHits(): void
    {
        $buf = $this->cache->get(self::CACHE_HITS);
        $this->cache->delete(self::CACHE_HITS);
        if (is_array($buf)) $this->writeHits($buf);
    }

    private function writeHits(array $buf): void
    {
        foreach ((array) ($buf['n'] ?? []) as $id => $n) {
            $this->db->execute('UPDATE {redirects} SET hits = hits + :n, last_hit_at = :t WHERE id = :id',
                ['n' => (int) $n, 't' => (string) ($buf['last'][$id] ?? gmdate('Y-m-d H:i:s')), 'id' => (int) $id]);
        }
    }

    // ── Checks ───────────────────────────────────────────────────────────────

    /** The source as stored: path only, normalized slashes, no host. */
    private function cleanSource(string $s): string
    {
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $s, $m)) $s = $m[1] ?? '/';
        $hash = strpos($s, '#');
        if ($hash !== false) $s = substr($s, 0, $hash);
        $q = '';
        $qp = strpos($s, '?');
        if ($qp !== false) { $q = substr($s, $qp); $s = substr($s, 0, $qp); }
        if ($s === '') return '';
        $s = UrlNormalizer::path($s, UrlNormalizer::SLASH_REMOVE, false);
        return $s . $q;
    }

    /** The key a rule's source_hash is made from. */
    public function sourceKey(string $source, string $match, string $queryMode): string
    {
        if ($match === 'regex') return 'regex|' . $source;
        if ($match === 'prefix') return 'prefix|' . UrlNormalizer::key(rtrim($source, '*'));
        $qp = strpos($source, '?');
        $q = $qp === false ? '' : $this->normQuery(substr($source, $qp + 1));
        return 'exact|' . UrlNormalizer::key($source) . ($queryMode === 'exact' && $q !== '' ? '?' . $q : '');
    }

    private function normQuery(string $qs): string
    {
        $qs = ltrim($qs, '?');
        if ($qs === '') return '';
        $parts = explode('&', $qs);
        sort($parts);
        return implode('&', array_filter($parts, 'strlen'));
    }

    private function reserved(string $source): ?string
    {
        $k = UrlNormalizer::key(rtrim($source, '*'));
        foreach (self::RESERVED as $r) {
            $r = strtolower($r);
            if ($k === $r || str_starts_with($k, rtrim($r, '/') . '/')) return $r;
        }
        return null;
    }

    private function delimit(string $re): string
    {
        return '@' . str_replace('@', '\@', $re) . '@u';
    }

    private function regexProblem(string $re): ?string
    {
        $prev = ini_get('pcre.backtrack_limit');
        @ini_set('pcre.backtrack_limit', '100000');
        $ok = @preg_match($this->delimit($re), '');
        if ($ok === false) {
            @ini_set('pcre.backtrack_limit', (string) $prev);
            return 'The pattern is not a valid regular expression.';
        }
        $all = true;
        foreach (['/', '/a', '/zq-probe/9x/y.html', '/index'] as $probe) {
            if (@preg_match($this->delimit($re), $probe) !== 1) { $all = false; break; }
        }
        @ini_set('pcre.backtrack_limit', (string) $prev);
        if ($all) return 'The pattern matches every address. Narrow it down, for example ^/old-blog/(.*)$.';
        if (!str_starts_with($re, '^')) return 'Start the pattern with ^ so it matches from the start of the path, for example ^/old/(.*)$.';
        return null;
    }

    private function targetProblem(string $t): ?string
    {
        if ($t === '') return 'A target is needed (or choose 410 Gone).';
        if (strlen($t) > 2048) return 'The target is too long.';
        if (preg_match('/[\x00-\x1f\x7f]/', $t)) return 'The target has characters that are not allowed.';
        if (preg_match('/^(post|term):\d+$/', $t)) {
            return $this->resolveTarget($t) === null ? 'The item named in the target is not published.' : null;
        }
        if (preg_match('#^https?://#i', $t)) {
            $host = strtolower((string) parse_url($t, PHP_URL_HOST));
            if ($host === '') return 'The target URL has no host.';
            if (!in_array($host, $this->allowedHosts(), true)) {
                return "{$host} is another site. Add it to \"Other sites redirects may go to\" first, so redirects can't be used to send visitors anywhere.";
            }
            return null;
        }
        if (!str_starts_with($t, '/') || str_starts_with($t, '//')) {
            return 'The target must be a path starting with /, a full URL, post:ID or term:ID.';
        }
        return null;
    }

    private function isExternal(string $t): bool
    {
        if (!preg_match('#^https?://#i', $t)) return false;
        $host = strtolower((string) parse_url($t, PHP_URL_HOST));
        $c = strtolower((string) (CanonicalOrigin::configured()['host'] ?? ''));
        if ($c === '') return true;
        $bare = str_starts_with($c, 'www.') ? substr($c, 4) : $c;
        return $host !== $bare && $host !== 'www.' . $bare;
    }

    private function targetPath(string $t): string
    {
        if (preg_match('#^https?://[^/]+(/[^?\#]*)?#i', $t, $m)) return $m[1] ?? '/';
        return $t;
    }

    /**
     * Follow a target through the exact rules to its final address.
     * Null when it comes back to $selfHash (a loop).
     */
    private function finalTarget(string $target, string $selfHash): ?string
    {
        $seen = [$selfHash => true];
        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            if ($this->isExternal($target) || preg_match('/^(post|term):/', $target)) return $target;
            $h = sha1('exact|' . UrlNormalizer::key($this->targetPath($target)));
            if (isset($seen[$h])) return null;
            $seen[$h] = true;
            $row = $this->db->selectOne('SELECT target, status FROM {redirects} WHERE source_hash = :h AND enabled = 1', ['h' => $h]);
            if (!$row || empty($row['target']) || !in_array((int) $row['status'], [301, 302, 307, 308], true)) return $target;
            $target = (string) $row['target'];
        }
        return $target;
    }

    /** Point exact rules whose target is $source at $target instead. */
    private function repointTo(string $source, string $target, int $exceptId): int
    {
        $key = UrlNormalizer::key($source);
        $n = 0;
        foreach ($this->db->select("SELECT id, target FROM {redirects} WHERE target IS NOT NULL AND id <> :id AND match_type = 'exact'", ['id' => $exceptId]) as $r) {
            if ($this->isExternal((string) $r['target']) || preg_match('/^(post|term):/', (string) $r['target'])) continue;
            if (UrlNormalizer::key($this->targetPath((string) $r['target'])) === $key) {
                $this->db->update('redirects', ['target' => $target, 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $r['id']]);
                $n++;
            }
        }
        return $n;
    }

    /**
     * What published content answers at $path today, in words, or null.
     * Covers posts, pages, app items, terms, the home page and the site's
     * fixed routes (search, feed, an app's own pages).
     */
    public function liveContent(string $path): ?string
    {
        $key = UrlNormalizer::key($path);
        if ($key === '/') return 'the home page';
        try {
            $router = Application::getInstance()->make(\App\Core\Router::class);
            $route = $router->routeFor($key);
            if ($route !== null && !$router->isContentRoute($route)) {
                return ($route['owner'] ?? null) !== null ? 'a page of the ' . $route['owner'] . ' app' : 'a page Basehim serves';
            }
        } catch (\Throwable) {}

        $segs = explode('/', trim($key, '/'));
        $slug = rawurldecode((string) end($segs));
        if ($slug === '') return null;
        foreach ($this->db->select("SELECT id, type, slug, title, status FROM {posts} WHERE slug = :s AND status = 'published' AND deleted_at IS NULL LIMIT 20", ['s' => $slug]) as $p) {
            $u = Helpers::postUrl($p);
            if ($u !== '' && UrlNormalizer::key($u) === $key) return ucfirst((string) $p['type']) . ' "' . $p['title'] . '"';
        }
        try {
            $reg = Application::getInstance()->make(\App\Services\TaxonomyRegistry::class);
            foreach ($this->db->select('SELECT t.name, t.slug, x.slug AS taxonomy FROM {terms} t JOIN {taxonomies} x ON x.id = t.taxonomy_id WHERE t.slug = :s LIMIT 20', ['s' => $slug]) as $t) {
                $u = $reg->termUrl((string) $t['taxonomy'], (string) $t['slug']);
                if ($u !== '' && UrlNormalizer::key($u) === $key) return 'the ' . $t['taxonomy'] . ' "' . $t['name'] . '"';
            }
        } catch (\Throwable) {}
        return null;
    }

    private function fail(array $errors): array
    {
        return ['ok' => false, 'id' => 0, 'errors' => $errors, 'warnings' => [], 'rule' => null];
    }
}
