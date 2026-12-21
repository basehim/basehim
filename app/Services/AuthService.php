<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Application;
use App\Core\Database;
use App\Core\Config;
use App\Core\Session;
use App\Core\Jwt;
use App\Core\Helpers;

class AuthService
{
    /**
     * A fixed bcrypt hash used only to burn CPU on the "user not found" path so
     * its timing matches a real (wrong-password) verify. Never matches any input.
     */
    private const TIMING_EQUALIZER_HASH = '$2y$12$7HxcYnpi47MMzgql9YFaROeD8Pk28ITA4VE8lebLhDO9LOoyeo9bi';

    public function __construct(
        private Database $db,
        private Config $config,
        private Session $session
    ) {}

    /**
     * Credential check that reports WHY a login failed, so the UI can tell a
     * genuinely wrong password apart from a correct password on a blocked
     * account. Returns:
     *   ['ok' => true,  'user' => [...]]                      — success
     *   ['ok' => false, 'reason' => 'invalid']                — no match / bad password
     *   ['ok' => false, 'reason' => 'blocked', 'status' => s] — right password, inactive/suspended/etc.
     *
     * @return array{ok:bool, user?:array, reason?:string, status?:string}
     */
    public function attemptDetailed(string $login, string $password): array
    {
        // Look the account up regardless of status (but not soft-deleted).
        $user = $this->db->selectOne(
            "SELECT * FROM {users}
             WHERE (email = :email OR username = :username)
               AND deleted_at IS NULL
             LIMIT 1",
            ['email' => $login, 'username' => $login]
        );

        if (!$user) {
            // Equalise timing: without this, a missing account returns instantly
            // while a real account runs bcrypt, letting an attacker enumerate
            // valid usernames/emails by measuring response time. Run a throwaway
            // verify against a fixed hash so both paths cost the same.
            password_verify($password, self::TIMING_EQUALIZER_HASH);
            return ['ok' => false, 'reason' => 'invalid'];
        }
        if (!password_verify($password, $user['password_hash'])) {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        $status = (string) ($user['status'] ?? 'active');
        if ($status !== 'active') {
            // Correct password, but the account can't sign in.
            return ['ok' => false, 'reason' => 'blocked', 'status' => $status, 'user' => $user];
        }

        $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], ['id' => $user['id']]);
        return ['ok' => true, 'user' => $user];
    }

    /**
     * Set or clear (negative $days) a sign-in cookie: HttpOnly, SameSite=Lax,
     * Secure on HTTPS, scoped to the install (1.4.3, BH-DEC-12; was private
     * to the sign-in controller).
     */
    public static function setCookie(string $name, string $value, int $days): void
    {
        if (headers_sent()) return;
        $basePath = defined('BASEHIM_BASE') ? (rtrim((string) BASEHIM_BASE, '/') ?: '/') : '/';
        setcookie($name, $value, [
            'expires'  => $days < 0 ? time() - 3600 : time() + $days * 86400,
            'path'     => $basePath,
            'secure'   => \App\Core\Request::serverIsSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** The remember-me cookie, with a token from AuthSecurityService::issueRemember(); '' and -1 clear it. */
    public static function setRememberCookie(string $token, int $days = 30): void
    {
        self::setCookie(AuthSecurityService::REMEMBER_COOKIE, $token, $days);
    }

    /**
     * Log in via session (admin panel).
     *
     * The session is bound to a fingerprint of the account's password hash.
     * A row without it (the users() API never returns the hash) used to make
     * a fingerprint from nothing, and the session died on the next request
     * (1.4.3, BH-DEC-07): such a row is now read again from the database.
     */
    public function loginSession(array $user): void
    {
        if (!array_key_exists('password_hash', $user) && !empty($user['id'])) {
            $full = $this->db->selectOne('SELECT * FROM {users} WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $user['id']]);
            if (!$full) throw new \RuntimeException('No such account to sign in.');
            $user = $full;
        }
        $this->session->regenerate();
        // A new identity gets a new CSRF token. session_regenerate_id() keeps
        // the session's data, so without this the token minted for the
        // signed-out visitor carried straight over into the signed-in session.
        $this->session->rotateCsrf();
        $this->session->set('user_id', (int)$user['id']);
        $this->session->set('user_role', $user['role']);
        $this->session->set('logged_in_at', time());
        $this->session->set('auth_fp', $this->fingerprint($user));
    }

    public function logoutSession(): void
    {
        $this->session->forget('user_id');
        $this->session->forget('user_role');
        $this->session->forget('logged_in_at');
        $this->session->forget('auth_fp');
        $this->session->forget('two_factor_pending');
        $this->session->rotateCsrf();
        $this->session->regenerate();
    }

    /**
     * The signed-in user of this browser session, or null.
     *
     * Every place that trusts the session goes through here, so a session
     * ends as soon as its account is suspended or deleted, its password is
     * changed, or "sign out everywhere" is used: the session carries a
     * fingerprint of the password hash and the account's security epoch, and
     * one that no longer matches is signed out. Before 1.2.33 a session lived
     * on after a password change, and a suspended account with an open
     * session was sent back and forth between /admin/login and the dashboard.
     */
    public function sessionUser(): ?array
    {
        $id = (int) ($this->session->get('user_id') ?? 0);
        if ($id <= 0) return null;
        $user = $this->db->selectOne('SELECT * FROM {users} WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if (!$user || ($user['status'] ?? '') !== 'active') {
            $this->logoutSession();
            return null;
        }
        $fp = $this->fingerprint($user);
        $have = $this->session->get('auth_fp');
        if (!is_string($have) || $have === '') {
            // A session from before 1.2.33: adopt it rather than sign everyone out.
            $this->session->set('auth_fp', $fp);
        } elseif (!hash_equals($fp, $have)) {
            $this->logoutSession();
            return null;
        }
        return $user;
    }

    /**
     * Sign in from the "remember me" cookie when there is no session (1.4.1).
     *
     * Shared by the admin's Authenticate middleware and site routes with
     * 'auth' => true (SiteRouteGuard), so a member who ticked "keep me signed
     * in" is signed in on an app's pages as well as in the admin. Up to 1.4.0
     * only the admin restored the session (BH-DEC-02).
     *
     * A valid cookie for an active account starts a full session (new id and
     * fingerprint) and returns the account; a cookie for an account that is no
     * longer active is revoked. Returns null when there is nothing to restore.
     */
    public function userFromRememberCookie(?string $cookie = null): ?array
    {
        $cookie ??= (string) ($_COOKIE[AuthSecurityService::REMEMBER_COOKIE] ?? '');
        if ($cookie === '') return null;
        try {
            $app = Application::getInstance();
            /** @var AuthSecurityService $sec */
            $sec = $app->make(AuthSecurityService::class);
            $id = $sec->resolveRemember($cookie);
            if (!$id) return null;
            $user = $app->make(\App\Repositories\UserRepository::class)->find($id);
            if (!$user || ($user['status'] ?? 'inactive') !== 'active') {
                $sec->revokeRememberCookie($cookie);
                return null;
            }
            $this->loginSession($user);
            return $user;
        } catch (\Throwable) {
            // The security tables are not ready (mid-install): treat as signed out.
            return null;
        }
    }

    /** Keep this session valid after the user changed their own password. */
    public function refreshSessionFingerprint(int $userId): void
    {
        $user = $this->db->selectOne('SELECT * FROM {users} WHERE id = :id', ['id' => $userId]);
        if ($user && (int) ($this->session->get('user_id') ?? 0) === $userId) {
            $this->session->set('auth_fp', $this->fingerprint($user));
        }
    }

    /**
     * Sign the user out of every other browser and device: sessions, remember-me
     * cookies, API refresh tokens and trusted-device cookies all stop working.
     * The current session stays signed in when it belongs to this user.
     */
    public function signOutEverywhere(int $userId): void
    {
        \App\Services\TwoFactorService::updateSecurity($this->db, $userId, function (array $s): array {
            $s['epoch'] = bin2hex(random_bytes(8));
            return $s;
        });
        try { Application::getInstance()->make(AuthSecurityService::class)->revokeAllForUser($userId); } catch (\Throwable) {}
        self::revokeTokens($this->db, $userId);
        $this->refreshSessionFingerprint($userId);
    }

    /** API refresh tokens and connected AI clients (MCP OAuth) of a user. API keys are kept. */
    public static function revokeTokens(Database $db, int $userId): void
    {
        try {
            $db->execute('UPDATE {refresh_tokens} SET revoked_at = NOW() WHERE user_id = :u AND revoked_at IS NULL', ['u' => $userId]);
        } catch (\Throwable) {}
        try {
            $db->execute('DELETE FROM {mcp_oauth_tokens} WHERE user_id = :u', ['u' => $userId]);
        } catch (\Throwable) {}
    }

    /** Binds a session to the account's password and security epoch. */
    public function fingerprint(array $user): string
    {
        $epoch = (string) (\App\Services\TwoFactorService::security($user)['epoch'] ?? '');
        return substr(hash_hmac('sha256', 'session|' . (int) $user['id'] . '|' . ($user['password_hash'] ?? '') . '|' . $epoch, self::secret()), 0, 40);
    }

    /**
     * The site's signing secret: APP_KEY from .env, or — when that is empty —
     * a random secret generated once and kept in the settings table. Never a
     * value an outsider could guess.
     */
    public static function secret(): string
    {
        static $secret = null;
        if ($secret !== null) return $secret;
        $app = Application::getInstance();
        try {
            $k = (string) $app->make(Config::class)->get('app.key', '');
            if (strlen($k) >= 16) return $secret = $k;
        } catch (\Throwable) {}
        try {
            /** @var SettingService $settings */
            $settings = $app->make(SettingService::class);
            $s = (string) $settings->get('security', 'secret', '');
            if (strlen($s) < 32) {
                $s = bin2hex(random_bytes(32));
                $settings->set('security', 'secret', $s, true);
            }
            return $secret = $s;
        } catch (\Throwable) {}
        // Last resort, per-installation and not guessable from outside.
        return $secret = hash('sha256', __DIR__ . php_uname() . (string) @filemtime(__FILE__));
    }

    /** JWT_SECRET values published in .env.example and config/auth.php. */
    private const PLACEHOLDER_JWT_SECRETS = [
        'change-me-please-this-must-be-a-long-random-string',
        'please-change-this-to-a-long-random-string-at-least-32-chars',
    ];

    /** The key API access tokens are signed with (see jwtSecretFrom()). */
    public static function jwtSecret(): string
    {
        $configured = '';
        try {
            $configured = (string) Application::getInstance()->make(Config::class)->get('auth.jwt.secret', '');
        } catch (\Throwable) {}
        return self::jwtSecretFrom($configured);
    }

    /**
     * JWT_SECRET as configured — unless it is missing, shorter than 32
     * characters, or one of the placeholders this repository publishes. Then
     * a key derived from the site's own random secret (secret()) is used.
     *
     * The placeholder is public: a site set up by copying .env.example (the
     * README's from-source route) would accept access tokens anyone can sign,
     * for any user id, the super admin's included. The installer always wrote
     * a random JWT_SECRET, so installed sites are unaffected.
     */
    public static function jwtSecretFrom(string $configured): string
    {
        $configured = trim($configured);
        if (strlen($configured) >= 32 && !in_array($configured, self::PLACEHOLDER_JWT_SECRETS, true)) {
            return $configured;
        }
        return hash_hmac('sha256', 'basehim-jwt', self::secret());
    }

    public function currentUserId(): ?int
    {
        $id = $this->session->get('user_id');
        return $id !== null ? (int)$id : null;
    }

    /** The signed-in user, with the same checks as the admin (see sessionUser()). */
    public function currentUser(): ?array
    {
        return $this->sessionUser();
    }

    /**
     * Issue JWT pair (access + refresh) for API auth.
     */
    public function issueTokens(array $user, ?string $family = null): array
    {
        $secret = self::jwtSecret();
        $alg = $this->config->get('auth.jwt.algorithm', 'HS256');
        $issuer = $this->config->get('auth.jwt.issuer', 'basehim');
        $audience = $this->config->get('auth.jwt.audience', 'basehim-client');
        $accessTtl = (int)$this->config->get('auth.jwt.access_ttl', 900);
        $refreshTtl = (int)$this->config->get('auth.jwt.refresh_ttl', 1209600);

        $now = time();
        $accessPayload = [
            'iss' => $issuer,
            'aud' => $audience,
            'sub' => (int)$user['id'],
            'iat' => $now,
            'exp' => $now + $accessTtl,
            'role' => $user['role'],
            'username' => $user['username'],
        ];
        $access = Jwt::encode($accessPayload, $secret, $alg);

        // Refresh token: random opaque, store hashed
        $refreshPlain = Helpers::randomString(64);
        // Rotated tokens keep their family, so reuse of an old one can end the chain.
        $family = $family ?: Helpers::uuid();
        $this->db->insert('refresh_tokens', [
            'user_id' => (int)$user['id'],
            'token_hash' => hash('sha256', $refreshPlain),
            'family' => $family,
            'expires_at' => date('Y-m-d H:i:s', $now + $refreshTtl),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);

        return [
            'access_token' => $access,
            'refresh_token' => $refreshPlain,
            'token_type' => 'Bearer',
            'expires_in' => $accessTtl,
        ];
    }

    /**
     * Verify a JWT bearer token. Returns user array on success.
     */
    public function userFromToken(string $token): ?array
    {
        $secret = self::jwtSecret();
        $payload = Jwt::decode($token, $secret);
        if (!$payload || !isset($payload['sub'])) return null;

        $user = $this->db->selectOne(
            'SELECT * FROM {users} WHERE id = :id AND deleted_at IS NULL AND status = \'active\'',
            ['id' => (int)$payload['sub']]
        );
        return $user ?: null;
    }

    /**
     * Rotate a refresh token.
     */
    public function refreshTokens(string $refreshToken): ?array
    {
        $hash = hash('sha256', $refreshToken);
        $row = $this->db->selectOne(
            'SELECT * FROM {refresh_tokens}
             WHERE token_hash = :h AND revoked_at IS NULL AND used_at IS NULL
               AND expires_at > NOW()',
            ['h' => $hash]
        );
        if (!$row) {
            // A token that was already used is being presented again: someone
            // copied it. Revoke its whole family so neither copy keeps working.
            $used = $this->db->selectOne(
                'SELECT family FROM {refresh_tokens} WHERE token_hash = :h AND used_at IS NOT NULL',
                ['h' => $hash]
            );
            if ($used && !empty($used['family'])) {
                $this->db->execute(
                    'UPDATE {refresh_tokens} SET revoked_at = NOW() WHERE family = :f AND revoked_at IS NULL',
                    ['f' => (string) $used['family']]
                );
            }
            return null;
        }

        $user = $this->db->selectOne(
            "SELECT * FROM {users} WHERE id = :id AND deleted_at IS NULL AND status = 'active'",
            ['id' => (int)$row['user_id']]
        );
        if (!$user) return null;

        // Mark used — conditionally, so two requests racing with the same
        // token cannot both get a new pair.
        $claimed = $this->db->execute(
            'UPDATE {refresh_tokens} SET used_at = :now WHERE id = :id AND used_at IS NULL',
            ['now' => date('Y-m-d H:i:s'), 'id' => (int) $row['id']]
        );
        if ($claimed < 1) return null;

        return $this->issueTokens($user, (string) ($row['family'] ?? '') ?: null);
    }

    public function revokeRefreshToken(string $refreshToken): void
    {
        $hash = hash('sha256', $refreshToken);
        $this->db->execute(
            'UPDATE {refresh_tokens} SET revoked_at = NOW() WHERE token_hash = :h',
            ['h' => $hash]
        );
    }

    /**
     * Check if user has a capability.
     */
    /**
     * Whether the user holds a capability — the same answer the admin area
     * gives (CheckCapability), including per-user grants and denials.
     *
     * This used to read `capabilities.<role>` from the config, but roles live
     * under `capabilities.roles.<role>`, so it found no capabilities and
     * returned false for every user, the super admin included.
     */
    public function userCan(?array $user, string $capability): bool
    {
        return \App\Http\Middleware\CheckCapability::userCan($user, $capability);
    }
}
