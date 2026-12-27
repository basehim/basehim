<?php

declare(strict_types=1);

/*
 * 1.4.5 through the real front controller: an app's missing page is noindex
 * with no canonical (BH-DEC-16); uploads are filed under the post they were
 * made from, the picker's list filters by it, and a new post's earlier
 * uploads are filed at its first save (BH-DEC-17).
 */

function r145_post(string $user, string $type = 'post'): int
{
    return (int) bh_db()->insert('posts', [
        'uuid' => bh_uuid(), 'author_id' => bh_env()['users'][$user], 'type' => $type, 'status' => 'draft',
        'slug' => 'r145-' . bin2hex(random_bytes(4)), 'title' => 'R145', 'content' => '', 'content_format' => 'html',
    ]);
}

function r145_png(): string
{
    $im = imagecreatetruecolor(4, 3);
    ob_start(); imagepng($im); return (string) ob_get_clean();
}

/** Upload through the AJAX gateway, as media.js does. */
function r145_upload(Browser $b, array $data): HttpResponse
{
    $boundary = '----bh' . bin2hex(random_bytes(8));
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nmedia.upload\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n" . json_encode($data ?: new stdClass()) . "\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"r145.png\"\r\nContent-Type: image/png\r\n\r\n" . r145_png() . "\r\n--{$boundary}--\r\n";
    return $b->request('POST', '/ajax', $body, [
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'Accept' => 'application/json',
        'Origin' => $b->baseUrl, 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => $b->csrf,
    ]);
}

function r145_item(HttpResponse $r): array
{
    $j = $r->json();
    assert_true(($j['success'] ?? false) === true, substr($r->body, 0, 300));
    return $j['data']['item'];
}

function r145_media_post(int $id): ?int
{
    $v = bh_db()->selectOne('SELECT post_id FROM {media} WHERE id = :i', ['i' => $id])['post_id'] ?? null;
    return $v === null ? null : (int) $v;
}

test('1.4.5: an app\'s missing page is noindex, with no canonical link (BH-DEC-16)', function () {
    $php = "<?php\ndeclare(strict_types=1);\nnamespace BhTest\\R145Seo;\nclass App extends \\App\\Core\\App\n{\n    public function boot(): void\n    {\n"
         . "        \$this->router()->site()->get('/r145-shop/{s}', fn(\$r, string \$s) => \$s === 'ok' ? \\App\\Core\\Http\\SitePage::html('Ok', '<p>ok</p>') : \\App\\Core\\Http\\SitePage::notFound('No such item.'));\n"
         . "    }\n}\n";
    bh_install_app('r145-seo', ['src/App.php' => $php], ['namespace' => 'BhTest\\R145Seo']);
    try {
        $b = new Browser(bh_env()['base_url']);
        $miss = $b->request('GET', '/r145-shop/nothing');
        assert_same(404, $miss->status);
        assert_true((bool) preg_match('/<meta name="robots" content="noindex/', $miss->body), 'noindex');
        assert_false(str_contains($miss->body, 'rel="canonical"'), 'no canonical');
        assert_false(str_contains($miss->body, 'property="og:url"'), 'no og:url');
        $ok = $b->request('GET', '/r145-shop/ok');
        assert_same(200, $ok->status);
        assert_contains('rel="canonical"', $ok->body, 'an app page still has its canonical');
        assert_true((bool) preg_match('/<meta name="robots" content="index, follow/', $ok->body));
    } finally {
        bh_remove_app('r145-seo');
    }
});

test('1.4.5: an upload is filed under the post it came from, only when the uploader may edit it (BH-DEC-17)', function () {
    $mine = r145_post('author');
    $theirs = r145_post('admin');
    $made = [];
    try {
        $b = bh_browser('author');
        $made[] = $a = (int) r145_item(r145_upload($b, ['post_id' => $mine, 'context' => 'editor']))['id'];
        assert_same($mine, r145_media_post($a));
        $made[] = $c = (int) r145_item(r145_upload($b, ['post_id' => $theirs]))['id'];
        assert_same(null, r145_media_post($c), "an author can't file under someone else's post; the upload still works");
        $made[] = $d = (int) r145_item(r145_upload($b, ['post_id' => 99999999]))['id'];
        assert_same(null, r145_media_post($d), 'a post that does not exist');
        // An editor may edit others' posts, so their upload is filed.
        $made[] = $e = (int) r145_item(r145_upload(bh_browser('editor'), ['post_id' => $theirs]))['id'];
        assert_same($theirs, r145_media_post($e));
    } finally {
        foreach ($made as $id) bh_db()->execute('DELETE FROM {media} WHERE id = :i', ['i' => $id]);
        bh_db()->execute('DELETE FROM {posts} WHERE id IN (:a, :b)', ['a' => $mine, 'b' => $theirs]);
    }
});

test('1.4.5: the picker lists a post\'s uploads, and a new post\'s pending ones by id (BH-DEC-17)', function () {
    $post = r145_post('author');
    $made = [];
    try {
        $b = bh_browser('author');
        $made[] = $a = (int) r145_item(r145_upload($b, ['post_id' => $post]))['id'];
        $made[] = $loose = (int) r145_item(r145_upload($b, []))['id'];
        $ids = fn(array $q) => array_map('intval', array_column($b->ajaxGet('media.list', $q + ['per_page' => 100])->json()['data']['data'] ?? [], 'id'));
        assert_same([$a], $ids(['post_id' => $post]));
        $both = $ids(['post_id' => $post, 'ids' => (string) $loose]);
        sort($both);
        assert_same([$a, $loose], $both, 'the post\'s files and the pending one');
        assert_same([], $ids(['ids' => '0']), 'nothing pending: nothing');
        $counts = $b->ajaxGet('media.list', ['post_id' => $post])->json()['data']['meta']['counts'] ?? null;
        if (is_array($counts)) assert_same(1, (int) ($counts['all'] ?? -1), 'the type pills count the same files');
    } finally {
        foreach ($made as $id) bh_db()->execute('DELETE FROM {media} WHERE id = :i', ['i' => $id]);
        bh_db()->execute('DELETE FROM {posts} WHERE id = :p', ['p' => $post]);
    }
});

test('1.4.5: media.attach files your recent loose uploads under a post you can edit, and nothing else (BH-DEC-17)', function () {
    $post = r145_post('author');
    $other = r145_post('admin');
    $made = [];
    try {
        $b = bh_browser('author');
        $made[] = $loose = (int) r145_item(r145_upload($b, []))['id'];
        $made[] = $filed = (int) r145_item(r145_upload($b, ['post_id' => $other + 0]))['id'];   // not filed: not theirs
        $made[] = $elsewhere = (int) r145_item(r145_upload(bh_browser('author2'), []))['id'];
        $old = (int) bh_db()->insert('media', ['uuid' => bh_uuid(), 'author_id' => bh_env()['users']['author'], 'title' => 'old', 'mime_type' => 'image/png',
            'file_name' => 'old.png', 'original_name' => 'old.png', 'file_size' => 1, 'storage_path' => 'tests/old.png', 'url' => '/uploads/tests/old.png',
            'created_at' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
        $made[] = $old;
        $r = $b->ajax('media.attach', ['post_id' => $post, 'ids' => implode(',', [$loose, $elsewhere, $old])]);
        assert_same(200, $r->status, $r->body);
        assert_same(1, $r->json()['data']['attached']);
        assert_same($post, r145_media_post($loose));
        assert_same(null, r145_media_post($elsewhere), "someone else's file");
        assert_same(null, r145_media_post($old), 'an old file');
        // A file already under a post stays there.
        bh_db()->execute('UPDATE {media} SET post_id = :p WHERE id = :i', ['p' => $other, 'i' => $filed]);
        $b->ajax('media.attach', ['post_id' => $post, 'ids' => (string) $filed]);
        assert_same($other, r145_media_post($filed));
        // A post you can't edit.
        assert_same(403, $b->ajax('media.attach', ['post_id' => $other, 'ids' => (string) $loose])->status);
    } finally {
        foreach ($made as $id) bh_db()->execute('DELETE FROM {media} WHERE id = :i', ['i' => $id]);
        bh_db()->execute('DELETE FROM {posts} WHERE id IN (:a, :b)', ['a' => $post, 'b' => $other]);
    }
});

test('1.4.5: a new post saved with the form files the uploads made before (BH-DEC-17)', function () {
    $made = [];
    $pid = 0;
    try {
        $b = bh_browser('author');
        $made[] = $loose = (int) r145_item(r145_upload($b, []))['id'];
        $b->request('GET', '/admin/posts/create');
        $r = $b->request('POST', '/admin/posts', http_build_query([
            '_csrf' => $b->csrf, 'title' => 'R145 new post', 'content' => '<p>x</p>', 'content_format' => 'html',
            'status' => 'draft', 'media_attach' => (string) $loose,
        ]), ['Content-Type' => 'application/x-www-form-urlencoded']);
        assert_true(in_array($r->status, [302, 303], true), $r->status . ' ' . substr($r->body, 0, 200));
        $pid = (int) (bh_db()->selectOne("SELECT id FROM {posts} WHERE title = 'R145 new post' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        assert_true($pid > 0, 'post created');
        assert_same($pid, r145_media_post($loose));
    } finally {
        foreach ($made as $id) bh_db()->execute('DELETE FROM {media} WHERE id = :i', ['i' => $id]);
        if ($pid) bh_db()->execute('DELETE FROM {posts} WHERE id = :p', ['p' => $pid]);
    }
});

test('1.4.5: an app may file an upload under a post that exists (BH-DEC-17)', function () {
    $m = new ReflectionMethod(\App\Core\Api\MediaApi::class, 'normalizeMeta');
    $m->setAccessible(true);
    $post = r145_post('admin');
    try {
        assert_same($post, $m->invoke(null, ['post_id' => (string) $post])['post_id']);
        assert_false(array_key_exists('post_id', $m->invoke(null, ['post_id' => 99999999])), 'a post that does not exist');
        assert_false(array_key_exists('post_id', $m->invoke(null, ['post_id' => 'x'])));
    } finally {
        bh_db()->execute('DELETE FROM {posts} WHERE id = :p', ['p' => $post]);
    }
});
