<?php

declare(strict_types=1);

/*
 * 1.4.3 — the December issues that are pure logic. The rest is in
 * tests/Integration/Release143Test.php.
 */

use App\Core\Ajax\AjaxException;
use App\Core\Ajax\InputSchema;
use App\Core\Router;
use App\Services\SeoHeadService;

test('1.4.3: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    $src = (string) file_get_contents($root . '/index.php');
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION',\\s*'([^']+)'\\)/", $src, $m) && version_compare($m[1], '1.4.3', '>='), 'version 1.4.3 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.3.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.3.md'), 'release notes');
    assert_contains('| 1.4.3 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});

test('1.4.3: the default theme prints content as core rendered it, for every format (BH-DEC-04)', function () {
    foreach (['single.php', 'page.php'] as $t) {
        $src = (string) file_get_contents(BASEHIM_ROOT . '/content/themes/default/templates/' . $t);
        assert_not_contains("htmlspecialchars(\$post['content'])", $src, $t);
        assert_not_contains('nl2br(', $src, $t);
    }
});

test('1.4.3: schema kinds: articles, other creative works, and things (BH-DEC-05)', function () {
    foreach (['Article', 'BlogPosting', 'NewsArticle', 'TechArticle'] as $t) assert_same('article', SeoHeadService::schemaKind($t), $t);
    foreach (['HowTo', 'Recipe', 'Course', 'SoftwareApplication', 'CreativeWork'] as $t) assert_same('creative', SeoHeadService::schemaKind($t), $t);
    foreach (['Product', 'Event', 'Place', 'LocalBusiness', 'Person', 'Organization', 'Service'] as $t) assert_same('thing', SeoHeadService::schemaKind($t), $t);
});

test('1.4.3: the route report reads the checks a route\'s middleware applies (BH-DEC-08)', function () {
    $c = Router::middlewareChecks([
        'App\\Http\\Middleware\\Authenticate:api',
        'App\\Http\\Middleware\\CheckCapability:edit_posts,publish_posts',
        'App\\Http\\Middleware\\Idempotency',
        'App\\Http\\Middleware\\Cors',
    ]);
    assert_same('api', $c['auth']);
    assert_same(['edit_posts', 'publish_posts'], $c['capabilities']);
    assert_same([], $c['other']);

    $c = Router::middlewareChecks(['App\\Http\\Middleware\\Authenticate', 'App\\Http\\Middleware\\AdminAreaPolicy', 'Vendor\\Thing\\RateGate']);
    assert_same('session', $c['auth']);
    assert_same(['admin area', 'RateGate'], $c['other']);

    $c = Router::middlewareChecks([]);
    assert_same(null, $c['auth'], 'no middleware: nothing claimed');
    assert_same([], $c['capabilities']);
});

test('1.4.3: the Apps health screen labels group-authenticated routes by their checks, not "Public" (BH-DEC-08)', function () {
    $view = (string) file_get_contents(BASEHIM_ROOT . '/admin/views/apps/health.php');
    assert_contains('mw_auth', $view);
    assert_contains('Signed-in route', $view);
    $ctl = (string) file_get_contents(BASEHIM_ROOT . '/app/Http/Controllers/Admin/AppController.php');
    assert_contains('middlewareChecks', $ctl);
});

function r143_schema(array $schema, mixed $input): array
{
    try {
        return ['ok' => InputSchema::compile($schema)->validate($input)];
    } catch (AjaxException $e) {
        return ['errors' => $e->fields];
    }
}

test('1.4.3: a map field keeps keys that are data and checks every value (BH-DEC-09)', function () {
    $schema = ['options' => ['type' => 'map', 'max' => 5, 'items' => 'string|max:20']];
    $r = r143_schema($schema, ['options' => ['colour' => 'Red', 'Größe' => 'XL', 'gift wrap' => 'yes']]);
    assert_same(['ok' => ['options' => ['colour' => 'Red', 'Größe' => 'XL', 'gift wrap' => 'yes']]], $r);

    $r = r143_schema($schema, ['options' => ['colour' => str_repeat('x', 21)]]);
    assert_true(isset($r['errors']['options.colour']), 'a value is checked by items');
    $r = r143_schema($schema, ['options' => [str_repeat('k', 65) => 'x']]);
    assert_true(isset($r['errors']['options.#1']), 'keys longer than 64 characters are refused');
    $r = r143_schema($schema, ['options' => ["a\x01b" => 'x']]);
    assert_true(isset($r['errors']['options.#1']), 'control characters are refused');
    $r = r143_schema($schema, ['options' => ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4', 'e' => '5', 'f' => '6']]);
    assert_true(isset($r['errors']['options']), 'max bounds the entries');
    $r = r143_schema($schema, ['options' => ['Red', 'XL']]);
    assert_true(isset($r['errors']['options']), 'a list is not a map');

    $r = r143_schema(['qty' => ['type' => 'map', 'items' => 'int|min:0']], ['qty' => ['sku-1' => 3, 'sku-2' => 0]]);
    assert_same(['ok' => ['qty' => ['sku-1' => 3, 'sku-2' => 0]]], $r);

    assert_throws(\InvalidArgumentException::class, fn() => InputSchema::compile(['m' => ['type' => 'map']]), "needs 'items'");
});

test('1.4.3: allow_unknown still drops undeclared keys, as documented (BH-DEC-09)', function () {
    $out = InputSchema::compile(['meta' => ['type' => 'object', 'allow_unknown' => true, 'fields' => ['a' => 'string']]])->validate(['meta' => ['a' => 'x', 'b' => 'y']]);
    assert_same(['meta' => ['a' => 'x']], $out);
    $doc = (string) file_get_contents(BASEHIM_ROOT . '/docs/APP-AJAX.md');
    assert_contains("'map'", $doc);
});

test('1.4.3: the single-item controllers hand themes a token that starts no session until printed (BH-DEC-10)', function () {
    foreach (['ContentTypeController', 'PostController', 'ResolveController'] as $c) {
        $src = (string) file_get_contents(BASEHIM_ROOT . '/app/Http/Controllers/Web/' . $c . '.php');
        assert_contains('new \\App\\Core\\LazyCsrf()', $src, $c);
        assert_not_contains("'csrf' => \$this->app->make(Session::class)->csrfToken()", $src, $c);
    }
    assert_true((new \App\Core\LazyCsrf()) instanceof \Stringable);
});

test('1.4.3: an app reached through a symlinked folder is recognised as itself (BH-DEC-11)', function () {
    if (!function_exists('symlink')) skip('no symlink()');
    $base = sys_get_temp_dir() . '/r143-link-' . bin2hex(random_bytes(3));
    @mkdir($base . '/real/src', 0755, true);
    file_put_contents($base . '/real/src/App.php', '<?php');
    if (!@symlink($base . '/real', $base . '/linked')) skip('cannot create a symlink here');
    try {
        $check = new \App\Services\AppHealth\DeclarationCheck($base . '/linked');
        $inside = new \ReflectionMethod($check, 'inside');
        assert_true($inside->invoke($check, $base . '/real/src/App.php', $base . '/linked'), 'resolved path of a class in the app');
        assert_true($inside->invoke($check, $base . '/linked/src/App.php', $base . '/linked'));
        assert_false($inside->invoke($check, $base . '/other/App.php', $base . '/linked'), 'elsewhere is still elsewhere');
        assert_false($inside->invoke($check, $base . '/real-other/x.php', $base . '/real'), 'a sibling with the same prefix is not inside');
    } finally {
        @unlink($base . '/linked');
        @unlink($base . '/real/src/App.php');
        @rmdir($base . '/real/src'); @rmdir($base . '/real'); @rmdir($base);
    }
});

test('1.4.3: the sign-in rules live in AuthFlowService; the controller only renders them (BH-DEC-12)', function () {
    $ctl = (string) file_get_contents(BASEHIM_ROOT . '/app/Http/Controllers/Admin/AuthController.php');
    foreach (['attemptDetailed', 'recordFailure', 'generateOtp', 'makeChallenge', 'createToken'] as $rule) {
        assert_not_contains($rule, $ctl, "the controller no longer calls {$rule}()");
    }
    $flow = new \ReflectionClass(\App\Services\AuthFlowService::class);
    foreach (['form', 'signIn', 'completeSignIn', 'signOut', 'verifyTwoFactor', 'resendTwoFactor', 'requestUnlock', 'verifyUnlock',
              'requestReset', 'resetPassword', 'register', 'loginUrl', 'resetUrl', 'intendedUrl'] as $m) {
        assert_true($flow->hasMethod($m) && $flow->getMethod($m)->isPublic(), $m);
    }
    assert_same('m' . str_repeat('•', 3) . '@example.com', \App\Services\AuthFlowService::maskEmail('me@example.com'));
});

test('1.4.3: users.sign_in is a high-risk permission with plain words (BH-DEC-07)', function () {
    assert_same('high', \App\Services\PermissionBroker::CATALOGUE['users.sign_in'][2]);
    assert_true(isset(\App\Services\PermissionBroker::FRIENDLY['users.sign_in']));
});
