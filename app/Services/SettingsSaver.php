<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Application;

/**
 * Saves one Settings screen's fields.
 *
 * The settings forms post to /admin/settings/{tab}, and since 1.2.50 the
 * same forms save through the AJAX gateway (settings.save) without leaving
 * the page. Both paths come here, so validation, clamping and the message
 * shown afterwards are the same whichever way a form was sent.
 *
 * save() returns ['ok' => bool, 'type' => 'success'|'error', 'message' => string].
 * 'ok' is false only when nothing was saved (a value was refused); a partial
 * save — permalinks without .htaccess, AI settings with bad catalog JSON —
 * is ok with an 'error' message, as it always was.
 */
final class SettingsSaver
{
    /** Tabs with a form, and the name each is shown under. */
    public const TABS = [
        'general'       => 'General',
        'reading'       => 'Reading',
        'writing'       => 'Writing',
        'discussion'    => 'Discussion',
        'seo'           => 'SEO',
        'ai'            => 'AI',
        'appearance'    => 'Appearance',
        'permalinks'    => 'Permalinks',
        'media'         => 'Media',
        'email'         => 'Email',
        'authorization' => 'Authentication',
        'security'      => 'Security',
        'search'        => 'Search',
        'toolbar'       => 'Admin bar',
    ];

    private Application $app;
    private SettingService $settings;

    public function __construct(?Application $app = null)
    {
        $this->app = $app ?? Application::getInstance();
        $this->settings = $this->app->make(SettingService::class);
    }

    public static function label(string $tab): string
    {
        return self::TABS[$tab] ?? ucfirst($tab);
    }

    /**
     * @param array<string,mixed> $in   the posted fields (without _csrf)
     * @param array|null          $user the signed-in user, for messages about them
     */
    public function save(string $tab, array $in, ?array $user = null): array
    {
        unset($in['_csrf']);
        return match ($tab) {
            'general'       => $this->general($in, $user),
            'email'         => $this->email($in),
            'authorization' => $this->authorization($in, $user),
            'permalinks'    => $this->permalinks($in),
            'ai'            => $this->ai($in),
            'reading'       => $this->reading($in, $user),
            'security'      => $this->security($in),
            'search'        => $this->search($in),
            'toolbar'       => $this->toolbar($in),
            default         => isset(self::TABS[$tab]) ? $this->generic($tab, $in, $user) : self::result(false, 'error', 'Unknown settings screen.'),
        };
    }

    private static function result(bool $ok, string $type, string $message): array
    {
        return ['ok' => $ok, 'type' => $type, 'message' => $message];
    }

    /**
     * Reading, Writing, Discussion, SEO, Appearance, Media: the screen's own
     * fields are stored, and nothing else (1.2.97, BH-029: every posted key
     * used to be written into the group, so a crafted POST could add any
     * key). The fields are the ones the screen's form actually has.
     */
    private function generic(string $tab, array $in, ?array $user = null): array
    {
        $allowed = $this->fieldsOf($tab, $user);
        foreach ($in as $key => $val) {
            $key = (string) $key;
            if (!isset($allowed[$key])) continue;
            // booleans arrive as "1"/"0" (each checkbox has a hidden "0" before it)
            $this->settings->set($tab, $key, $val);
        }
        return self::result(true, 'success', self::label($tab) . ' settings saved.');
    }

    /**
     * The names of the fields a settings screen's form has, from the screen
     * as it renders now. If it can't be rendered, only keys the group
     * already has may be changed.
     *
     * @return array<string,true>
     */
    private function fieldsOf(string $tab, ?array $user): array
    {
        try {
            if ($user !== null && !$this->app->has('auth.user')) $this->app->instance('auth.user', $user);
            $page = (new \App\Http\Controllers\Admin\SettingController())->sectionPage($tab);
            $base = preg_quote('/admin/settings/' . $tab, '#');
            if (preg_match('#<form\b[^>]*action="[^"]*' . $base . '"[^>]*>(.*?)</form>#s', $page, $m)
                && preg_match_all('#\bname="([A-Za-z0-9_]+)(?:\[[^"]*\])?"#', $m[1], $names)) {
                $out = array_fill_keys($names[1], true);
                unset($out['_csrf']);
                if ($out !== []) return $out;
            }
        } catch (\Throwable) {}
        try {
            return array_fill_keys(array_map('strval', array_keys((array) $this->settings->getGroup($tab))), true);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Every setting a Settings screen shows, with the value it shows (1.4.0,
     * BH-8): stored values and, for fields never saved, the default the
     * screen falls back to. Read from the screen as it renders, so it can't
     * drift from what a person sees. Passwords and list fields are left out.
     *
     * @return array<string,string> name => value; [] when the tab has no screen
     */
    public function screenValues(string $tab, ?array $user = null): array
    {
        if (!isset(self::TABS[$tab])) return [];
        try {
            if ($user !== null && !$this->app->has('auth.user')) $this->app->instance('auth.user', $user);
            $page = (new \App\Http\Controllers\Admin\SettingController())->sectionPage($tab);
        } catch (\Throwable) {
            return [];
        }
        $base = preg_quote('/admin/settings/' . $tab, '#');
        if (!preg_match('#<form\b[^>]*action="[^"]*' . $base . '"[^>]*>.*?</form>#s', $page, $m)) return [];
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $m[0] . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $out = [];
        foreach ($dom->getElementsByTagName('input') as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $name === '_csrf' || str_contains($name, '[')) continue;
            $type = strtolower($el->getAttribute('type') ?: 'text');
            if ($type === 'password' || $type === 'file' || $type === 'submit' || $type === 'button') continue;
            if ($type === 'checkbox' || $type === 'radio') {
                if ($el->hasAttribute('checked')) $out[$name] = $el->getAttribute('value') !== '' ? $el->getAttribute('value') : '1';
                elseif ($type === 'checkbox' && !isset($out[$name])) $out[$name] = '0';
                continue;
            }
            // A hidden "0" before a checkbox is the off value; the box decides.
            if ($type === 'hidden' && isset($out[$name])) continue;
            $out[$name] = $el->getAttribute('value');
        }
        foreach ($dom->getElementsByTagName('select') as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || str_contains($name, '[')) continue;
            $val = null;
            foreach ($el->getElementsByTagName('option') as $o) {
                if ($val === null) $val = $o->getAttribute('value');
                if ($o->hasAttribute('selected')) { $val = $o->getAttribute('value'); break; }
            }
            $out[$name] = (string) $val;
        }
        foreach ($dom->getElementsByTagName('textarea') as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || str_contains($name, '[')) continue;
            $out[$name] = $el->textContent;
        }
        return $out;
    }

    /** Security (1.2.90): HSTS and the Content-Security-Policy mode; nothing else is stored. */
    private function security(array $in): array
    {
        $s = $this->settings;
        $g = SecurityHeaders::GROUP;
        $mode = (string) ($in['csp_mode'] ?? 'report');
        if (!in_array($mode, SecurityHeaders::MODES, true)) return self::result(false, 'error', 'Choose Off, Report only or Enforce for the Content-Security-Policy.');
        $age = (int) ($in['hsts_max_age'] ?? 31536000);
        if (!isset(SecurityHeaders::HSTS_AGES[$age])) return self::result(false, 'error', 'Choose one of the listed HSTS durations.');
        $s->set($g, 'hsts', !empty($in['hsts']) ? '1' : '0');
        $s->set($g, 'hsts_max_age', (string) $age);
        $s->set($g, 'hsts_subdomains', !empty($in['hsts_subdomains']) ? '1' : '0');
        $s->set($g, 'hsts_preload', !empty($in['hsts_preload']) && !empty($in['hsts_subdomains']) && $age >= 31536000 ? '1' : '0');
        $s->set($g, 'csp_mode', $mode);
        $note = !empty($in['hsts_preload']) && (empty($in['hsts_subdomains']) || $age < 31536000)
            ? ' Preload was left off: it needs "Include subdomains" and at least one year.' : '';
        return self::result(true, $note === '' ? 'success' : 'error', 'Security settings saved.' . $note);
    }

    /** Search (1.2.92): what site search covers and its order; only known types and sources are stored. */
    private function search(array $in): array
    {
        $site = new \App\Core\Search\SiteSearch($this->app);
        $sort = (string) ($in['site_sort'] ?? 'relevance');
        if (!in_array($sort, \App\Core\Search\SiteSearch::SORTS, true)) return self::result(false, 'error', 'Choose an order from the list.');
        $types = [];
        foreach (array_keys($site->availableTypes()) as $t) {
            if (!empty(((array) ($in['site_type'] ?? []))[$t])) $types[] = $t;
        }
        $off = [];
        foreach (array_keys($site->appSources()) as $id) {
            if (empty(((array) ($in['site_source'] ?? []))[$id])) $off[] = $id;
        }
        $g = \App\Core\Search\SiteSearch::GROUP;
        $this->settings->set($g, 'site_types', $types);
        $this->settings->set($g, 'site_sources_off', $off);
        $this->settings->set($g, 'site_sort', $sort);
        return self::result(true, $types === [] ? 'error' : 'success',
            'Search settings saved.' . ($types === [] ? ' No content type is searched now: the search page finds only what apps add.' : ''));
    }

    /**
     * Admin bar (1.2.96): every value is checked against its list of options
     * (AdminBarSettings::clean()); roles must exist. Nothing else is stored.
     */
    private function toolbar(array $in): array
    {
        $known = array_keys($this->app->make(AccessControl::class)->roles());
        $roles = array_values(array_intersect(array_keys(array_filter((array) ($in['roles'] ?? []))), $known));
        $options = array_keys(array_filter((array) ($in['user_options'] ?? [])));
        foreach (['mode' => \App\Core\AdminBar\AdminBarSettings::MODES, 'position' => \App\Core\AdminBar\AdminBarSettings::POSITIONS,
                  'mobile' => \App\Core\AdminBar\AdminBarSettings::MOBILE, 'color' => \App\Core\AdminBar\AdminBarSettings::COLORS] as $k => $opts) {
            if (isset($in[$k]) && !isset($opts[(string) $in[$k]])) return self::result(false, 'error', 'Choose one of the listed options.');
        }
        $clean = \App\Core\AdminBar\AdminBarSettings::clean(['roles' => $roles, 'user_options' => $options] + array_diff_key($in, ['roles' => 1, 'user_options' => 1]));
        foreach ($clean as $k => $v) {
            $this->settings->set(\App\Core\AdminBar\AdminBarSettings::GROUP, $k, is_bool($v) ? ($v ? '1' : '0') : (is_array($v) ? $v : (string) $v));
        }
        try { $this->app->make(\App\Core\AdminBar\AdminBarSettings::class)->flush(); } catch (\Throwable) {}
        $note = !$clean['enabled'] ? ' The admin bar is now off for everyone.'
            : ($clean['roles'] === [] ? '' : ' Only the chosen roles see it.');
        return self::result(true, 'success', 'Admin bar settings saved.' . $note);
    }

    /** Reading: the search and view-count options (1.2.76) are checked first. */
    private function reading(array $in, ?array $user = null): array
    {
        if (isset($in['search_mode']) && !in_array((string) $in['search_mode'], ['auto', 'like'], true)) {
            return self::result(false, 'error', 'Choose a search method from the list.');
        }
        if (isset($in['search_rate_limit'])) {
            $n = filter_var($in['search_rate_limit'], FILTER_VALIDATE_INT);
            if ($n === false || $n < 0 || $n > 1000) {
                return self::result(false, 'error', 'Searches per minute must be a whole number from 0 (no limit) to 1000.');
            }
            $in['search_rate_limit'] = (string) $n;
        }
        if (isset($in['view_counting']) && !in_array((string) $in['view_counting'], ['buffered', 'direct', 'off'], true)) {
            return self::result(false, 'error', 'Choose how page views are counted from the list.');
        }
        return $this->generic('reading', $in, $user);
    }

    private function general(array $in, ?array $user = null): array
    {
        // Administration email (1.2.66): validated, written to .env too, and —
        // when it was your own account's address and you ask — your account
        // changes with it, through the same protected change as My Profile.
        // The two helper fields are never stored as settings.
        $wantAccount = !empty($in['admin_email_account']);
        $password = (string) ($in['admin_email_password'] ?? '');
        unset($in['admin_email_account'], $in['admin_email_password']);
        $adminEmail = new AdminEmailService($this->app);
        $oldAdmin = $adminEmail->current();
        $newAdmin = null;
        if (array_key_exists('admin_email', $in)) {
            $newAdmin = strtolower(trim((string) $in['admin_email']));
            // Checked when it changes; an address saved before (admin@localhost
            // on a test install) must not stop the rest of the screen saving.
            if ($newAdmin !== $oldAdmin && !filter_var($newAdmin, FILTER_VALIDATE_EMAIL)) {
                return self::result(false, 'error', 'Enter a valid administration email address.');
            }
            $in['admin_email'] = $newAdmin;
        }
        $adminChanged = $newAdmin !== null && $newAdmin !== $oldAdmin;

        // The timezone used to be a free-text field that nothing read. It is a
        // list now; anything not in it is refused rather than stored.
        $tz = $in['timezone'] ?? null;
        if ($tz !== null && !\App\Core\Time::isValidTimezone((string) $tz)) {
            return self::result(false, 'error', 'Choose a timezone from the list.');
        }
        foreach (['date_format', 'time_format'] as $k) {
            $v = $in[$k] ?? null;
            if ($v !== null && (!is_string($v) || $v === '' || strlen($v) > 40 || preg_match('/[<>"\'\\\\]/', $v))) {
                return self::result(false, 'error', 'That date or time format is not allowed.');
            }
        }
        $wk = $in['week_starts_on'] ?? null;
        if ($wk !== null && !in_array((string) $wk, ['0', '1', '2', '3', '4', '5', '6'], true)) {
            return self::result(false, 'error', 'Pick a day for the start of the week.');
        }
        // Your account first: a wrong password must leave everything unsaved.
        $accountNote = '';
        if ($adminChanged && $wantAccount && is_array($user) && isset($user['id'])
            && strtolower((string) ($user['email'] ?? '')) === $oldAdmin) {
            $r = $adminEmail->changeOwnAccount($user, $newAdmin, $password);
            if ($r['status'] === 'error') {
                return self::result(false, 'error', $r['message']);
            }
            $accountNote = $r['message'];
        }
        $res = $this->generic('general', $in, $user);
        \App\Core\Time::reset();
        // .env follows the setting; this also repairs a site whose setting was
        // changed before 1.2.66, the next time General is saved.
        $envBehind = $newAdmin !== null && filter_var($newAdmin, FILTER_VALIDATE_EMAIL)
            && strtolower(trim((string) (\App\Core\Env::get(AdminEmailService::ENV_KEY, '') ?? ''))) !== $newAdmin;
        if ($adminChanged || $envBehind) {
            $notes = [];
            if ($accountNote !== '') $notes[] = $accountNote;
            if (!$adminEmail->writeEnv($newAdmin)) {
                $notes[] = 'ADMIN_EMAIL in .env could not be updated (the file is not writable); it is only the default used before this setting exists.';
            }
            if ($notes) {
                $res = self::result(true, 'success', $res['message'] . ' ' . implode(' ', $notes));
            }
        }
        return $res;
    }

    /**
     * Only known keys are stored. An empty From Email becomes noreply@ the
     * site's domain, and a malformed one is refused rather than saved.
     */
    private function email(array $in): array
    {
        $from = trim((string) ($in['from_email'] ?? ''));
        if ($from === '') {
            $from = Mailer::defaultFrom();
        } elseif (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return self::result(false, 'error', 'From Email is not a valid email address. Nothing was saved.');
        }
        $driver = (string) ($in['driver'] ?? 'mail') === 'smtp' ? 'smtp' : 'mail';
        $enc = (string) ($in['smtp_encryption'] ?? 'tls');
        if (!in_array($enc, ['tls', 'ssl', 'none'], true)) $enc = 'tls';
        $port = (int) ($in['smtp_port'] ?? 587);
        if ($port < 1 || $port > 65535) $port = 587;

        $s = $this->settings;
        $s->set('email', 'from_email', $from);
        // The From Name follows the site name unless something else is typed,
        // so renaming the site later also renames the sender.
        $name = trim(str_replace(["\r", "\n"], ' ', (string) ($in['from_name'] ?? '')));
        if ($name === trim((string) $s->get('general', 'site_title', ''))) $name = '';
        $s->set('email', 'from_name', $name);
        $s->set('email', 'driver', $driver);
        $s->set('email', 'smtp_host', trim((string) ($in['smtp_host'] ?? '')));
        $s->set('email', 'smtp_port', (string) $port);
        $s->set('email', 'smtp_encryption', $enc);
        $s->set('email', 'smtp_username', trim((string) ($in['smtp_username'] ?? '')));
        // A blank password field keeps the saved one (it is never shown).
        if ((string) ($in['smtp_password'] ?? '') !== '') $s->set('email', 'smtp_password', (string) $in['smtp_password']);
        if (!empty($in['smtp_password_clear'])) $s->set('email', 'smtp_password', '');

        return self::result(true, 'success', 'Email settings saved. Emails are sent from ' . $from . '.');
    }

    /**
     * Authentication: only known keys are stored, numbers are clamped and the
     * registration role can never be an administrator role.
     */
    private function authorization(array $in, ?array $user): array
    {
        $s = $this->settings;
        foreach (['allow_registration', 'remember_me', 'honeypot', 'welcome_email', 'otp_enabled'] as $k) {
            $s->set('authorization', $k, !empty($in[$k]) ? '1' : '0');
        }
        $clamp = static fn($v, int $lo, int $hi, int $def): string => (string) max($lo, min($hi, is_numeric($v) ? (int) $v : $def));
        $s->set('authorization', 'login_attempt_limit', $clamp($in['login_attempt_limit'] ?? 3, 1, 10, 3));
        $s->set('authorization', 'account_attempt_limit', $clamp($in['account_attempt_limit'] ?? 10, 3, 100, 10));
        $s->set('authorization', 'captcha_fail_limit', $clamp($in['captcha_fail_limit'] ?? 3, 1, 10, 3));
        $s->set('authorization', 'lockout_after', $clamp($in['lockout_after'] ?? 10, 3, 50, 10));
        $s->set('authorization', 'lockout_minutes', $clamp($in['lockout_minutes'] ?? 15, 1, 1440, 15));
        $s->set('authorization', 'default_role',
            \App\Http\Controllers\Admin\AuthController::registrationRole($this->app, (string) ($in['default_role'] ?? 'subscriber')));

        $policy = (string) ($in['two_factor'] ?? 'optional');
        if (!in_array($policy, TwoFactorService::POLICIES, true)) $policy = 'optional';
        $previous = $this->app->make(TwoFactorService::class)->policy();
        $s->set('authorization', 'two_factor', $policy);
        // Requiring codes for more people: their "keep me signed in" cookies
        // were issued without a code, so they end, and the next sign-in asks.
        $rank = array_flip(TwoFactorService::POLICIES);
        if ($rank[$policy] > $rank[$previous] && in_array($policy, ['admins', 'all'], true)) {
            try {
                $db = $this->app->make(\App\Core\Database::class);
                if ($policy === 'all') {
                    $db->execute('DELETE FROM {auth_remember_tokens}');
                } else {
                    $db->execute("DELETE FROM {auth_remember_tokens} WHERE user_id IN (SELECT id FROM {users} WHERE role IN ('admin', 'super_admin'))");
                }
            } catch (\Throwable) {}
        }
        $s->set('authorization', 'two_factor_trust_days', $clamp($in['two_factor_trust_days'] ?? 30, 0, 90, 30));

        $msg = 'Authentication settings saved.';
        if ($user && in_array($policy, ['admins', 'all'], true) && empty(TwoFactorService::security($user)['two_factor'])) {
            $msg .= ' From your next sign-in you will be asked for a code emailed to '
                . \App\Http\Controllers\Admin\AuthController::maskEmail((string) ($user['email'] ?? ''))
                . ' — make sure the site can send email (Settings › Email › Send test).';
        }
        return self::result(true, 'success', $msg);
    }

    /**
     * Saves the settings, then writes the canonical-URL rules into .htaccess.
     * The settings are stored first and separately: if the file cannot be
     * written — no .htaccess, wrong permissions, nginx — the preference is
     * still recorded and the screen can show the block to paste by hand.
     */
    private function permalinks(array $in): array
    {
        $this->settings->set('permalinks', 'structure', (string) ($in['structure'] ?? 'pretty'));
        // The site address is changed only when it is sent (1.4.0), so a
        // call that sets the structure alone (MCP update_settings) leaves it
        // be. The screen always sends both (the HTTPS switch sends 0 when off).
        if (array_key_exists('canonical_host', $in) || array_key_exists('force_https', $in)) {
            $r = $this->siteAddress($in);
            return self::result(true, $r['type'], 'Permalink settings saved. ' . $r['message']);
        }
        return self::result(true, 'success', 'Permalink settings saved.');
    }

    /** Store www/HTTPS, write the server rules (auto mode), check the address. */
    private function siteAddress(array $in): array
    {
        $host = (string) ($in['canonical_host'] ?? $this->settings->get('permalinks', 'canonical_host', 'none'));
        if (!in_array($host, ['none', 'www', 'root'], true)) $host = 'none';
        $https = array_key_exists('force_https', $in) ? !empty($in['force_https']) : (bool) $this->settings->get('permalinks', 'force_https', false);
        $this->settings->set('permalinks', 'canonical_host', $host);
        $this->settings->set('permalinks', 'force_https', $https);

        // Check the preferred address first (1.3.2; first since 1.4.3, BH-37): the
        // server rules name the host only once it is verified to serve this
        // site, and Basehim redirects other hosts to it in PHP only then.
        $check = null;
        try { $check = \App\Services\CanonicalHost::verify(); } catch (\Throwable) {}

        /** @var HtaccessService $ht */
        $ht = $this->app->make(HtaccessService::class);
        $mode = (string) $this->settings->get('redirects', 'server_rules', 'auto');
        $msg = '';
        $type = 'success';
        if ($mode === 'auto') {
            // Fetched afterwards: redirect rules are exactly the kind of change
            // that can take a site down, so the site is checked before the
            // operator is told everything went well.
            $scheme = \App\Core\Request::serverIsSecure() ? 'https' : 'http';
            $verify = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . (defined('BASEHIM_BASE') ? BASEHIM_BASE : '') . '/';
            $result = $ht->apply($host, $https, filter_var($verify, FILTER_VALIDATE_URL) ? $verify : null);
            $msg = $result['message'];
            if (!$result['ok']) { $type = 'error'; $msg = 'The .htaccess file was not changed: ' . $msg; }
        } else {
            $msg = $mode === 'manual'
                ? '.htaccess is left alone (a redirect app set "show the rules"): copy them from this page.'
                : 'Server rules are off (set by a redirect app): Basehim redirects in PHP only.';
        }

        if ($host !== 'none' && ($check['state'] ?? '') === 'failed') {
            $msg .= ' The preferred address could not be verified, so Basehim is not redirecting other hosts to it yet: ' . ($check['detail'] ?? '');
            if ($type === 'success') $type = 'warning';
        }
        return ['type' => $type, 'message' => trim($msg)];
    }

    /**
     * AI agent accessibility: unchecked boxes are stored as off, numbers are
     * clamped, the origin-trial token keeps only token characters, and custom
     * catalog entries must be valid JSON or they are not saved.
     */
    private function ai(array $in): array
    {
        $s = $this->settings;
        $flags = ['enabled', 'robots_enabled', 'llms_enabled', 'llms_pages', 'llms_categories', 'llms_full', 'catalog_enabled',
                  'webmcp_enabled', 'webmcp_forms', 'webmcp_comments', 'tool_recent', 'tool_categories', 'jsonld_website', 'robots_agentmap'];
        foreach ($flags as $k) $s->set('ai', $k, !empty($in[$k]) ? '1' : '0');
        foreach (['ai_training', 'ai_search', 'ai_user'] as $k) $s->set('ai', $k, (($in[$k] ?? 'allow') === 'block') ? 'block' : 'allow');
        $s->set('ai', 'llms_posts', (string) max(0, min(500, (int) ($in['llms_posts'] ?? 30))));
        $s->set('ai', 'llms_full_limit', (string) max(1, min(500, (int) ($in['llms_full_limit'] ?? 50))));
        $clip = static fn($v, int $max) => mb_substr(str_replace("\r", '', trim((string) $v)), 0, $max);
        $s->set('ai', 'llms_intro', $clip($in['llms_intro'] ?? '', 4000));
        $s->set('ai', 'llms_extra', $clip($in['llms_extra'] ?? '', 20000));
        $s->set('ai', 'catalog_queries', $clip($in['catalog_queries'] ?? '', 2000));
        $s->set('ai', 'webmcp_token', preg_replace('/[^A-Za-z0-9+\/=]/', '', (string) ($in['webmcp_token'] ?? '')) ?? '');
        $s->set('seo', 'robots_txt', $clip($in['robots_rules'] ?? '', 20000));

        $extra = trim((string) ($in['catalog_extra'] ?? ''));
        $message = 'AI agent settings saved.';
        $type = 'success';
        if ($extra === '') {
            $s->set('ai', 'catalog_extra', '');
        } else {
            $decoded = json_decode($extra, true);
            if (!is_array($decoded)) {
                $type = 'error';
                $message = 'Settings saved, except the extra catalog entries: they are not valid JSON (' . json_last_error_msg() . '). The previous entries were kept.';
            } else {
                /** @var AiAccessService $agents */
                $agents = $this->app->make(AiAccessService::class);
                $list = array_is_list($decoded) ? $decoded : [$decoded];
                $bad = 0;
                foreach ($list as $entry) if (!is_array($entry) || $agents->normalizeEntry($entry) === null) $bad++;
                $s->set('ai', 'catalog_extra', json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                if ($bad) {
                    $type = 'error';
                    $message = 'Settings saved. ' . $bad . ' of the extra catalog entries ' . ($bad === 1 ? 'is' : 'are')
                        . ' not valid ARD entries and will be left out: each needs an identifier like urn:air:' . $agents->publisher()
                        . ':namespace:name, a displayName, a type, and exactly one of url or data.';
                }
            }
        }
        try { $this->app->make(AiAccessService::class)->reset(); } catch (\Throwable) {}
        return self::result(true, $type, $message);
    }
}
