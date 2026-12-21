<?php

declare(strict_types=1);

namespace App\Core\Api;

use App\Http\Middleware\CheckCapability;
use App\Services\UserService;

/**
 * UsersApi — read and manage user accounts.
 *
 * Password hashes are stripped from every return value. An app that wants to
 * check a password should not be reading the hash; it should be calling the
 * auth service.
 */
class UsersApi extends Resource
{
    private function service(): UserService
    {
        return $this->make(UserService::class);
    }

    public function find(int $id): ?array
    {
        $row = $this->attempt(fn() => $this->service()->find($id), null, 'find');
        return is_array($row) ? $this->safe($row) : null;
    }

    public function findByEmail(string $email): ?array
    {
        $row = $this->attempt(fn() => $this->service()->findByEmail($email), null, 'findByEmail');
        return is_array($row) ? $this->safe($row) : null;
    }

    public function findByUsername(string $username): ?array
    {
        $row = $this->attempt(fn() => $this->service()->findByUsername($username), null, 'findByUsername');
        return is_array($row) ? $this->safe($row) : null;
    }

    /** @param array $filters search, role, status */
    public function paginate(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $result = $this->attempt(
            fn() => $this->service()->paginate($filters, max(1, $page), max(1, min(100, $perPage))),
            ['data' => [], 'meta' => []],
            'paginate'
        );
        $result['data'] = array_map([$this, 'safe'], (array) ($result['data'] ?? []));
        return $result;
    }

    public function all(array $filters = [], int $limit = 500): array
    {
        $out = [];
        $page = 1;
        while (count($out) < $limit) {
            $chunk = $this->paginate($filters, $page, 100);
            $rows = $chunk['data'] ?? [];
            if (!$rows) break;
            foreach ($rows as $row) {
                $out[] = $row;
                if (count($out) >= $limit) break 2;
            }
            if (count($rows) < 100) break;
            $page++;
        }
        return $out;
    }

    /** Create a user. Returns the new id, or 0. */
    public function create(array $data): int
    {
        $id = (int) $this->attempt(fn() => $this->service()->create($data), 0, 'create');
        if ($id > 0) $this->log("Created user #{$id}");
        return $id;
    }

    public function update(int $id, array $data): bool
    {
        $ok = (bool) $this->attempt(fn() => $this->service()->update($id, $data), false, 'update');
        if ($ok) $this->log("Updated user #{$id}");
        return $ok;
    }

    /** Mark the account's email address verified, or clear it (1.4.1). */
    public function markEmailVerified(int $id, bool $verified = true): bool
    {
        $ok = (bool) $this->attempt(fn() => $this->service()->markEmailVerified($id, $verified), false, 'update');
        if ($ok) $this->log(($verified ? 'Verified' : 'Cleared verification of') . " the email of user #{$id}");
        return $ok;
    }

    public function delete(int $id): bool
    {
        $ok = (bool) $this->attempt(fn() => $this->service()->delete($id), false, 'delete');
        if ($ok) $this->log("Deleted user #{$id}", [], 'warning');
        return $ok;
    }

    public function emailExists(string $email, ?int $excludeId = null): bool
    {
        return (bool) $this->attempt(fn() => $this->service()->emailExists($email, $excludeId), false, 'emailExists');
    }

    public function usernameExists(string $username, ?int $excludeId = null): bool
    {
        return (bool) $this->attempt(fn() => $this->service()->usernameExists($username, $excludeId), false, 'usernameExists');
    }

    /** The signed-in user, or null on a request with no session (cron, webhook). */
    public function current(): ?array
    {
        try {
            $user = $this->app->has('auth.user') ? $this->app->make('auth.user') : null;
            return is_array($user) ? $this->safe($user) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Capability check against any user row. */
    public function can(?array $user, string $capability): bool
    {
        if (!$user) return false;
        return $this->attempt(fn() => CheckCapability::userCan($user, $capability), false, 'can') === true;
    }

    /** Capability check against the signed-in user. */
    public function currentCan(string $capability): bool
    {
        return $this->can($this->current(), $capability);
    }

    /**
     * Sign this browser in as an account (1.4.3, BH-DEC-07): for an app that
     * owns the site's sign-in, such as a members area with its own form,
     * a magic link or a social login. The app checks who the visitor is;
     * core makes the session (a new session ID and CSRF token), sets the
     * remember-me cookie when asked and writes the activity log, exactly as
     * its own sign-in page does.
     *
     * Refused (false, with a line in the app's log) when:
     *  - the app was not granted `users.sign_in`. Unlike other permissions,
     *    this one must be declared and approved even by an app that declares
     *    nothing else: an app with no permission list cannot use it;
     *  - the account does not exist or is not active;
     *  - the account can manage the site (manage_options, manage_users or
     *    manage_apps): administrators sign in through core's sign-in page,
     *    with its lockout and two-step checks, never through an app.
     *
     * For a password form, check the password with AuthFlowService::signIn()
     * instead, which applies core's lockout and security question.
     */
    public function signIn(int $id, bool $remember = false): bool
    {
        if (!$this->signInGranted()) {
            $this->log("Permission denied: 'users.sign_in' is required for signIn() and must be declared in the manifest and approved under Admin > Apps.",
                ['permission' => 'users.sign_in', 'operation' => 'signIn'], 'warning');
            return false;
        }
        try {
            $user = $this->service()->find($id);
            if (!is_array($user) || ($user['status'] ?? '') !== 'active') {
                $this->log('signIn() refused: account ' . $id . ' does not exist or is not active.', [], 'warning');
                return false;
            }
            foreach (['manage_options', 'manage_users', 'manage_apps'] as $cap) {
                if (CheckCapability::userCan($user, $cap)) {
                    $this->log('signIn() refused: account ' . $id . ' can manage the site and must sign in through the sign-in page.', [], 'warning');
                    return false;
                }
            }
            $this->make(\App\Services\AuthFlowService::class)->completeSignIn($user, $remember, 'Signed in by app ' . $this->slug);
            return true;
        } catch (\Throwable $e) {
            $this->log('API signIn failed: ' . $e->getMessage(), [], 'warning');
            return false;
        }
    }

    /** users.sign_in must be declared AND approved; an unrestricted app does not get it. */
    private function signInGranted(): bool
    {
        try {
            $broker = $this->make(\App\Services\PermissionBroker::class);
            return in_array('users.sign_in', $broker->declared($this->slug), true)
                && $broker->hasConsented($this->slug)
                && in_array('users.sign_in', $broker->grantedFor($this->slug), true);
        } catch (\Throwable) {
            return false;   // fail closed: this one signs people in
        }
    }

    /** Strip secrets before a row leaves the API. */
    private function safe(array $user): array
    {
        unset($user['password_hash'], $user['remember_token']);
        return $user;
    }
}
