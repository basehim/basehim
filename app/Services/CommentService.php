<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HookRegistry;

class CommentService
{
    public function __construct(
        private Database $db,
        private HookRegistry $hooks,
        private SettingService $settings,
        private CommentNotifier $notifier
    ) {}

    public function find(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM {comments} WHERE id = :id', ['id' => $id]);
    }

    public function forPost(int $postId, string $status = 'approved'): array
    {
        return $this->db->select(
            'SELECT * FROM {comments} WHERE post_id = :pid AND status = :s ORDER BY created_at ASC',
            ['pid' => $postId, 's' => $status]
        );
    }

    public function paginate(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = 'c.status = :status';
            $params['status'] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            // Distinct placeholders per column: PDO runs with emulated prepares
            // off (app/Core/Database.php), where a reused named placeholder
            // throws HY093 — the same idiom the Post/User/Media repositories use.
            // BH Search (1.2.92): every word, in any order; the index once built.
            $where[] = self::searchIndex()?->constrain('comments', (string) $filters['search'], 'c', $params)
                ?? \App\Core\Search\LikeMatcher::condition(\App\Core\Search\SearchQuery::parse((string) $filters['search']),
                    ['c.content', 'c.author_name', 'c.author_email'], $params);
        }
        $whereSql = implode(' AND ', $where);

        $countRow = $this->db->selectOne("SELECT COUNT(*) AS c FROM {comments} c WHERE {$whereSql}", $params);
        $total = (int)($countRow['c'] ?? 0);

        $offset = max(0, ($page - 1) * $perPage);
        $rows = $this->db->select(
            "SELECT c.*, p.title AS post_title, p.slug AS post_slug, p.type AS post_type
             FROM {comments} c
             LEFT JOIN {posts} p ON p.id = c.post_id
             WHERE {$whereSql}
             ORDER BY c.created_at DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total,
                'last_page' => max(1, (int)ceil($total / $perPage))],
        ];
    }

    /**
     * A commenter's website, as a link it is safe to print in href="": an
     * http(s) URL with a host, at most 200 characters (the column), or null.
     * "example.com/me" gets https://. Anything with another scheme —
     * javascript:, data:, vbscript: — is dropped. Themes print this value
     * inside href="…"; until 1.2.51 it was stored as typed, so a visitor
     * could leave a javascript: link that ran on the site when clicked.
     */
    public static function safeAuthorUrl(mixed $url): ?string
    {
        if (!is_string($url)) return null;
        $url = trim($url);
        if ($url === '') return null;
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
            if (!preg_match('#^https?://#i', $url)) return null;
        } else {
            $url = 'https://' . ltrim($url, '/');
        }
        if (strlen($url) > 200 || filter_var($url, FILTER_VALIDATE_URL) === false) return null;
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $url : null;
    }

    public function create(array $data): int
    {
        $data = $this->hooks->applyFilters('comment.before_create', $data);

        $postId = (int)$data['post_id'];

        // Validate the parent: it must exist, belong to THIS post, and be
        // approved (you can't reply to a hidden/cross-post comment).
        $parentId = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
        $parent = null;
        if ($parentId) {
            $parent = $this->find($parentId);
            if (!$parent || (int)$parent['post_id'] !== $postId || ($parent['status'] ?? '') !== 'approved') {
                $parentId = null;
                $parent = null;
            }
        }

        $payload = [
            'post_id' => $postId,
            'parent_id' => $parentId,
            'author_id' => !empty($data['author_id']) ? (int)$data['author_id'] : null,
            'author_name' => $data['author_name'] ?? null,
            'author_email' => $data['author_email'] ?? null,
            'author_url' => self::safeAuthorUrl($data['author_url'] ?? null),
            'author_ip' => substr(\App\Core\Request::visitorIpOf(), 0, 45) ?: null,   // 1.4.1, BH-DEC-03
            'content' => $data['content'] ?? '',
            'status' => $data['status'] ?? 'pending',
            'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ];

        $id = (int)$this->db->insert('comments', $payload);
        self::searchIndex()?->touch('comments', $id);
        $comment = $this->find($id);
        $this->hooks->doAction('comment.created', $comment);

        // Notifications (best-effort).
        $post = $this->postRow($postId);
        if ($post) {
            $this->notifier->newComment($comment, $post);
            if ($parent && ($comment['status'] ?? '') === 'approved') {
                $this->notifier->reply($comment, $parent, $post);
            }
        }

        return $id;
    }

    /** The statuses a comment can have. */
    public const STATUSES = ['approved', 'pending', 'spam', 'trash'];

    public function setStatus(int $id, string $status): bool
    {
        // Only a known status is stored (1.2.88). Every caller passes one
        // today, but this is the service apps and the API reach too.
        if (!in_array($status, self::STATUSES, true)) return false;
        $existing = $this->find($id);
        if (!$existing) return false;
        if (($existing['status'] ?? '') === $status) return true;   // nothing to change, no hook fired
        $this->db->update('comments', ['status' => $status], ['id' => $id]);
        self::searchIndex()?->touch('comments', $id);
        $updated = $this->find($id);
        $this->hooks->doAction('comment.status_changed', $updated, $existing);

        // A reply becomes visible on approval — notify the parent's author then.
        if ($status === 'approved' && ($existing['status'] ?? '') !== 'approved' && !empty($updated['parent_id'])) {
            $parent = $this->find((int)$updated['parent_id']);
            $post = $this->postRow((int)$updated['post_id']);
            if ($parent && $post) {
                $this->notifier->reply($updated, $parent, $post);
            }
        }
        return true;
    }

    /** BH Search (1.2.92), or null where it is not available. */
    private static function searchIndex(): ?\App\Core\Search\SearchManager
    {
        try {
            $app = \App\Core\Application::getInstance();
            return $app->has(\App\Core\Search\SearchManager::class) ? $app->make(\App\Core\Search\SearchManager::class) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function delete(int $id): bool
    {
        $existing = $this->find($id);
        if (!$existing) return false;
        $this->db->delete('comments', ['id' => $id]);
        self::searchIndex()?->remove('comments', $id);
        $this->hooks->doAction('comment.deleted', $existing);
        return true;
    }

    /**
     * Approved comments on one post — the number a visitor sees.
     */
    public function approvedCount(int $postId): int
    {
        $r = $this->db->selectOne(
            "SELECT COUNT(*) AS c FROM {comments} WHERE post_id = :pid AND status = 'approved'",
            ['pid' => $postId]
        );
        return (int) ($r['c'] ?? 0);
    }

    /**
     * Comments waiting for a moderator — the admin sidebar badge.
     */
    public function pendingCount(): int
    {
        $r = $this->db->selectOne("SELECT COUNT(*) AS c FROM {comments} WHERE status = 'pending'");
        return (int) ($r['c'] ?? 0);
    }

    public function counts(): array
    {
        $rows = $this->db->select('SELECT status, COUNT(*) AS c FROM {comments} GROUP BY status');
        $out = ['total' => 0];
        foreach ($rows as $r) {
            $out[$r['status']] = (int)$r['c'];
            $out['total'] += (int)$r['c'];
        }
        return $out;
    }

    public function recent(int $limit = 5): array
    {
        $limit = (int)$limit;
        return $this->db->select(
            "SELECT c.*, p.title AS post_title, p.slug AS post_slug
             FROM {comments} c
             LEFT JOIN {posts} p ON p.id = c.post_id
             ORDER BY c.created_at DESC
             LIMIT {$limit}"
        );
    }

    /**
     * Anti-abuse gate run before creating a public comment. Centralised here so
     * the web form and the REST API share identical protection.
     *
     * @param array $in  content, author_name, author_email, author_url,
     *                   honeypot, post_id, ip, and the proposed 'status'.
     * @return array{action:string, status?:string, message?:string}
     *   - accept: create with the returned status
     *   - reject: show the message to the user, don't create
     *   - drop:   silently pretend success (honeypot tripped) — don't create
     */
    public function guard(array $in): array
    {
        // 1. Honeypot — a hidden field only bots fill. Pretend success.
        if (trim((string)($in['honeypot'] ?? '')) !== '') {
            return ['action' => 'drop'];
        }

        // A moderator's comment skips the checks meant for strangers (flood,
        // blocklist, links, moderation words) — they could approve it anyway.
        // The duplicate check still applies: it catches a double submission.
        $trusted = !empty($in['trusted']);

        $ip      = (string)($in['ip'] ?? \App\Core\Request::visitorIpOf());
        $content = trim((string)($in['content'] ?? ''));
        $email   = trim((string)($in['author_email'] ?? ''));
        $status  = (string)($in['status'] ?? 'pending');

        // 2. Flood control — reject rapid-fire posting from one IP.
        $flood = (int)$this->settings->get('discussion', 'comment_flood_seconds', 15);
        if (!$trusted && $flood > 0 && $ip !== '') {
            $last = $this->db->selectOne(
                'SELECT created_at FROM {comments} WHERE author_ip = :ip ORDER BY id DESC LIMIT 1',
                ['ip' => $ip]
            );
            if ($last && (time() - strtotime((string)$last['created_at'])) < $flood) {
                return ['action' => 'reject', 'message' => 'You are commenting too quickly — please wait a moment and try again.'];
            }
        }

        // 3. Duplicate — same author + body on the same post.
        if ($content !== '' && (int)($in['post_id'] ?? 0) > 0) {
            $dupe = $this->db->selectOne(
                'SELECT id FROM {comments} WHERE post_id = :p AND content = :c AND (author_email = :e OR author_ip = :ip) LIMIT 1',
                ['p' => (int)$in['post_id'], 'c' => $content, 'e' => $email, 'ip' => $ip]
            );
            if ($dupe) {
                return ['action' => 'reject', 'message' => 'Looks like you already said that — duplicate comment detected.'];
            }
        }

        if ($trusted) {
            return ['action' => 'accept', 'status' => $status];
        }

        // 4. Content rules. Blocklist → spam; moderation words / too many links → hold.
        $haystack = strtolower(implode("\n", [
            $content, $email,
            (string)($in['author_name'] ?? ''),
            (string)($in['author_url'] ?? ''),
        ]));

        if ($this->matchesList($haystack, (string)$this->settings->get('discussion', 'comment_blocklist', ''))) {
            return ['action' => 'accept', 'status' => 'spam'];
        }

        $maxLinks = (int)$this->settings->get('discussion', 'comment_max_links', 2);
        $linkCount = preg_match_all('#https?://#i', $content, $m);
        $overLinks = $maxLinks >= 0 && $linkCount > $maxLinks;

        if ($status !== 'spam' && ($overLinks
            || $this->matchesList($haystack, (string)$this->settings->get('discussion', 'comment_moderation_keys', '')))) {
            $status = 'pending';
        }

        return ['action' => 'accept', 'status' => $status];
    }

    /** True if any newline/comma-separated needle appears in $haystack. */
    private function matchesList(string $haystack, string $list): bool
    {
        $list = trim($list);
        if ($list === '') return false;
        foreach (preg_split('/[\r\n,]+/', $list) as $needle) {
            $needle = strtolower(trim($needle));
            if ($needle !== '' && str_contains($haystack, $needle)) return true;
        }
        return false;
    }

    /** Minimal post row used to build notification emails. */
    private function postRow(int $postId): ?array
    {
        return $this->db->selectOne(
            'SELECT id, title, slug, type, status FROM {posts} WHERE id = :id',
            ['id' => $postId]
        );
    }
}
