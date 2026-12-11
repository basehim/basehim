<?php

declare(strict_types=1);

namespace App\Core\Api;

use App\Services\Redirects\RedirectEngine;
use App\Services\Redirects\RedirectService;
use App\Services\Redirects\UrlHistory;
use App\Services\Redirects\UrlNormalizer;

/**
 * RedirectsApi (1.4.0) — `$this->api()->redirects()`.
 *
 *     $r = $this->api()->redirects();
 *     $r->add('/old-shop/*', '/products', ['match' => 'prefix', 'note' => 'Shop moved']);
 *     $r->forObject('post', 123, '/legacy/123');   // follows the post forever
 *     $r->gone('/discontinued-item');               // 410
 *     $r->removeOwned();                            // in onUninstall (core also does it)
 *     $url = $r->canonical('/Projects/?utm=x');     // "https://www.example.com/projects?utm=x"
 *
 * Rules an app adds carry owner = its slug: they match only while the app
 * is running, and a redirect manager app can show them and switch them off.
 * An app can change or delete only its own rules. Every save runs the same
 * checks (no loops, no chains, never over a live page). Permissions:
 * redirects.read, redirects.write.
 *
 * Managing the whole site (permission redirects.manage, 1.4.0). Core has no
 * redirect screen of its own; an app that is one (a redirect manager) looks
 * after every rule, the old addresses core records and the settings:
 *
 *     $r->save(['source' => '/old', 'target' => '/new'], $id = null);  // any rule
 *     $r->remove($id);  $r->enable([$id, …], false);
 *     $r->oldAddresses($page, $perPage, $search);  $r->oldAddress($id);  $r->forgetOldAddress($id);
 *     $r->settings();  $r->saveSettings(['trailing_slash' => 'ignore']);
 *     $r->server();  $r->reapplyServerRules();  $r->moveStrandedRules();
 *
 * Rules saved this way belong to the site (owner null) unless 'owner' is
 * this app's slug, so they keep working when the manager app is removed.
 */
class RedirectsApi extends Resource
{
    private function service(): RedirectService
    {
        return $this->make(RedirectService::class);
    }

    /**
     * Add a rule. $o: status (301), match (exact|prefix|regex), query
     * (pass|ignore|exact), note, expires_at, enabled.
     *
     * @return array{ok:bool, id:int, errors:list<string>, warnings:list<string>}
     */
    public function add(string $source, string $target, array $o = []): array
    {
        $fail = ['ok' => false, 'id' => 0, 'errors' => ['Not permitted, or the call failed; see the app log.'], 'warnings' => []];
        return (array) $this->attempt(function () use ($source, $target, $o) {
            $r = $this->service()->save([
                'source' => $source, 'target' => $target,
                'status' => (int) ($o['status'] ?? 301), 'match_type' => (string) ($o['match'] ?? $o['match_type'] ?? 'exact'),
                'query_mode' => (string) ($o['query'] ?? $o['query_mode'] ?? 'pass'), 'note' => (string) ($o['note'] ?? ''),
                'expires_at' => $o['expires_at'] ?? null, 'enabled' => $o['enabled'] ?? true,
                'source_kind' => 'app', 'owner' => $this->slug,
            ], $this->ownedId($source, (string) ($o['match'] ?? $o['match_type'] ?? 'exact')));
            if ($r['ok']) $this->log("Redirect #{$r['id']}: {$source} -> {$target}");
            unset($r['rule']);
            return $r;
        }, $fail, 'add');
    }

    /** A 410 Gone (or 451 with ['status' => 451]) for an address. */
    public function gone(string $source, array $o = []): array
    {
        return $this->add($source, '', ['status' => (int) ($o['status'] ?? 410)] + $o);
    }

    /** Change one of this app's rules. */
    public function update(int $id, array $data): array
    {
        return (array) $this->attempt(function () use ($id, $data) {
            $row = $this->service()->find($id);
            if (!$row || ($row['owner'] ?? null) !== $this->slug) return ['ok' => false, 'id' => 0, 'errors' => ['Not this app\'s redirect.'], 'warnings' => []];
            unset($data['owner'], $data['source_kind'], $data['force'], $data['forced']);
            $r = $this->service()->save($data, $id);
            unset($r['rule']);
            return $r;
        }, ['ok' => false, 'id' => 0, 'errors' => ['Not permitted.'], 'warnings' => []], 'update');
    }

    /** Delete one of this app's rules. */
    public function delete(int $id): bool
    {
        return (bool) $this->attempt(function () use ($id) {
            $row = $this->service()->find($id);
            if (!$row || ($row['owner'] ?? null) !== $this->slug) return false;
            return $this->service()->delete($id);
        }, false, 'delete');
    }

    /** Remove every rule this app added. */
    public function removeOwned(): int
    {
        return (int) $this->attempt(fn() => $this->service()->removeOwned($this->slug), 0, 'removeOwned');
    }

    /**
     * Remember that $oldPath was the address of an item: it then answers one
     * 301 to wherever the item lives, through every later rename. For an
     * importer bringing a site's old addresses. $type: post or term.
     */
    public function forObject(string $type, int $id, string $oldPath): bool
    {
        return (bool) $this->attempt(function () use ($type, $id, $oldPath) {
            if (!in_array($type, ['post', 'term'], true) || $id <= 0) return false;
            $this->make(UrlHistory::class)->record($oldPath, $type, $id, 'import');
            return true;
        }, false, 'forObject');
    }

    public function find(int $id): ?array
    {
        return $this->attempt(fn() => $this->service()->find($id), null, 'find');
    }

    /** This app's rules (or every rule with $mine = false). */
    public function all(bool $mine = true, int $limit = 500): array
    {
        return (array) $this->attempt(fn() => $this->service()->paginate($mine ? ['owner' => $this->slug] : [], 1, $limit)['items'], [], 'all');
    }

    public function paginate(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        return (array) $this->attempt(fn() => $this->service()->paginate($filters, $page, $perPage), ['items' => [], 'total' => 0], 'paginate');
    }

    /** Every old address an item had. */
    public function history(string $type, int $id): array
    {
        return (array) $this->attempt(fn() => $this->make(UrlHistory::class)->forObject($type, $id), [], 'history');
    }

    /**
     * The canonical absolute URL for a path on this site: the site address,
     * the normalized path (no trailing slash, // or /index.php), the query
     * kept.
     */
    public function canonical(string $pathOrUrl): string
    {
        $p = $pathOrUrl;
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $p, $m)) $p = $m[1] ?? '/';
        $q = '';
        $qp = strpos($p, '?');
        if ($qp !== false) { $q = substr($p, $qp); $p = substr($p, 0, $qp); }
        $path = UrlNormalizer::path($p, UrlNormalizer::SLASH_REMOVE, true);
        return rtrim(\App\Services\CanonicalOrigin::forPublicUrls(), '/') . ($path === '/' ? '/' : $path) . $q;
    }

    /** Which layer answers a URL and every hop (nothing is fetched). */
    public function test(string $url): array
    {
        return (array) $this->attempt(fn() => $this->make(RedirectEngine::class)->test($url), ['hops' => [], 'final' => $url, 'loop' => false], 'test');
    }

    /** The id of this app's existing rule for a source, so add() edits it. */
    private function ownedId(string $source, string $match): ?int
    {
        $svc = $this->service();
        $key = $svc->sourceKey($match === 'prefix' ? rtrim(rtrim($source, '*'), '/') . '/*' : $source, $match, 'pass');
        $row = $this->make(\App\Core\Database::class)->selectOne('SELECT id, owner FROM {redirects} WHERE source_hash = :h', ['h' => sha1($key)]);
        if (!$row) return null;
        // Someone else's rule for the same source: refuse rather than take it over.
        if (($row['owner'] ?? null) !== $this->slug) throw new \RuntimeException('Another rule already redirects ' . $source . '.');
        return (int) $row['id'];
    }

    // ── Managing every rule (redirects.manage) ───────────────────────────────

    /**
     * Create (no id) or change any rule on the site. $data as for
     * RedirectService::save(): source, target, status, match_type,
     * query_mode, note, enabled, expires_at, force (over a live page),
     * source_kind (manual, import…). The rule is the site's unless owner is
     * this app's slug. $userId: who made it, for the record.
     *
     * @return array{ok:bool, id:int, errors:list<string>, warnings:list<string>, rule:?array}
     */
    public function save(array $data, ?int $id = null, ?int $userId = null, bool $dryRun = false): array
    {
        $fail = ['ok' => false, 'id' => 0, 'errors' => ['Not permitted, or the call failed; see the app log.'], 'warnings' => [], 'rule' => null];
        return (array) $this->attempt(function () use ($data, $id, $userId, $dryRun) {
            $owner = $data['owner'] ?? null;
            $data['owner'] = ($owner === $this->slug) ? $this->slug : null;
            if ($id !== null) {
                $row = $this->service()->find($id);
                if (!$row) return ['ok' => false, 'id' => 0, 'errors' => ['No redirect #' . $id . '.'], 'warnings' => [], 'rule' => null];
                // Changing another app's rule keeps it that app's.
                if (!array_key_exists('owner', $data) || $owner === null) $data['owner'] = $row['owner'];
                unset($data['source_kind']);
            }
            if (!in_array((string) ($data['source_kind'] ?? 'manual'), \App\Services\Redirects\RedirectService::KINDS, true)) $data['source_kind'] = 'manual';
            $r = $this->service()->save($data, $id, $userId, $dryRun);
            if ($r['ok'] && !$dryRun) $this->log(($id ? "Redirect #{$r['id']} changed" : "Redirect #{$r['id']} added") . ': ' . (string) ($data['source'] ?? ''));
            return $r;
        }, $fail, 'save');
    }

    /** Delete any rule. */
    public function remove(int $id): bool
    {
        return (bool) $this->attempt(function () use ($id) {
            $ok = $this->service()->delete($id);
            if ($ok) $this->log("Redirect #{$id} deleted");
            return $ok;
        }, false, 'remove');
    }

    /** Switch rules on or off; returns how many changed. */
    public function enable(array $ids, bool $on = true): int
    {
        return (int) $this->attempt(fn() => $this->service()->setEnabled(array_values(array_filter(array_map('intval', $ids))), $on), 0, 'enable');
    }

    /**
     * The old addresses core records by itself (renamed, moved or trashed
     * items), newest first. Each row: id, path, object_type (post|term),
     * object_id, reason, hits, created_at, last_hit_at, the item's title
     * or name, and current_url (where it is now; '' when unpublished).
     *
     * @return array{items:list<array>, total:int}
     */
    public function oldAddresses(int $page = 1, int $perPage = 50, string $search = ''): array
    {
        return (array) $this->attempt(function () use ($page, $perPage, $search) {
            $h = $this->make(UrlHistory::class);
            $r = $h->paginate($page, $perPage, $search);
            foreach ($r['items'] as &$row) $row['current_url'] = $h->currentUrl($row);
            return $r;
        }, ['items' => [], 'total' => 0], 'oldAddresses');
    }

    public function oldAddress(int $id): ?array
    {
        return $this->attempt(fn() => $this->make(UrlHistory::class)->find($id), null, 'oldAddress');
    }

    /** Forget an old address: it answers 404 again. */
    public function forgetOldAddress(int $id): bool
    {
        return (bool) $this->attempt(function () use ($id) {
            $h = $this->make(UrlHistory::class);
            $row = $h->find($id);
            return $row !== null && $h->remove((string) $row['path_hash']);
        }, false, 'forgetOldAddress');
    }

    /**
     * How the redirect system behaves: trailing_slash (remove|ignore),
     * lowercase (1|0), other_hosts (redirect|allow), deleted_content
     * (404|410|parent), server_rules (auto|manual|off), allowed_hosts (one
     * per line). Core's defaults until an app changes them.
     *
     * @return array<string,string>
     */
    public function settings(): array
    {
        return (array) $this->attempt(fn() => $this->service()->settings(), \App\Services\Redirects\RedirectService::DEFAULTS, 'settings');
    }

    /** Change some of settings(); returns them as they now are. */
    public function saveSettings(array $values): array
    {
        return (array) $this->attempt(function () use ($values) {
            $now = $this->service()->saveSettings($values);
            $this->log('Redirect settings changed: ' . implode(', ', array_keys(array_intersect_key($values, $now))));
            return $now;
        }, $this->settings(), 'saveSettings');
    }

    /**
     * The server side: the site address chosen in Settings → Permalinks,
     * the .htaccess state and Basehim's block for it, whether it still
     * matches (drift), the same rules for nginx, and redirect lines in
     * .htaccess the server never reaches (below the front controller).
     *
     * @return array{canonical_host:string, force_https:bool, server_rules:string, htaccess:array, block:string, drift:array, last_drift:?array, nginx:string, stranded:list<array{line:int,text:string}>}
     */
    public function server(): array
    {
        return (array) $this->attempt(function () {
            $s = $this->make(\App\Services\SettingService::class);
            $ht = $this->make(\App\Services\HtaccessService::class);
            $host = (string) $s->get('permalinks', 'canonical_host', 'none');
            $https = (bool) $s->get('permalinks', 'force_https', false);
            $raw = $s->get(\App\Services\Redirects\RedirectService::GROUP, 'last_drift', null);
            return [
                'canonical_host' => $host, 'force_https' => $https,
                'server_rules' => $this->service()->setting('server_rules'),
                'htaccess' => $ht->status(), 'block' => $ht->buildBlock($host, $https),
                'drift' => $ht->drift($host, $https),
                'last_drift' => is_string($raw) ? (json_decode($raw, true) ?: null) : (is_array($raw) ? $raw : null),
                'nginx' => $ht->nginxRules($host, $https),
                'stranded' => $ht->strandedRules(),
            ];
        }, [], 'server');
    }

    /** Write Basehim's block into .htaccess again (backup kept, site checked after). */
    public function reapplyServerRules(): array
    {
        return (array) $this->attempt(function () {
            $s = $this->make(\App\Services\SettingService::class);
            $r = $this->make(\App\Services\HtaccessService::class)->apply(
                (string) $s->get('permalinks', 'canonical_host', 'none'), (bool) $s->get('permalinks', 'force_https', false), $this->verifyUrl());
            $this->log('.htaccess redirect rules re-applied: ' . $r['message'], [], $r['ok'] ? 'info' : 'warning');
            return $r;
        }, ['ok' => false, 'message' => 'Not permitted.'], 'reapplyServerRules');
    }

    /** Move redirect lines the server never reaches above the front controller. */
    public function moveStrandedRules(): array
    {
        return (array) $this->attempt(function () {
            $r = $this->make(\App\Services\HtaccessService::class)->moveToEarly($this->verifyUrl());
            $this->log('Moved stranded .htaccess rules: ' . $r['message'], [], $r['ok'] ? 'info' : 'warning');
            return $r;
        }, ['ok' => false, 'message' => 'Not permitted.'], 'moveStrandedRules');
    }

    private function verifyUrl(): ?string
    {
        $scheme = \App\Core\Request::serverIsSecure() ? 'https' : 'http';
        $u = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . (defined('BASEHIM_BASE') ? BASEHIM_BASE : '') . '/';
        return filter_var($u, FILTER_VALIDATE_URL) ? $u : null;
    }
}
