<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use App\Core\Application;
use App\Core\Database;
use App\Core\Helpers;
use App\Core\HookRegistry;
use App\Services\TaxonomyRegistry;

/**
 * Old addresses (1.4.0). Core records the address a published item had
 * whenever it changes, and when it goes to the trash; a request for an old
 * address then gets one 301 to wherever the item lives now, or the site's
 * choice for removed content (404, 410 Gone, or its archive).
 *
 * Rows store the object, not the new path: the current address is worked
 * out when the old one is asked for, so renames never chain.
 *
 * Only published content creates history. A draft's slug can change freely
 * and its old slug never leaks.
 */
final class UrlHistory
{
    /** post id => its address before the save in progress */
    private array $before = [];

    public function __construct(private Database $db) {}

    /** Listen for the content changes that move an address. */
    public function register(HookRegistry $hooks): void
    {
        $hooks->addFilter('post.before_update', function ($data, $existing = null) {
            try {
                if (is_array($existing) && ($existing['status'] ?? '') === 'published' && empty($existing['deleted_at'])) {
                    $this->before[(int) $existing['id']] = Helpers::postUrl($existing);
                }
            } catch (\Throwable) {}
            return $data;
        }, 1, 2);

        $hooks->addAction('post.updated', function ($post, $existing = null) {
            $id = (int) ($post['id'] ?? 0);
            $old = $this->before[$id] ?? null;
            unset($this->before[$id]);
            if ($old === null || $old === '') return;
            try {
                $new = ($post['status'] ?? '') === 'published' ? Helpers::postUrl($post) : '';
                if ($new === '' || UrlNormalizer::key($new) !== UrlNormalizer::key($old)) {
                    $reason = ($existing['type'] ?? '') !== ($post['type'] ?? '') ? 'type' : 'slug';
                    $this->record($old, 'post', $id, $reason);
                }
            } catch (\Throwable) {}
        }, 5, 2);

        // Trashed: its address is remembered so the site's choice for
        // removed content (404, 410 or its archive) can answer it.
        $hooks->addAction('post.deleted', function ($existing) {
            try {
                if (is_array($existing) && ($existing['status'] ?? '') === 'published') {
                    $u = Helpers::postUrl($existing);
                    if ($u !== '') $this->record($u, 'post', (int) $existing['id'], 'trash');
                }
            } catch (\Throwable) {}
        }, 5, 1);

        $hooks->addAction('term.updated', function ($term, $existing = null) {
            try {
                if (!is_array($term) || !is_array($existing)) return;
                if ((string) $term['slug'] === (string) $existing['slug']) return;
                $tax = $this->taxonomyOf((int) $term['taxonomy_id']);
                if ($tax === '') return;
                $old = Application::getInstance()->make(TaxonomyRegistry::class)->termUrl($tax, (string) $existing['slug']);
                if ($old !== '') $this->record($old, 'term', (int) $term['id'], 'slug');
            } catch (\Throwable) {}
        }, 5, 2);
    }

    /** Remember that $path was the address of an object. */
    public function record(string $path, string $objectType, int $objectId, string $reason = 'slug'): void
    {
        $key = UrlNormalizer::key($path);
        if ($key === '/' || $objectId <= 0) return;
        $this->db->execute(
            'INSERT INTO {url_history} (path_hash, path, object_type, object_id, reason, created_at)
             VALUES (:h, :p, :t, :id, :r, :c)
             ON DUPLICATE KEY UPDATE object_type = VALUES(object_type), object_id = VALUES(object_id), reason = VALUES(reason), created_at = VALUES(created_at)',
            ['h' => sha1($key), 'p' => substr($key, 0, 2048), 't' => $objectType, 'id' => $objectId, 'r' => $reason, 'c' => gmdate('Y-m-d H:i:s')]
        );
        try {
            Application::getInstance()->make(HookRegistry::class)->doAction('url.changed', $key, $objectType, $objectId, $reason);
        } catch (\Throwable) {}
    }

    /**
     * What an old address answers now:
     *   ['status' => 301, 'location' => '/new'] — the item lives elsewhere
     *   ['status' => 410, 'location' => null]   — removed, and the site says Gone
     *   ['status' => 301, 'location' => '/category/x'] — removed, site says "its archive"
     *   null — nothing known, or the item is at this very address (a 404 for
     *   another reason), or removed with the default 404.
     */
    public function resolve(string $path, string $deletedContent = '404'): ?array
    {
        $key = UrlNormalizer::key($path);
        $row = $this->db->selectOne('SELECT * FROM {url_history} WHERE path_hash = :h', ['h' => sha1($key)]);
        if (!$row) return null;

        $loc = null;
        $gone = false;
        $parent = null;
        if ($row['object_type'] === 'post') {
            $p = $this->db->selectOne('SELECT id, type, slug, status, parent_id, deleted_at FROM {posts} WHERE id = :id', ['id' => (int) $row['object_id']]);
            if ($p && $p['status'] === 'published' && empty($p['deleted_at'])) {
                $u = Helpers::postUrl($p);
                if ($u !== '') $loc = $u;
            } elseif (!$p || !empty($p['deleted_at'])) {
                $gone = true;
                if ($p) $parent = $this->archiveOf($p);
            }
            // An unpublished item (draft, private, scheduled): nothing, a 404.
        } elseif ($row['object_type'] === 'term') {
            $t = $this->db->selectOne('SELECT t.slug, t.taxonomy_id FROM {terms} t WHERE t.id = :id', ['id' => (int) $row['object_id']]);
            if ($t) {
                $tax = $this->taxonomyOf((int) $t['taxonomy_id']);
                $u = $tax !== '' ? Application::getInstance()->make(TaxonomyRegistry::class)->termUrl($tax, (string) $t['slug']) : '';
                if ($u !== '') $loc = $u;
            } else {
                $gone = true;
            }
        }

        if ($loc !== null) {
            if (UrlNormalizer::key($loc) === $key) return null;   // it lives here; this 404 is something else
            $this->hit((string) $row['path_hash']);
            return ['status' => 301, 'location' => Helpers::link($loc), 'row' => $row];
        }
        if ($gone) {
            if ($deletedContent === '410') {
                $this->hit((string) $row['path_hash']);
                return ['status' => 410, 'location' => null, 'row' => $row];
            }
            if ($deletedContent === 'parent' && $parent !== null) {
                $this->hit((string) $row['path_hash']);
                return ['status' => 301, 'location' => Helpers::link($parent), 'row' => $row];
            }
        }
        return null;
    }

    /** Every old address an object had, newest first. */
    public function forObject(string $type, int $id): array
    {
        return $this->db->select('SELECT * FROM {url_history} WHERE object_type = :t AND object_id = :id ORDER BY created_at DESC', ['t' => $type, 'id' => $id]);
    }

    /** @return array{items:list<array>, total:int} */
    public function paginate(int $page = 1, int $perPage = 50, string $search = ''): array
    {
        $where = '';
        $p = [];
        if ($search !== '') { $where = 'WHERE h.path LIKE :q'; $p['q'] = '%' . addcslashes($search, '%_\\') . '%'; }
        $total = (int) ($this->db->selectOne("SELECT COUNT(*) AS n FROM {url_history} h {$where}", $p)['n'] ?? 0);
        $perPage = max(1, min(500, $perPage));
        $off = (max(1, $page) - 1) * $perPage;
        $items = $this->db->select(
            "SELECT h.*, p.title AS post_title, p.type AS post_type, p.status AS post_status, p.deleted_at AS post_deleted, t.name AS term_name
               FROM {url_history} h
               LEFT JOIN {posts} p ON h.object_type = 'post' AND p.id = h.object_id
               LEFT JOIN {terms} t ON h.object_type = 'term' AND t.id = h.object_id
             {$where} ORDER BY h.created_at DESC LIMIT {$perPage} OFFSET {$off}", $p);
        return ['items' => $items, 'total' => $total];
    }

    public function find(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM {url_history} WHERE id = :id', ['id' => $id]);
    }

    public function remove(string $pathHash): bool
    {
        return $this->db->delete('url_history', ['path_hash' => $pathHash]) > 0;
    }

    /** Where an item's address is now, for the History tab. */
    public function currentUrl(array $row): string
    {
        try {
            if ($row['object_type'] === 'post') {
                $p = $this->db->selectOne('SELECT id, type, slug, status FROM {posts} WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $row['object_id']]);
                return $p && $p['status'] === 'published' ? Helpers::postUrl($p) : '';
            }
            if ($row['object_type'] === 'term') {
                $t = $this->db->selectOne('SELECT slug, taxonomy_id FROM {terms} WHERE id = :id', ['id' => (int) $row['object_id']]);
                $tax = $t ? $this->taxonomyOf((int) $t['taxonomy_id']) : '';
                return $tax !== '' ? Application::getInstance()->make(TaxonomyRegistry::class)->termUrl($tax, (string) $t['slug']) : '';
            }
        } catch (\Throwable) {}
        return '';
    }

    private function hit(string $hash): void
    {
        try {
            $this->db->execute('UPDATE {url_history} SET hits = hits + 1, last_hit_at = :t WHERE path_hash = :h', ['t' => gmdate('Y-m-d H:i:s'), 'h' => $hash]);
        } catch (\Throwable) {}
    }

    private function taxonomyOf(int $taxonomyId): string
    {
        static $map = [];
        if (!isset($map[$taxonomyId])) {
            $r = $this->db->selectOne('SELECT slug FROM {taxonomies} WHERE id = :id', ['id' => $taxonomyId]);
            $map[$taxonomyId] = $r ? (string) $r['slug'] : '';
        }
        return $map[$taxonomyId];
    }

    /** A removed item's archive: its primary category for a post, its type's archive for an app item. */
    private function archiveOf(array $p): ?string
    {
        try {
            if ($p['type'] === 'post') {
                $cat = Helpers::lookupPrimaryCategory((int) $p['id']);
                return $cat !== '' ? '/category/' . rawurlencode($cat) : '/';
            }
            if ($p['type'] === 'page') return '/';
            $def = Application::getInstance()->make(\App\Services\PostTypeRegistry::class)->get((string) $p['type']);
            if ($def && !empty($def['rewrite']) && !empty($def['has_archive'] ?? true)) return '/' . $def['rewrite'];
            return '/';
        } catch (\Throwable) {
            return null;
        }
    }
}
