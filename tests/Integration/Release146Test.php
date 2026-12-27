<?php

declare(strict_types=1);

/*
 * 1.4.6 through the real front controller: the payload the post editor's
 * uploader sends (BH-DEC-18). media.upload declares post_id an int; the
 * uploader sent it as a JSON string, so every upload from a saved post was
 * refused with "Some fields are not valid.". The uploader's side is tested in
 * Node (tests/js/media-upload-data.test.js); this pins the server's side.
 */

function r146_post(): int
{
    return (int) bh_db()->insert('posts', [
        'uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => 'post', 'status' => 'draft',
        'slug' => 'r146-' . bin2hex(random_bytes(4)), 'title' => 'R146', 'content' => '', 'content_format' => 'html',
    ]);
}

/** One upload through the AJAX gateway, with $json as the "data" field, exactly as media.js sends it. */
function r146_upload(Browser $b, string $json): HttpResponse
{
    $im = imagecreatetruecolor(4, 3);
    ob_start(); imagepng($im); $png = (string) ob_get_clean();
    $boundary = '----bh' . bin2hex(random_bytes(8));
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nmedia.upload\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n" . $json . "\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"r146.png\"\r\nContent-Type: image/png\r\n\r\n" . $png . "\r\n--{$boundary}--\r\n";
    return $b->request('POST', '/ajax', $body, [
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'Accept' => 'application/json',
        'Origin' => $b->baseUrl, 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => $b->csrf,
    ]);
}

test('1.4.6: an upload whose post_id is a JSON number is filed under the post; a JSON string is refused (BH-DEC-18)', function () {
    $post = r146_post();
    $made = [];
    try {
        $b = bh_browser('admin');
        // What media.js sends from 1.4.6: the editor's name hint, context and a numeric post_id.
        $ok = r146_upload($b, json_encode(['name_hint' => 'R146 gallery', 'context' => 'editor', 'post_id' => $post]));
        $j = $ok->json();
        assert_true(($j['success'] ?? false) === true, substr($ok->body, 0, 300));
        $made[] = $id = (int) $j['data']['item']['id'];
        $row = bh_db()->selectOne('SELECT post_id FROM {media} WHERE id = :i', ['i' => $id]);
        assert_same($post, (int) ($row['post_id'] ?? 0), 'filed under the post');

        // What 1.4.5's media.js sent: the same id as a string. The gateway's int rule refuses it,
        // naming the field, which is why the uploader must send a number.
        $bad = r146_upload($b, json_encode(['context' => 'editor', 'post_id' => (string) $post]));
        assert_same(422, $bad->status, substr($bad->body, 0, 300));
        $e = $bad->json()['error'] ?? [];
        assert_true(isset($e['fields']['post_id']) || str_contains($bad->body, 'post_id'), 'the error names post_id: ' . substr($bad->body, 0, 300));

        // A new post has no id yet: no post_id at all, and the upload works.
        $loose = r146_upload($b, json_encode(['context' => 'editor']));
        assert_true(($loose->json()['success'] ?? false) === true, substr($loose->body, 0, 300));
        $made[] = (int) $loose->json()['data']['item']['id'];
    } finally {
        foreach ($made as $id) bh_db()->execute('DELETE FROM {media} WHERE id = :i', ['i' => $id]);
        bh_db()->execute('DELETE FROM {posts} WHERE id = :p', ['p' => $post]);
    }
});
