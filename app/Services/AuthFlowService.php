<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Application;
use App\Core\Request;
use App\Core\Session;

/**
 * AuthFlowService (1.4.3, BH-DEC-12): the sign-in, sign-up and password-reset
 * rules, in one place, for core's sign-in screens and for an app that owns the
 * site's sign-in page (the `site.login_url` filter).
 *
 * Up to 1.4.2 these rules lived in private methods of Admin\AuthController,
 * so an app with its own sign-in page had to copy about 150 lines of security
 * logic and keep them in step by hand. Each method here does the work and
 * returns an outcome; the caller only renders it:
 *
 *     $r = $flow->signIn($request, $request->only(['login', 'password', 'captcha', 'website', 'remember']));
 *     match ($r['status']) {
 *         'ok'          => redirect($flow->intendedUrl('/account')),
 *         'two_factor'  => redirect('/my-login/verify'),          // code emailed; verifyTwoFactor()
 *         'unlock_code' => redirect('/my-login/unlock'),          // code emailed; verifyUnlock()
 *         'locked', 'error', 'blocked' => show($r['message']),    // locked also has 'seconds'
 *     };
 *     $form = $flow->form($login, $request);                       // question to ask, lock, options
 *
 * Every outcome has 'status' and 'message' (text for the visitor). The
 * session keys (last_login_id, login_captcha, otp_login_id,
 * two_factor_pending, intended_url) are core's, so a sign-in may start on one
 * page and finish on another.
 */
class AuthFlowService
{
    /** Minutes allowed between the password and the emailed code. */
    public const PENDING_MINUTES = 15;

    /**
     * Failed passwords from one address, across all accounts, per 15 minutes,
     * after which everyone from that address answers the security question.
     * A question rather than a refusal: on hosts behind a proxy or CDN every
     * visitor can share one address, and refusing would let one attacker shut
     * every user out.
     */
    public const IP_FAIL_LIMIT = 40;

    public const BLOCKED_MESSAGES = [
        'suspended' => 'Your account has been suspended. Please contact an administrator.',
        'inactive'  => 'Your account is inactive. Please contact an administrator to reactivate it.',
        'archived'  => 'Your account has been archived and can no longer sign in. Please contact an administrator.',
        'pending'   => 'Your account is pending approval. You will be able to sign in once it is activated.',
    ];

    private Application $app;

    public function __construct()
    {
        $this->app = Application::getInstance();
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /** Authentication settings (Settings → Authorization) with their defaults. */
    public static function config(): array
    {
        try {
            $g = Application::getInstance()->make(SettingService::class)->getGroup('authorization');
        } catch (\Throwable) { $g = []; }
        return [
            'allow_registration'  => !empty($g['allow_registration']),
            'default_role'        => (string) ($g['default_role'] ?? 'subscriber'),
            'remember_me'         => !isset($g['remember_me']) ? true : !empty($g['remember_me']),
            'honeypot'            => !isset($g['honeypot']) ? true : !empty($g['honeypot']),
            'welcome_email'       => !empty($g['welcome_email']),
            'otp_enabled'         => !isset($g['otp_enabled']) ? true : !empty($g['otp_enabled']),
            'login_attempt_limit' => max(1, (int) ($g['login_attempt_limit'] ?? 3)),
            // Failed passwords for one account across ALL addresses before
            // every sign-in to it must answer the question: guards one
            // account against a distributed guessing run.
            'account_attempt_limit' => max(3, min(100, (int) ($g['account_attempt_limit'] ?? 10))),
            'captcha_fail_limit'  => max(1, (int) ($g['captcha_fail_limit'] ?? 3)),
            'lockout_after'       => max(3, min(50, (int) ($g['lockout_after'] ?? 10))),
            'lockout_minutes'     => max(1, min(1440, (int) ($g['lockout_minutes'] ?? 15))),
        ];
    }

    // ------------------------------------------------------------------
    // Sign in
    // ------------------------------------------------------------------

    /**
     * What a sign-in form should show for this login: the security question
     * to ask (a new one is stored in the session), how long the account is
     * locked, and the options.
     *
     * @return array{captcha: ?array{question:string}, locked:int, can_unlock:bool, remember_me:bool, allow_registration:bool, honeypot:bool}
     */
    public function form(string $login, Request $request): array
    {
        $cfg = self::config();
        $ip = self::ip($request);
        $sec = $this->sec();
        $captcha = $this->needsCaptcha($login, $ip, $cfg) ? $this->newCaptcha() : null;
        $locked = $login !== '' ? $sec->lockedSeconds($login, $ip) : 0;
        return [
            'captcha' => $captcha,
            'locked' => $locked,
            'can_unlock' => $locked > 0 && $cfg['otp_enabled'],
            'remember_me' => $cfg['remember_me'],
            'allow_registration' => $cfg['allow_registration'],
            'honeypot' => $cfg['honeypot'],
        ];
    }

    /**
     * Check a sign-in and, when it passes, sign the visitor in.
     *
     * $in: login, password, captcha (the answer, when a question was shown),
     * website (the honeypot field), remember.
     *
     * Order: honeypot, lock, security question before the password (a wrong
     * answer may escalate to an emailed unlock code), password, blocked
     * account, two-step code, then the session, remember-me cookie and the
     * activity log.
     *
     * @return array{status:string, message:string, user?:array, seconds?:int}
     */
    public function signIn(Request $request, array $in): array
    {
        $cfg = self::config();
        $ip = self::ip($request);
        $session = $this->session();

        if ($cfg['honeypot'] && trim((string) ($in['website'] ?? '')) !== '') {
            return self::out('error', 'Invalid credentials.');
        }

        $login = mb_substr(trim((string) ($in['login'] ?? '')), 0, 190);
        $password = (string) ($in['password'] ?? '');
        $session->set('last_login_id', $login);
        if ($login === '' || $password === '') {
            return self::out('error', 'Please enter both email/username and password.');
        }

        $sec = $this->sec();
        if (($wait = $sec->lockedSeconds($login, $ip)) > 0) {
            return self::out('locked', self::lockMessage($wait), ['seconds' => $wait, 'can_unlock' => $cfg['otp_enabled']]);
        }

        if ($this->needsCaptcha($login, $ip, $cfg) && !$this->checkCaptcha((string) ($in['captcha'] ?? ''))) {
            $sec->recordCaptchaFailure($login, $ip);
            if ($cfg['otp_enabled'] && $sec->otpRequired($login, $ip, $cfg['login_attempt_limit'], $cfg['captcha_fail_limit'])) {
                return $this->beginUnlock($login, $ip, false);
            }
            return self::out('captcha', 'Incorrect answer to the security question. Please try again.');
        }

        $result = $this->app->make(AuthService::class)->attemptDetailed($login, $password);
        if (empty($result['ok'])) {
            if (($result['reason'] ?? '') === 'blocked') {
                $status = (string) ($result['status'] ?? 'inactive');
                $sec->clear($login, $ip);
                try {
                    if (!empty($result['user'])) {
                        ActivityLogService::record((int) $result['user']['id'], 'auth.login_blocked', 'user', (int) $result['user']['id'], 'Blocked: ' . $status);
                    }
                } catch (\Throwable) {}
                return self::out('blocked', self::BLOCKED_MESSAGES[$status] ?? 'Your account is not permitted to sign in. Please contact an administrator.');
            }
            $sec->recordFailure($login, $ip, $cfg['lockout_after'], $cfg['lockout_minutes']);
            try {
                $known = $this->findUser($login);
                if ($known) ActivityLogService::record((int) $known['id'], 'auth.login_failed', 'user', (int) $known['id'], 'Invalid credentials');
            } catch (\Throwable) {}
            if (($wait = $sec->lockedSeconds($login, $ip)) > 0) {
                return self::out('locked', self::lockMessage($wait), ['seconds' => $wait, 'can_unlock' => $cfg['otp_enabled']]);
            }
            return self::out('error', 'Invalid credentials.');
        }

        $user = $result['user'];
        $sec->clear($login, $ip);
        $session->forget('last_login_id');
        $session->forget('login_captcha');
        $remember = !empty($in['remember']) && $cfg['remember_me'];

        $tf = $this->app->make(TwoFactorService::class);
        if ($tf->applies($user) && !$tf->isTrusted($user, (string) ($_COOKIE[TwoFactorService::TRUST_COOKIE] ?? ''))) {
            return $this->beginTwoFactor($tf, $user, $remember, $ip);
        }

        $this->completeSignIn($user, $remember);
        return self::out('ok', 'Welcome back, ' . ($user['display_name'] ?: $user['username']) . '!', ['user' => $user]);
    }

    /**
     * Sign a checked account in: a new session (and CSRF token), the
     * remember-me cookie when asked, and the activity log. The row is loaded
     * again from the database, so a row without its password hash (as the
     * users() API returns) still makes a session that lasts.
     */
    public function completeSignIn(array $user, bool $remember, string $note = 'Signed in'): void
    {
        $full = $this->app->make(UserService::class)->find((int) $user['id']) ?? $user;
        $this->app->make(AuthService::class)->loginSession($full);
        try { $this->app->make(TwoFactorService::class)->consumePass($full); } catch (\Throwable) {}
        if ($remember) {
            try {
                AuthService::setRememberCookie($this->sec()->issueRemember((int) $full['id'], 30), 30);
            } catch (\Throwable) {}
        }
        try { ActivityLogService::record((int) $full['id'], 'auth.login_success', 'user', (int) $full['id'], $note); } catch (\Throwable) {}
    }

    /** Sign the browser out: the session, and the remember-me cookie and its token. */
    public function signOut(): void
    {
        try {
            $uid = $this->app->make(AuthService::class)->currentUserId();
            if ($uid) ActivityLogService::record($uid, 'auth.logout', 'user', $uid, 'Signed out');
        } catch (\Throwable) {}
        $cookie = (string) ($_COOKIE[AuthSecurityService::REMEMBER_COOKIE] ?? '');
        if ($cookie !== '') {
            try { $this->sec()->revokeRememberCookie($cookie); } catch (\Throwable) {}
            AuthService::setRememberCookie('', -1);
        }
        $this->app->make(AuthService::class)->logoutSession();
    }

    // ------------------------------------------------------------------
    // Two-step verification at sign-in
    // ------------------------------------------------------------------

    private function beginTwoFactor(TwoFactorService $tf, array $user, bool $remember, string $ip): array
    {
        $session = $this->session();
        $session->regenerate();
        $session->set('two_factor_pending', ['uid' => (int) $user['id'], 'remember' => $remember, 'at' => time()]);
        $r = $tf->send($user, 'login', $ip);
        try { ActivityLogService::record((int) $user['id'], 'auth.two_factor_sent', 'user', (int) $user['id'], 'Password accepted; sign-in code requested'); } catch (\Throwable) {}
        $sent = $r['ok'] || ($r['error'] ?? '') === 'wait';
        return self::out('two_factor', $sent ? '' : TwoFactorService::sendError($r),
            ['email' => self::maskEmail((string) $user['email']), 'send_failed' => !$sent]);
    }

    /**
     * The sign-in waiting for its emailed code: [pending, user, message].
     * user is null (with the message to show) when there is none, it took
     * longer than PENDING_MINUTES, or the account can no longer sign in.
     */
    public function pendingTwoFactor(): array
    {
        $session = $this->session();
        $p = $session->get('two_factor_pending');
        if (!is_array($p) || empty($p['uid'])) return [null, null, 'Please sign in first.'];
        if ((int) ($p['at'] ?? 0) < time() - self::PENDING_MINUTES * 60) {
            $session->forget('two_factor_pending');
            return [null, null, 'That sign-in took too long. Please enter your password again.'];
        }
        try { $user = $this->app->make(UserService::class)->find((int) $p['uid']); } catch (\Throwable) { $user = null; }
        if (!$user || ($user['status'] ?? '') !== 'active') {
            $session->forget('two_factor_pending');
            return [null, null, 'This account cannot sign in. Please contact an administrator.'];
        }
        return [$p, $user, ''];
    }

    /**
     * Check the emailed sign-in code; on success sign in, and with $trust
     * remember this device for the configured days.
     *
     * @return array{status:string, message:string, user?:array}  ok | error | restart (no sign-in waiting)
     */
    public function verifyTwoFactor(Request $request, string $code, bool $trust = false): array
    {
        [$pending, $user, $why] = $this->pendingTwoFactor();
        if (!$user) return self::out('restart', $why);
        $tf = $this->app->make(TwoFactorService::class);
        $result = $tf->verify((int) $user['id'], 'login', $code);
        if ($result !== 'ok') {
            try { ActivityLogService::record((int) $user['id'], 'auth.two_factor_failed', 'user', (int) $user['id'], 'Wrong sign-in code (' . $result . ')'); } catch (\Throwable) {}
            return self::out('error', match ($result) {
                'locked'  => 'Too many wrong codes. Code entry is paused for 30 minutes.',
                'expired' => 'That code has expired or was entered wrong too many times. Send a new code.',
                default   => 'That code is not right. Check the most recent email and try again.',
            });
        }
        $this->session()->forget('two_factor_pending');
        $this->completeSignIn($user, !empty($pending['remember']));
        $days = $tf->trustDays();
        if ($days > 0 && $trust) AuthService::setCookie(TwoFactorService::TRUST_COOKIE, $tf->trustToken($user, $days), $days);
        return self::out('ok', 'Welcome back, ' . ($user['display_name'] ?: $user['username']) . '!', ['user' => $user]);
    }

    /** Email a new sign-in code. @return array{status:string, message:string} ok | error | restart */
    public function resendTwoFactor(Request $request): array
    {
        [, $user, $why] = $this->pendingTwoFactor();
        if (!$user) return self::out('restart', $why);
        $r = $this->app->make(TwoFactorService::class)->send($user, 'login', self::ip($request));
        return $r['ok']
            ? self::out('ok', 'A new code is on its way to ' . self::maskEmail((string) $user['email']) . '.')
            : self::out('error', TwoFactorService::sendError($r));
    }

    // ------------------------------------------------------------------
    // Emailed unlock code after repeated failures
    // ------------------------------------------------------------------

    /**
     * The locked-out owner asks for an unlock code instead of waiting.
     *
     * @return array{status:string, message:string}  unlock_code | none (nothing to unlock)
     */
    public function requestUnlock(Request $request): array
    {
        $login = (string) $this->session()->get('last_login_id', '');
        $ip = self::ip($request);
        if ($login === '' || !self::config()['otp_enabled'] || $this->sec()->lockedSeconds($login, $ip) <= 0) {
            return self::out('none', '');
        }
        return $this->beginUnlock($login, $ip, true);
    }

    /** Is an unlock code waiting to be entered in this session? */
    public function unlockPending(): bool
    {
        return (string) $this->session()->get('otp_login_id', '') !== '';
    }

    /**
     * Check the emailed unlock code. A correct code clears the failures; the
     * password is still needed afterwards.
     *
     * @return array{status:string, message:string}  ok | error | restart
     */
    public function verifyUnlock(Request $request, string $code): array
    {
        $session = $this->session();
        $login = (string) $session->get('otp_login_id', '');
        $ip = self::ip($request);
        if ($login === '') return self::out('restart', 'Your verification session expired. Please sign in again.');
        $sec = $this->sec();
        $userId = $sec->verifyOtp($login, $ip, $code);
        if (!$userId) return self::out('error', 'Invalid or expired code.');
        $sec->clear($login, $ip);
        $session->forget('otp_login_id');
        $session->set('last_login_id', $login);
        try { ActivityLogService::record($userId, 'auth.unlocked', 'user', $userId, 'Sign-in unlocked with emailed code'); } catch (\Throwable) {}
        return self::out('ok', 'Code accepted — sign-in is unlocked. Enter your password to continue.');
    }

    /**
     * Email a one-time unlock code to the account owner. The answer is the
     * same whether or not the account exists. (Before 1.2.33 the code signed
     * the visitor in directly.)
     */
    private function beginUnlock(string $login, string $ip, bool $requested): array
    {
        $this->session()->set('otp_login_id', $login);
        $neutral = $requested
            ? 'If this is a valid account, an unlock code has been emailed to its owner.'
            : 'Too many attempts. If this is a valid account, an unlock code has been emailed to its owner.';
        try { $user = $this->findUser($login); } catch (\Throwable) { $user = null; }
        if (!$user || ($user['status'] ?? 'active') !== 'active' || empty($user['email'])) {
            return self::out('unlock_code', $neutral);
        }
        $sec = $this->sec();
        // One email a minute at most, however often the form is submitted.
        if (!$sec->otpSentWithin($login, $ip, 60)) {
            $code = $sec->generateOtp($login, $ip, (int) $user['id']);
            try {
                $site = self::siteName();
                $name = htmlspecialchars((string) ($user['display_name'] ?: $user['username']));
                $this->app->make(Mailer::class)->sendTemplate(
                    (string) $user['email'],
                    $code . ' is your ' . $site . ' unlock code',
                    'Unlock your sign-in',
                    "<p>Hi {$name},</p>"
                    . '<p>We noticed several failed sign-in attempts on your account, so password entry was paused. Enter this code on the verification screen to unlock it:</p>'
                    . '<p style="text-align:center;margin:22px 0;"><span style="display:inline-block;background:#0f172a;color:#fff;'
                    . 'font-size:26px;letter-spacing:6px;font-weight:bold;padding:12px 22px;border-radius:10px;">' . $code . '</span></p>'
                    . '<p style="font-size:12px;color:#64748b;">This code expires in 10 minutes. You will still need your password. If you did not try to sign in, someone may be guessing your password — consider changing it.</p>'
                );
            } catch (\Throwable) {}
        }
        return self::out('unlock_code', $neutral);
    }

    // ------------------------------------------------------------------
    // Password reset
    // ------------------------------------------------------------------

    /**
     * Email a reset link if the address belongs to an active account. Always
     * returns the same neutral outcome, so it reveals nothing.
     *
     * @return array{status:string, message:string}
     */
    public function requestReset(Request $request, string $email): array
    {
        $neutral = self::out('ok', 'If an account with that email exists, a reset link has been sent.');
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return $neutral;
        // Per-address limit on top of the per-email one in PasswordResetService.
        if (!$this->sec()->throttle('reset', self::ip($request), 10, 3600)) return $neutral;
        $user = $this->app->make(UserService::class)->findByEmail($email);
        if (!$user || ($user['status'] ?? 'active') !== 'active') return $neutral;
        $token = $this->app->make(PasswordResetService::class)->createToken($email);
        if ($token === null) return $neutral;

        $link = self::resetUrl($token);
        try {
            $name = htmlspecialchars((string) ($user['display_name'] ?: $user['username']));
            $this->app->make(Mailer::class)->sendTemplate(
                (string) $user['email'],
                'Reset your password',
                'Password reset requested',
                "<p>Hi {$name},</p>"
                . '<p>Someone requested a password reset for your account. Click the button below to choose a new password. '
                . 'This link expires in <strong>60 minutes</strong> and can be used once.</p>'
                . '<p style="text-align:center;margin:22px 0;"><a href="' . htmlspecialchars($link) . '" '
                . 'style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;padding:11px 26px;'
                . 'border-radius:9px;font-weight:bold;font-size:14px;">Reset Password</a></p>'
                . '<p style="font-size:12px;color:#64748b;">If the button does not work, paste this link into your browser:<br>'
                . '<a href="' . htmlspecialchars($link) . '">' . htmlspecialchars($link) . '</a></p>'
                . '<p style="font-size:12px;color:#64748b;">If you did not request this, you can safely ignore this email — your password will not change.</p>'
            );
        } catch (\Throwable) {}
        return $neutral;
    }

    /** Is this reset token valid (for showing the new-password form)? */
    public function resetTokenValid(string $token): bool
    {
        return $this->app->make(PasswordResetService::class)->validateToken($token) !== null;
    }

    /**
     * Set a new password with a reset token. Every other session,
     * remember-me cookie and API token of the account ends.
     *
     * @return array{status:string, message:string}  ok | error (form again) | invalid (link no good)
     */
    public function resetPassword(string $token, string $password, string $confirm): array
    {
        $resets = $this->app->make(PasswordResetService::class);
        $row = $resets->validateToken($token);
        if (!$row) return self::out('invalid', 'That reset link is invalid or has expired. Please request a new one.');
        if (strlen($password) < 8) return self::out('error', 'Password must be at least 8 characters.');
        if ($password !== $confirm) return self::out('error', 'Passwords do not match.');
        $users = $this->app->make(UserService::class);
        $user = $users->findByEmail((string) $row['email']);
        if (!$user) return self::out('invalid', 'Account not found.');

        $users->update((int) $user['id'], ['password' => $password]);
        $resets->consume($row);
        $sec = $this->sec();
        $sec->clearIdentifier((string) $user['email']);
        $sec->clearIdentifier((string) $user['username']);
        try { ActivityLogService::record((int) $user['id'], 'auth.password_reset', 'user', (int) $user['id'], 'Password reset via email link'); } catch (\Throwable) {}
        try {
            $this->app->make(Mailer::class)->sendTemplate(
                (string) $user['email'],
                'Your password was changed',
                'Password changed',
                '<p>Your account password was just changed via the password-reset flow, and every other device was signed out.</p>'
                . '<p style="font-size:12px;color:#64748b;">If this was not you, reset your password again immediately and contact your site administrator.</p>'
            );
        } catch (\Throwable) {}
        return self::out('ok', 'Password updated — you can sign in now.');
    }

    // ------------------------------------------------------------------
    // Registration
    // ------------------------------------------------------------------

    /**
     * Create an account from a sign-up form (when Settings → Authorization
     * allows it). $in: username, email, password, display_name, website (the
     * honeypot). Sends the welcome email when that is switched on. With
     * $signIn, the new account is signed in straight away.
     *
     * @return array{status:string, message:string, user_id?:int}  ok | error | disabled
     */
    public function register(Request $request, array $in, bool $signIn = false): array
    {
        $cfg = self::config();
        if (!$cfg['allow_registration']) return self::out('disabled', 'Registration is currently disabled.');
        if ($cfg['honeypot'] && trim((string) ($in['website'] ?? '')) !== '') {
            // A bot: answer as if it worked.
            return self::out('ok', 'Account created. You can sign in now.', ['user_id' => 0]);
        }
        if (!$this->sec()->throttle('register', self::ip($request), 5, 3600)) {
            return self::out('error', 'Too many accounts have been created from your network recently. Please try again later.');
        }
        $username = trim((string) ($in['username'] ?? ''));
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $password = (string) ($in['password'] ?? '');
        $displayName = mb_substr(trim((string) ($in['display_name'] ?? '')), 0, 120) ?: $username;

        $errors = [];
        if ($username === '' || !preg_match('/^[a-zA-Z0-9_.-]{3,32}$/', $username)) $errors[] = 'Username must be 3–32 characters (letters, numbers, _ . -).';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) $errors[] = 'Please enter a valid email address.';
        if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
        if ($errors) return self::out('error', implode(' ', $errors));

        $users = $this->app->make(UserService::class);
        if ($users->findByEmail($email) || $users->findByUsername($username)) {
            return self::out('error', 'An account with that email or username already exists.');
        }
        try {
            $id = (int) $users->create([
                'username' => $username, 'email' => $email, 'password' => $password, 'display_name' => $displayName,
                'role' => self::registrationRole((string) $cfg['default_role']), 'status' => 'active',
            ]);
        } catch (\Throwable) {
            return self::out('error', 'Could not create your account. Please try again.');
        }
        if ($cfg['welcome_email']) self::sendWelcomeEmail($email, $displayName);
        try { ActivityLogService::record($id, 'auth.registered', 'user', $id, 'Self-registered'); } catch (\Throwable) {}
        if ($signIn && ($user = $users->find($id))) {
            $this->completeSignIn($user, false, 'Signed in after creating the account');
            return self::out('ok', 'Account created — welcome!', ['user_id' => $id]);
        }
        return self::out('ok', 'Account created — you can sign in now.', ['user_id' => $id]);
    }

    /**
     * The role a self-registered account gets: the configured default, if it
     * exists and sits below the administrator level; otherwise subscriber.
     */
    public static function registrationRole(string $role): string
    {
        try {
            $ac = Application::getInstance()->make(AccessControl::class);
            if ($ac->roleExists($role) && $ac->levelOf($role) < $ac->levelOf('admin')) return $role;
        } catch (\Throwable) {}
        return 'subscriber';
    }

    /** The welcome email, with a Sign in button to the site's sign-in page. */
    public static function sendWelcomeEmail(string $email, string $displayName): void
    {
        try {
            $siteName = self::siteName();
            $loginUrl = self::loginUrl('', true);
            $name = htmlspecialchars($displayName);
            $safeSite = htmlspecialchars($siteName);
            Application::getInstance()->make(Mailer::class)->sendTemplate(
                $email,
                'Welcome to ' . $siteName,
                'Welcome aboard, ' . $displayName . '!',
                "<p>Hi {$name},</p>"
                . "<p>Your account on <strong>{$safeSite}</strong> is ready. We're glad to have you.</p>"
                . '<p style="text-align:center;margin:22px 0;"><a href="' . htmlspecialchars($loginUrl) . '" '
                . 'style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;padding:11px 26px;'
                . 'border-radius:9px;font-weight:bold;font-size:14px;">Sign in</a></p>'
                . '<p style="font-size:12px;color:#64748b;">If you didn\'t create this account, please ignore this email.</p>'
            );
        } catch (\Throwable) {}
    }

    // ------------------------------------------------------------------
    // Where sign-in lives (BH-DEC-13)
    // ------------------------------------------------------------------

    /**
     * The site's sign-in page: /admin/login, unless an app takes it with the
     * `site.login_url` filter ($url, $returnTo, $request), as for signed-in
     * site routes. $returnTo '' (an email, the end of a reset) means "no page
     * to come back to". With $absolute, the full address for an email, built
     * from the configured site address, never the request's Host header.
     */
    public static function loginUrl(string $returnTo = '', bool $absolute = false): string
    {
        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        $url = $base . '/admin/login';
        try {
            $app = Application::getInstance();
            $request = $app->has(Request::class) ? $app->make(Request::class) : null;
            $f = $app->make(\App\Core\HookRegistry::class)->applyFilters('site.login_url', $url, $returnTo, $request);
            if (is_string($f) && \App\Http\Middleware\SiteRouteGuard::isSitePath($f)) $url = $f;
        } catch (\Throwable) {}
        return $absolute ? self::absolute($url) : $url;
    }

    /**
     * The full address of the page that sets a new password: core's
     * /admin/reset-password/{token}, unless an app takes it with the
     * `site.reset_url` filter ($path, $token), which must stay on this site.
     */
    public static function resetUrl(string $token): string
    {
        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        $url = $base . '/admin/reset-password/' . $token;
        try {
            $f = Application::getInstance()->make(\App\Core\HookRegistry::class)->applyFilters('site.reset_url', $url, $token);
            if (is_string($f) && \App\Http\Middleware\SiteRouteGuard::isSitePath($f) && str_contains($f, $token)) $url = $f;
        } catch (\Throwable) {}
        return self::absolute($url);
    }

    /**
     * Where to go after signing in: the page saved before sign-in (a safe
     * same-site path, read once), else $fallback.
     */
    public function intendedUrl(string $fallback = '/admin/dashboard'): string
    {
        try {
            $session = $this->session();
            $target = (string) $session->get('intended_url', '');
            $session->forget('intended_url');
        } catch (\Throwable) {
            return $fallback;
        }
        if ($target === '' || !\App\Http\Middleware\SiteRouteGuard::isSitePath($target)) return $fallback;
        $bare = explode('?', $target)[0];
        foreach (['/admin/login', '/admin/logout', '/admin/register', '/admin/forgot-password', '/admin/reset-password'] as $s) {
            if ($bare === $s || str_starts_with($bare, $s . '/')) return $fallback;
        }
        return $target;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    public static function lockMessage(int $seconds): string
    {
        $m = max(1, (int) ceil($seconds / 60));
        return 'Too many failed attempts. Sign-in for this account is paused for ' . $m . ' minute' . ($m === 1 ? '' : 's')
            . '. You can reset your password in the meantime.';
    }

    /** "m•••@example.com" */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) return '•••';
        $local = substr($email, 0, $at);
        $shown = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));
        return $shown . str_repeat('•', 3) . substr($email, $at);
    }

    /** The visitor's address, through TRUSTED_PROXIES and Cloudflare (1.4.1, BH-DEC-03). */
    public static function ip(Request $request): string
    {
        return substr($request->visitorIp(), 0, 45);
    }

    private function needsCaptcha(string $login, string $ip, array $cfg): bool
    {
        $sec = $this->sec();
        return ($login !== '' && $sec->captchaRequired($login, $ip, $cfg['login_attempt_limit']))
            || ($login !== '' && $sec->accountCaptchaRequired($login, $cfg['account_attempt_limit']))
            || $sec->ipFailures($ip) >= self::IP_FAIL_LIMIT;
    }

    /** A new security question; its answer is kept in the session for one check. */
    private function newCaptcha(): array
    {
        $c = $this->sec()->makeChallenge();
        $this->session()->set('login_captcha', [
            'h'   => hash_hmac('sha256', (string) $c['answer'], AuthService::secret()),
            'exp' => time() + 900,
        ]);
        return ['question' => $c['question']];
    }

    /** Check the answer against the session; every question is good for one try. */
    private function checkCaptcha(string $answer): bool
    {
        $session = $this->session();
        $c = $session->get('login_captcha');
        $session->forget('login_captcha');
        $answer = trim($answer);
        if (!is_array($c) || empty($c['h']) || (int) ($c['exp'] ?? 0) < time() || !preg_match('/^-?\d{1,3}$/', $answer)) return false;
        return hash_equals((string) $c['h'], hash_hmac('sha256', (string) (int) $answer, AuthService::secret()));
    }

    private function findUser(string $login): ?array
    {
        $users = $this->app->make(UserService::class);
        return filter_var($login, FILTER_VALIDATE_EMAIL) ? $users->findByEmail($login) : $users->findByUsername($login);
    }

    private static function absolute(string $path): string
    {
        $origin = \App\Http\Controllers\Admin\AuthController::origin();
        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        // origin() already ends with the install base.
        if ($base !== '' && str_starts_with($path, $base)) $path = substr($path, strlen($base));
        return $origin . $path;
    }

    private static function siteName(): string
    {
        try { return (string) \App\Http\Controllers\Admin\AuthController::site()['name']; } catch (\Throwable) { return 'Basehim'; }
    }

    private static function out(string $status, string $message, array $extra = []): array
    {
        return ['status' => $status, 'message' => $message] + $extra;
    }

    private function sec(): AuthSecurityService
    {
        return $this->app->make(AuthSecurityService::class);
    }

    private function session(): Session
    {
        return $this->app->make(Session::class);
    }
}
