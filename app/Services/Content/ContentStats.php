<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Core\Database;
use App\Http\Middleware\CheckCapability;
use App\Services\PostTypeRegistry;

/**
 * Every kind of content on the site, read one way (1.4.4, BH-DEC-15).
 *
 * Three kinds, each with a key:
 *   post            core's posts
 *   type:{slug}     a type an app registered with registerPostType() (rows in {posts})
 *   source:{id}     content an app keeps in its own tables (ContentSources)
 *
 * Pages are left out on purpose: they are the site's fixed pages, not what it
 * publishes, and the dashboard shows them on their own tile.
 *
 * Consumers (the dashboard cards, and apps through api()->contentSources())
 * ask here instead of querying {posts} for type 'post', which is what kept
 * app content out of every count before 1.4.4.
 */
class ContentStats
{
    public function __construct(
        private Database $db,
        private PostTypeRegistry $types,
        private ContentSources $sources
    ) {
    }

    /**
     * The kinds a user may see, posts first: $can answers "may this user…?"
     * for a capability (the dashboard passes WidgetContext::can(), which
     * honours per-user grants and denies). Null: every kind.
     *
     * @param array|callable|null $can a user row, a capability check, or null
     * @return list<array{key:string,origin:string,label:string,singular:string,icon:string,href:string,owner:string,all:bool}>
     *         all: whether the user sees everyone's items (false: only their own)
     */
    public function kinds(array|callable|null $can = null): array
    {
        $check = $can;
        $can = match (true) {
            $check === null => fn(string $cap): bool => true,
            is_array($check) && !is_callable($check) => fn(string $cap): bool => CheckCapability::userCan($check, $cap),
            default => fn(string $cap): bool => (bool) $check($cap),
        };
        $out = [];
        if ($can('edit_posts')) {
            $out[] = ['key' => 'post', 'origin' => 'core', 'label' => 'Posts', 'singular' => 'Post', 'icon' => 'document-text',
                      'href' => '/admin/posts', 'owner' => 'core', 'all' => $can('edit_others_posts')];
        }
        foreach ($this->types->custom() as $slug => $def) {
            if (!$can($this->types->capability($slug, 'edit'))) continue;
            $icon = (string) ($def['icon'] ?? '');
            $out[] = ['key' => 'type:' . $slug, 'origin' => 'type', 'label' => (string) ($def['label'] ?? ucfirst($slug)),
                      'singular' => (string) ($def['singular'] ?? $slug), 'icon' => preg_match('/^[a-z0-9-]{1,40}$/', $icon) ? $icon : 'document-text',
                      'href' => $this->types->adminUrl($slug), 'owner' => (string) ($def['app'] ?? ''), 'all' => $can($this->types->capability($slug, 'edit_others'))];
        }
        foreach ($this->sources->all() as $id => $s) {
            if (!$can($s['capability'])) continue;
            $out[] = ['key' => 'source:' . $id, 'origin' => 'source', 'label' => $s['label'], 'singular' => $s['singular'], 'icon' => $s['icon'],
                      'href' => $s['admin_url'], 'owner' => $s['owner'], 'all' => true];
        }
        return $out;
    }

    /**
     * Items by status, plus 'total' and 'recent' (created since $since).
     * $authorId limits posts and registered types to one author; app sources
     * have no core authors and always count everything.
     *
     * @return array<string,int>
     */
    public function counts(string $key, ?int $authorId = null, ?string $since = null): array
    {
        $out = ['total' => 0, 'recent' => 0];
        if (($type = $this->postType($key)) !== null) {
            $sql = 'SELECT status, COUNT(*) AS c, SUM(created_at >= :since) AS r FROM {posts} WHERE type = :t AND deleted_at IS NULL';
            $params = ['t' => $type, 'since' => $since ?? '9999-12-31 00:00:00'];
            if ($authorId !== null) { $sql .= ' AND author_id = :a'; $params['a'] = $authorId; }
            foreach ($this->db->select($sql . ' GROUP BY status', $params) as $r) {
                $out[(string) $r['status']] = (int) $r['c'];
                $out['total'] += (int) $r['c'];
                $out['recent'] += (int) $r['r'];
            }
            return $out;
        }
        $raw = $this->source($key, 'counts', [$since]);
        if (!is_array($raw)) return $out;
        $given = null;
        foreach ($raw as $k => $v) {
            if (!is_string($k) || !is_numeric($v)) continue;
            $n = max(0, (int) $v);
            if ($k === 'recent') { $out['recent'] = $n; continue; }
            if ($k === 'total') { $given = $n; continue; }
            if (!preg_match('/^[a-z][a-z_]{0,19}$/', $k)) continue;
            $out[$k] = $n;
            $out['total'] += $n;
        }
        if ($out['total'] === 0 && $given !== null) $out['total'] = $given;
        return $out;
    }

    /**
     * When items were published between $from and $to (UTC, $to excluded):
     * a list of [UTC time, how many]. Sources may answer with times, rows
     * with 'at' (and 'n'), or a day => count map.
     *
     * @return list<array{0:string,1:int}>
     */
    public function published(string $key, string $from, string $to, ?int $authorId = null): array
    {
        if (($type = $this->postType($key)) !== null) {
            $sql = "SELECT published_at FROM {posts} WHERE type = :t AND status = 'published' AND deleted_at IS NULL
                     AND published_at >= :from AND published_at < :to";
            $params = ['t' => $type, 'from' => $from, 'to' => $to];
            if ($authorId !== null) { $sql .= ' AND author_id = :a'; $params['a'] = $authorId; }
            return array_map(fn($r) => [(string) $r['published_at'], 1], $this->db->select($sql, $params));
        }
        $raw = $this->source($key, 'published', [$from, $to]);
        if (!is_array($raw)) return [];
        $out = [];
        foreach (array_slice($raw, 0, 100000, true) as $k => $v) {
            if (is_string($k) && is_numeric($v)) { $at = self::time($k); $n = (int) $v; }          // '2026-12-24' => 3
            elseif (is_array($v)) { $at = self::time((string) ($v['at'] ?? '')); $n = (int) ($v['n'] ?? 1); }
            else { $at = self::time((string) $v); $n = 1; }
            if ($at === null || $n <= 0 || $at < $from || $at >= $to) continue;
            $out[] = [$at, $n];
        }
        return $out;
    }

    /**
     * The newest items, newest first.
     *
     * @return list<array{id:int|string,title:string,status:string,time:string,edit_url:string,url:string,author:string}>
     */
    public function recent(string $key, int $limit, string $status = 'any', ?int $authorId = null): array
    {
        $limit = max(1, min(50, $limit));
        if ($status !== 'any' && !preg_match('/^[a-z][a-z_]{0,19}$/', $status)) $status = 'any';
        if (($type = $this->postType($key)) !== null) {
            $where = ['p.type = :t', 'p.deleted_at IS NULL'];
            $params = ['t' => $type];
            if ($authorId !== null) { $where[] = 'p.author_id = :uid'; $params['uid'] = $authorId; }
            if ($status !== 'any') { $where[] = 'p.status = :status'; $params['status'] = $status; }
            $rows = $this->db->select(
                'SELECT p.id, p.title, p.status, p.created_at, p.published_at, u.display_name AS author_name
                 FROM {posts} p LEFT JOIN {users} u ON u.id = p.author_id
                 WHERE ' . implode(' AND ', $where) . " ORDER BY p.created_at DESC LIMIT {$limit}",
                $params
            );
            $base = $type === 'post' ? '/admin/posts/' : $this->types->adminUrl($type) . '/';
            return array_map(fn($p) => [
                'id' => (int) $p['id'], 'title' => trim((string) $p['title']) !== '' ? (string) $p['title'] : '(no title)',
                'status' => (string) $p['status'], 'time' => (string) ($p['published_at'] ?: $p['created_at']),
                // The time the list is sorted by: when the item was made.
                'sort' => (string) $p['created_at'],
                'edit_url' => $base . (int) $p['id'] . '/edit', 'url' => '', 'author' => (string) ($p['author_name'] ?? ''),
            ], $rows);
        }
        $raw = $this->source($key, 'recent', [$limit, $status]);
        if (!is_array($raw)) return [];
        $out = [];
        foreach (array_slice(array_values($raw), 0, $limit) as $r) {
            if (!is_array($r)) continue;
            $time = self::time((string) ($r['time'] ?? ''));
            if ($time === null) continue;
            $st = (string) ($r['status'] ?? 'published');
            $st = preg_match('/^[a-z][a-z_]{0,19}$/', $st) ? $st : 'published';
            if ($status !== 'any' && $st !== $status) continue;
            $title = trim(mb_substr(strip_tags((string) ($r['title'] ?? '')), 0, 200));
            $edit = (string) ($r['edit_url'] ?? '');
            $url = (string) ($r['url'] ?? '');
            $out[] = [
                'id' => is_int($r['id'] ?? null) ? $r['id'] : mb_substr((string) ($r['id'] ?? ''), 0, 80),
                'title' => $title !== '' ? $title : '(no title)', 'status' => $st, 'time' => $time, 'sort' => $time,
                'edit_url' => preg_match('#^/admin(/[A-Za-z0-9._~/?=&%-]*)?$#', $edit) ? $edit : '',
                'url' => preg_match('#^(/|https?://)[^\s"<>]*$#', $url) ? $url : '',
                'author' => mb_substr(trim((string) ($r['author'] ?? '')), 0, 80),
            ];
        }
        usort($out, fn($a, $b) => strcmp($b['sort'], $a['sort']));
        return $out;
    }

    /**
     * Which app content a public address shows, for reports that count visits
     * by item. Only app sources are asked; posts are matched by core's routes.
     *
     * @return array{source:string,owner:string,label:string,singular:string,id:int|string,title:string,status:string,published_at:?string,url:string}|null
     */
    public function resolve(string $path): ?array
    {
        $path = '/' . ltrim((string) parse_url($path, PHP_URL_PATH), '/');
        foreach ($this->sources->all() as $id => $s) {
            if (!in_array('resolve', $s['has'], true)) continue;
            if ($s['prefix'] !== '' && !str_starts_with($path, $s['prefix'])) continue;
            $r = $this->sources->call($id, 'resolve', [$path]);
            if (!is_array($r) || !isset($r['id'])) continue;
            $title = trim(mb_substr(strip_tags((string) ($r['title'] ?? '')), 0, 200));
            return [
                'source' => $id, 'owner' => $s['owner'], 'label' => $s['label'], 'singular' => $s['singular'],
                'id' => is_int($r['id']) ? $r['id'] : mb_substr((string) $r['id'], 0, 80),
                'title' => $title !== '' ? $title : $path,
                'status' => preg_match('/^[a-z][a-z_]{0,19}$/', (string) ($r['status'] ?? '')) ? (string) $r['status'] : 'published',
                'published_at' => self::time((string) ($r['published_at'] ?? '')),
                'url' => $path,
            ];
        }
        return null;
    }

    /** 'post' and 'type:{slug}' read {posts}; anything else is a source key. */
    private function postType(string $key): ?string
    {
        if ($key === 'post') return 'post';
        if (str_starts_with($key, 'type:')) {
            $slug = substr($key, 5);
            return $this->types->has($slug) ? $slug : '__none__';
        }
        return null;
    }

    private function source(string $key, string $fn, array $args): mixed
    {
        if (!str_starts_with($key, 'source:')) return null;
        return $this->sources->call(substr($key, 7), $fn, $args);
    }

    /** A UTC 'Y-m-d H:i:s' from what a source returned, or null. */
    public static function time(string $s): ?string
    {
        $s = trim($s);
        if ($s === '' || !preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $s)) return null;
        $t = strtotime(strlen($s) === 10 ? $s . ' 00:00:00 UTC' : (preg_match('/(Z|[+-]\d{2}:?\d{2}|UTC)$/', $s) ? $s : $s . ' UTC'));
        return $t === false ? null : gmdate('Y-m-d H:i:s', $t);
    }
}
