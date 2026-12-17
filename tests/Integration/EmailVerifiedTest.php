<?php

declare(strict_types=1);

/*
 * 1.4.1: users.email_verified_at can be written through UserService and the
 * App API (it existed in the schema but nothing could set it).
 */

function ev_users(): \App\Services\UserService
{
    return \App\Core\Application::getInstance()->make(\App\Services\UserService::class);
}

function ev_new_user(string $name): int
{
    return ev_users()->create([
        'username' => $name . bin2hex(random_bytes(3)),
        'email'    => $name . bin2hex(random_bytes(3)) . '@example.test',
        'password' => 'correct horse battery',
    ]);
}

function ev_value(int $id): ?string
{
    $row = bh_db()->selectOne('SELECT email_verified_at FROM {users} WHERE id = :id', ['id' => $id]);
    return $row['email_verified_at'] ?? null;
}

test('email verified: a new account starts unverified', function () {
    $id = ev_new_user('evnew');
    assert_same(null, ev_value($id));
    assert_false(ev_users()->isEmailVerified(ev_users()->find($id)));
});

test('email verified: markEmailVerified sets it, fires the hook once, and can clear it', function () {
    $id = ev_new_user('evmark');
    $fired = 0;
    $hooks = \App\Core\Application::getInstance()->make(\App\Core\HookRegistry::class);
    $hooks->addAction('user.email_verified', function () use (&$fired) { $fired++; });
    assert_true(ev_users()->markEmailVerified($id));
    assert_true(ev_value($id) !== null, 'stored');
    assert_true(ev_users()->markEmailVerified($id), 'again is fine');
    assert_same(1, $fired, 'the hook fires on the change only');
    assert_true(ev_users()->markEmailVerified($id, false));
    assert_same(null, ev_value($id));
});

test('email verified: update() ignores values that are not a time', function () {
    $id = ev_new_user('evbad');
    ev_users()->update($id, ['email_verified_at' => 'not a date']);
    assert_same(null, ev_value($id));
    ev_users()->update($id, ['email_verified_at' => '2026-01-02 03:04:05']);
    assert_same('2026-01-02 03:04:05', ev_value($id));
});

test('email verified: a changed address is no longer verified; other changes keep it', function () {
    $id = ev_new_user('evchg');
    ev_users()->markEmailVerified($id);
    ev_users()->update($id, ['display_name' => 'Someone else']);
    assert_true(ev_value($id) !== null, 'kept on a name change');
    ev_users()->update($id, ['email' => 'changed' . bin2hex(random_bytes(3)) . '@example.test']);
    assert_same(null, ev_value($id), 'cleared with a new address');
});

test('email verified: unknown accounts answer false', function () {
    assert_false(ev_users()->markEmailVerified(99999999));
});
