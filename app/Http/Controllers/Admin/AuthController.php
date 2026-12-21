<?php
declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Http\Controllers\Controller;
use App\Services\AuthFlowService;
use App\Services\AuthService;
use App\Services\TwoFactorService;

class AuthController extends Controller
{
    /*
     * Core's sign-in screens. Since 1.4.3 (BH-DEC-12) the rules themselves —
     * honeypot, lockout, the security question, the emailed unlock code,
     * blocked accounts, two-step codes, remember-me, password reset and
     * registration — live in App\Services\AuthFlowService, which an app with
     * its own sign-in page uses too. This controller only renders outcomes.
     */

    /** @deprecated 1.4.3: AuthFlowService::PENDING_MINUTES */
    private const PENDING_MINUTES = AuthFlowService::PENDING_MINUTES;

    /** @deprecated 1.4.3: AuthFlowService::IP_FAIL_LIMIT */
    private const IP_FAIL_LIMIT = AuthFlowService::IP_FAIL_LIMIT;

    public function showLogin(Request $request): Response
    {
        $session = $this->app->make(Session::class);
        // "Use a different account" from the code screen.
        if ($request->query('switch') !== null) {
            $session->forget('two_factor_pending');
        }
        // Already signed in (and the session is still valid): go to the dashboard.
        if ($this->app->make(AuthService::class)->sessionUser()) {
            return $this->redirect('/admin/dashboard');
        }

        $login = trim((string) $request->query('u', (string) $session->get('last_login_id', '')));
        $form = $this->flow()->form($login, $request);

        return $this->view('auth.login', [
            'title' => 'Sign in',
            'csrf' => $session->csrfToken(),
            'allowRegistration' => $form['allow_registration'],
            'rememberMe' => $form['remember_me'],
            'honeypot' => $form['honeypot'],
            'needCaptcha' => $form['captcha'] !== null,
            'captcha' => $form['captcha'],
            'lastLogin' => $login,
            'locked' => $form['locked'],
            'canUnlock' => $form['can_unlock'],
        ]);
    }

    public function login(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/login');
        }
        $r = $this->flow()->signIn($request, [
            'login'    => (string) $request->input('login', ''),
            'password' => (string) $request->input('password', ''),
            'captcha'  => (string) $request->input('captcha', ''),
            'website'  => (string) $request->input('website', ''),
            'remember' => !empty($request->input('remember')),
        ]);
        switch ($r['status']) {
            case 'ok':
                $this->flash('success', $r['message']);
                return $this->redirect($this->flow()->intendedUrl());
            case 'two_factor':
                // The code screen itself says where the code went.
                if (!empty($r['send_failed'])) $this->flash('error', $r['message']);
                return $this->redirect('/admin/login/verify');
            case 'unlock_code':
                $this->flash('info', $r['message']);
                return $this->redirect('/admin/login/otp');
            default:   // error, captcha, locked, blocked
                $this->flash('error', $r['message']);
                return $this->redirect('/admin/login');
        }
    }

    // ==================================================================
    // Two-step verification at sign-in
    // ==================================================================

    /** GET /admin/login/verify */
    public function showVerify(Request $request): Response
    {
        [, $user, $why] = $this->flow()->pendingTwoFactor();
        if (!$user) {
            $this->flash('error', $why);
            return $this->redirect('/admin/login');
        }
        $tf = $this->app->make(TwoFactorService::class);
        return $this->view('auth.otp', [
            'title' => 'Enter your sign-in code',
            'mode' => 'two_factor',
            'csrf' => $this->app->make(Session::class)->csrfToken(),
            'email' => self::maskEmail((string) $user['email']),
            'trustDays' => $tf->trustDays(),
        ]);
    }

    /** POST /admin/login/verify */
    public function verifyTwoFactor(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/login/verify');
        }
        $r = $this->flow()->verifyTwoFactor($request, (string) $request->input('code', ''), !empty($request->input('trust')));
        if ($r['status'] === 'ok') {
            $this->flash('success', $r['message']);
            return $this->redirect($this->flow()->intendedUrl());
        }
        $this->flash('error', $r['message']);
        return $this->redirect($r['status'] === 'restart' ? '/admin/login' : '/admin/login/verify');
    }

    /** POST /admin/login/verify/resend */
    public function resendTwoFactor(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/login/verify');
        }
        $r = $this->flow()->resendTwoFactor($request);
        $this->flash($r['status'] === 'ok' ? 'success' : 'error', $r['message']);
        return $this->redirect($r['status'] === 'restart' ? '/admin/login' : '/admin/login/verify');
    }

    // ==================================================================
    // Emailed unlock code after repeated failures
    // ==================================================================

    /**
     * POST /admin/login/unlock — the account owner, locked out by someone
     * else's guessing, asks for an unlock code instead of waiting.
     */
    public function requestUnlock(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/login');
        }
        $r = $this->flow()->requestUnlock($request);
        if ($r['status'] !== 'unlock_code') return $this->redirect('/admin/login');
        $this->flash('info', $r['message']);
        return $this->redirect('/admin/login/otp');
    }

    /** GET /admin/login/otp — enter the emailed unlock code. */
    public function showOtp(Request $request): Response
    {
        if (!$this->flow()->unlockPending()) return $this->redirect('/admin/login');
        return $this->view('auth.otp', [
            'title' => 'Enter unlock code',
            'mode' => 'unlock',
            'csrf' => $this->app->make(Session::class)->csrfToken(),
        ]);
    }

    /** POST /admin/login/otp */
    public function verifyOtp(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/login/otp');
        }
        $r = $this->flow()->verifyUnlock($request, (string) $request->input('code', ''));
        $this->flash($r['status'] === 'ok' ? 'success' : 'error', $r['message']);
        return $this->redirect($r['status'] === 'error' ? '/admin/login/otp' : '/admin/login');
    }

    // ==================================================================
    // Sign out
    // ==================================================================

    /**
     * POST /admin/logout with the CSRF token signs out. Anything else — a GET,
     * or a POST without a valid token — shows a confirmation page, so another
     * site cannot sign people out with a hidden image or form.
     */
    public function logout(Request $request): Response
    {
        $session = $this->app->make(Session::class);
        if (!$request->isMethod('POST') || !$this->verifyCsrf($request)) {
            return $this->view('auth.logout', [
                'title' => 'Sign out',
                'csrf' => $session->csrfToken(),
                'user' => $this->user(),
            ]);
        }
        $this->flow()->signOut();
        $this->flash('success', 'You have been signed out.');
        return $this->redirect('/admin/login');
    }

    // ==================================================================
    // Password reset
    // ==================================================================

    public function showForgot(Request $request): Response
    {
        return $this->view('auth.forgot', [
            'title' => 'Forgot password',
            'csrf' => $this->app->make(Session::class)->csrfToken(),
        ]);
    }

    public function sendReset(Request $request): Response
    {
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/forgot-password');
        }
        // Always the same answer, whether or not the account exists. The link
        // in the email is built from the configured site address, never this
        // request's Host header.
        $r = $this->flow()->requestReset($request, (string) $request->input('email', ''));
        $this->flash('info', $r['message']);
        return $this->redirect(AuthFlowService::loginUrl());
    }

    public function showReset(Request $request, string $token): Response
    {
        if (!$this->flow()->resetTokenValid($token)) {
            $this->flash('error', 'That reset link is invalid or has expired. Please request a new one.');
            return $this->redirect('/admin/forgot-password');
        }
        return $this->view('auth.reset', [
            'title' => 'Choose a new password',
            'token' => $token,
            'csrf'  => $this->app->make(Session::class)->csrfToken(),
        ]);
    }

    public function reset(Request $request): Response
    {
        $token = (string) $request->input('token', '');
        $back = preg_match('/^[a-f0-9]{16,128}$/i', $token) ? '/admin/reset-password/' . $token : '/admin/forgot-password';
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect($back);
        }
        $r = $this->flow()->resetPassword($token, (string) $request->input('password', ''), (string) $request->input('password_confirm', ''));
        switch ($r['status']) {
            case 'ok':
                $this->flash('success', $r['message']);
                return $this->redirect(AuthFlowService::loginUrl());
            case 'invalid':
                $this->flash('error', $r['message']);
                return $this->redirect('/admin/forgot-password');
            default:
                $this->flash('error', $r['message']);
                return $this->redirect($back);
        }
    }

    // ==================================================================
    // Registration — gated by the "allow_registration" setting.
    // ==================================================================

    public function showRegister(Request $request): Response
    {
        if ($this->app->make(AuthService::class)->sessionUser()) return $this->redirect('/admin/dashboard');
        $auth = AuthFlowService::config();
        if (!$auth['allow_registration']) {
            $this->flash('error', 'Registration is currently disabled.');
            return $this->redirect('/admin/login');
        }
        return $this->view('auth.register', [
            'title' => 'Create account',
            'csrf' => $this->app->make(Session::class)->csrfToken(),
            'honeypot' => $auth['honeypot'],
        ]);
    }

    public function register(Request $request): Response
    {
        if (!AuthFlowService::config()['allow_registration']) {
            $this->flash('error', 'Registration is currently disabled.');
            return $this->redirect('/admin/login');
        }
        if (!$this->verifyCsrf($request)) {
            $this->flash('error', 'Your session expired. Please try again.');
            return $this->redirect('/admin/register');
        }
        $r = $this->flow()->register($request, [
            'username'     => (string) $request->input('username', ''),
            'email'        => (string) $request->input('email', ''),
            'password'     => (string) $request->input('password', ''),
            'display_name' => (string) $request->input('display_name', ''),
            'website'      => (string) $request->input('website', ''),
        ]);
        if ($r['status'] === 'ok') {
            $this->flash('success', $r['message']);
            return $this->redirect(AuthFlowService::loginUrl());
        }
        $this->flash('error', $r['message']);
        return $this->redirect($r['status'] === 'disabled' ? '/admin/login' : '/admin/register');
    }

    /** @deprecated 1.4.3: AuthFlowService::registrationRole() */
    public static function registrationRole(\App\Core\Application $app, string $role): string
    {
        return AuthFlowService::registrationRole($role);
    }

    /**
     * Static form so other controllers (e.g. admin user creation) can reuse
     * it. Since 1.4.3 its Sign in button follows the site's sign-in page
     * (site.login_url, BH-DEC-13).
     */
    public static function sendWelcomeEmailStatic(\App\Core\Application $app, string $email, string $displayName): void
    {
        AuthFlowService::sendWelcomeEmail($email, $displayName);
    }

    // ==================================================================
    // Site identity and addresses (also used by the sign-in views)
    // ==================================================================

    /**
     * Who this sign-in page belongs to: name, description, icon or logo,
     * address and accent colour, from General settings and the Customizer.
     *
     * @return array{name:string, tagline:string, logo:string, icon:string, url:string, host:string, accent:string, accentInk:string, initial:string}
     */
    public static function site(): array
    {
        static $site = null;
        if ($site !== null) return $site;
        $g = $a = [];
        try {
            $settings = \App\Core\Application::getInstance()->make(\App\Services\SettingService::class);
            $g = $settings->getGroup('general');
            $a = $settings->getGroup('appearance');
        } catch (\Throwable) {}
        $name = trim((string) ($g['site_title'] ?? '')) ?: 'Basehim';
        $img = static function ($u): string {
            $u = trim((string) $u);
            return ($u !== '' && (preg_match('#^https?://#i', $u) || ($u[0] === '/' && !str_starts_with($u, '//')))) ? $u : '';
        };
        $accent = (string) ($a['primary_color'] ?? '');
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $accent)) $accent = '#2563eb';
        $hex = ltrim($accent, '#');
        if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        $lum = 0.0;
        foreach ([0 => 0.2126, 2 => 0.7152, 4 => 0.0722] as $i => $w) {
            $c = hexdec(substr($hex, $i, 2)) / 255;
            $lum += $w * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }
        $url = self::origin() . '/';
        $site = [
            'name'      => $name,
            'tagline'   => trim((string) ($g['tagline'] ?? '')),
            'logo'      => $img($a['logo_url'] ?? ''),
            'icon'      => $img($a['favicon_url'] ?? ''),
            'url'       => $url,
            'host'      => (string) (parse_url($url, PHP_URL_HOST) ?: ''),
            'accent'    => '#' . strtolower($hex),
            'accentInk' => $lum > 0.45 ? '#0f172a' : '#ffffff',
            'initial'   => mb_strtoupper(mb_substr($name, 0, 1)),
        ];
        return $site;
    }

    /**
     * Absolute address of this installation (scheme, host, install base), for
     * links that leave the site in emails. Uses APP_URL from .env when it is
     * set to a real address; the request's Host header only as a fallback,
     * and then only when it looks like a host name.
     */
    public static function origin(): string
    {
        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        $scheme = \App\Core\Request::serverIsSecure() ? 'https' : 'http';
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) $host = strtolower((string) ($_SERVER['SERVER_NAME'] ?? 'localhost'));
        $isLocal = static fn(string $h): bool => (bool) preg_match('/^(localhost|127\.\d+\.\d+\.\d+|\[?::1\]?)(:\d+)?$/', $h);

        $env = (string) (\App\Core\Env::get('APP_URL', '') ?? '');
        $p = $env !== '' ? parse_url($env) : false;
        if (is_array($p) && !empty($p['host']) && in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
            $envHost = strtolower((string) $p['host']);
            // A site installed on localhost and moved without updating APP_URL
            // would mail links to localhost; only then does the request decide.
            if (!$isLocal($envHost) || $isLocal($host)) {
                return strtolower((string) $p['scheme']) . '://' . $envHost . (!empty($p['port']) ? ':' . (int) $p['port'] : '') . $base;
            }
        }
        return $scheme . '://' . $host . $base;
    }

    /** "m•••@example.com" */
    public static function maskEmail(string $email): string
    {
        return AuthFlowService::maskEmail($email);
    }

    private function flow(): AuthFlowService
    {
        return $this->app->make(AuthFlowService::class);
    }
}
