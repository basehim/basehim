<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Writes the canonical-URL redirect rules into the site's .htaccess.
 *
 * ── Why this is more careful than it looks ──────────────────────────────────
 *
 * .htaccess is the one file that can make a site unreachable while also taking
 * away the admin screen you would use to fix it. A bad rule here is not a bug
 * report, it is a support call and an FTP client. So:
 *
 *   - the rules live between two markers and nothing outside them is touched,
 *     so hand-written rules and whatever the host added survive;
 *   - the file is written atomically through a temporary file and a rename, so
 *     a failure halfway through cannot leave a half-written .htaccess;
 *   - a timestamped backup is kept before every write;
 *   - after writing, the site is fetched over HTTP. If it does not answer, the
 *     backup goes straight back — the operator never sees a broken site.
 *
 * The HTTPS rule is also written to defer to a proxy: `%{HTTPS} off` alone is
 * wrong behind a load balancer or Cloudflare, where the connection to Apache is
 * genuinely plain HTTP and the redirect loops forever.
 */
final class HtaccessService
{
    private const BEGIN = '# BEGIN Basehim canonical URL';
    private const END   = '# END Basehim canonical URL';

    public function __construct(
        private SettingService $settings,
        private ?\App\Core\Logger $logger = null
    ) {}

    public function path(): string
    {
        return rtrim(BASEHIM_ROOT, '/') . '/.htaccess';
    }

    /** Is the file there and writable? Shown on the settings screen. */
    public function status(): array
    {
        $p = $this->path();
        return [
            'path'     => $p,
            'exists'   => is_file($p),
            'writable' => is_file($p) ? is_writable($p) : is_writable(dirname($p)),
            'managed'  => is_file($p) && str_contains((string) @file_get_contents($p), self::BEGIN),
        ];
    }

    /**
     * Build the rules for the chosen preferences.
     *
     * 1.4.0: one hop. The canonical host is written in literally (from
     * APP_URL and the www choice, CanonicalOrigin::compute()), so "any host
     * that isn't it" covers cPanel aliases, the server's IP and two-part
     * names (example.com.pk) alike, and both rules send the visitor straight
     * to the final address: http://example.com/x is one 301 to
     * https://www.example.com/x, not two. ACME challenges are never
     * redirected, so certificates keep renewing.
     *
     * Without a public APP_URL host (a local copy, a port) the older generic
     * rules are written instead.
     *
     * Returns '' when nothing is wanted, which is how the block gets removed.
     */
    public function buildBlock(string $host, bool $forceHttps): string
    {
        $host = strtolower(trim($host));
        $wantWww    = $host === 'www';
        $wantNoWww  = $host === 'root';
        if (!$forceHttps && !$wantWww && !$wantNoWww) return '';

        $app = '';
        try { $app = (string) (\App\Core\Env::get('APP_URL', '') ?? ''); } catch (\Throwable) {}
        $c = CanonicalOrigin::compute($app, $host, $forceHttps);
        // The host is written in only once Basehim has fetched it and found
        // this install there (CanonicalHost::verify()). A literal rule sends
        // every other host to it, so a stale APP_URL (a staging or cPanel
        // temporary address left after a move) would send the whole live
        // site away. Until then, the generic rules: they only add or remove
        // www and switch to HTTPS on whatever host was asked for.
        if ($c['host'] !== null && self::hostVerified((string) $c['host'])) {
            return $this->literalBlock((string) $c['host'], (string) $c['scheme'], $wantWww || $wantNoWww, $forceHttps);
        }
        return $this->genericBlock($wantWww, $wantNoWww, $forceHttps);
    }

    /** Has the address check (Settings → Permalinks) passed for exactly this host? */
    private static function hostVerified(string $host): bool
    {
        try {
            $chk = CanonicalOrigin::check();
            return ($chk['state'] ?? '') === 'ok' && strtolower((string) ($chk['host'] ?? '')) === strtolower($host);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The 1.4.0 rules: the canonical host written in, every variant one hop. */
    private function literalBlock(string $canonical, string $scheme, bool $hostRule, bool $forceHttps): string
    {
        $q = preg_quote($canonical, null);
        $target = $scheme . '://' . $canonical . '%{REQUEST_URI}';
        $allow = (string) $this->settings->get('redirects', 'other_hosts', 'redirect') === 'allow';
        $bare = preg_replace('/^www\./', '', $canonical) ?? $canonical;

        $lines = [self::BEGIN,
            '# Managed by Basehim (Settings → Permalinks). Anything written between these',
            '# markers is replaced when those settings are saved; rules outside them are',
            '# never touched.',
            '<IfModule mod_rewrite.c>',
            '    RewriteEngine On',
            '    # Certificates renew over plain HTTP on any host: never redirected.',
            '    RewriteRule ^\.well-known/acme-challenge/ - [L]',
            ''];
        if ($hostRule) {
            if ($allow) {
                $lines[] = '    # The other form of this name (www / bare): straight to the final address.';
                $lines[] = '    RewriteCond %{HTTP_HOST} !^' . $q . '$ [NC]';
                $lines[] = '    RewriteCond %{HTTP_HOST} ^(www\.)?' . preg_quote($bare, null) . '$ [NC]';
            } else {
                $lines[] = '    # Any host that is not ' . $canonical . ' (the bare or www form, a hosting';
                $lines[] = '    # alias, the server\'s IP): straight to the final address.';
                $lines[] = '    RewriteCond %{HTTP_HOST} !^' . $q . '$ [NC]';
            }
            $lines[] = '    RewriteRule ^ ' . $target . ' [R=301,L,NE]';
            $lines[] = '';
        }
        if ($forceHttps) {
            $lines[] = '    # Plain HTTP (and not HTTPS behind a proxy): the same final address.';
            $lines[] = '    RewriteCond %{HTTPS} !=on';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-Proto} !=https';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-SSL} !=on';
            $lines[] = '    RewriteRule ^ ' . ($hostRule ? 'https://' . $canonical . '%{REQUEST_URI}' : 'https://%{HTTP_HOST}%{REQUEST_URI}') . ' [R=301,L,NE]';
        }
        $lines[] = '</IfModule>';
        $lines[] = self::END;
        return implode("\n", $lines);
    }

    /** Before 1.4.0, and still without a public APP_URL: rules that read the host. */
    private function genericBlock(bool $wantWww, bool $wantNoWww, bool $forceHttps): string
    {
        $lines = [];
        $lines[] = self::BEGIN;
        $lines[] = '# Managed by Basehim. Edit Settings → Permalinks rather than this block:';
        $lines[] = '# anything written here is replaced when those are saved.';
        $lines[] = '# Rules outside the BEGIN/END markers are never touched.';
        $lines[] = '';
        if ($wantWww || $wantNoWww) {
            $lines[] = '<IfModule mod_rewrite.c>';
            $lines[] = '    RewriteEngine On';
            $lines[] = '    RewriteRule ^ - [E=BH_PROTO:http]';
            $lines[] = '    RewriteCond %{HTTPS} =on [OR]';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-Proto} =https [OR]';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-SSL} =on';
            $lines[] = '    RewriteRule ^ - [E=BH_PROTO:https]';
            $lines[] = '</IfModule>';
            $lines[] = '';
        }
        $lines[] = '<IfModule mod_rewrite.c>';
        $lines[] = '    RewriteEngine On';
        $lines[] = '    RewriteRule ^\.well-known/acme-challenge/ - [L]';
        if ($forceHttps) {
            $lines[] = '    RewriteCond %{HTTPS} !=on';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-Proto} !=https';
            $lines[] = '    RewriteCond %{HTTP:X-Forwarded-SSL} !=on';
            $lines[] = '    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]';
        }
        if ($wantWww) {
            $lines[] = '    RewriteCond %{HTTP_HOST} !^www\\. [NC]';
            $lines[] = '    RewriteCond %{HTTP_HOST} ^[^.]+\\.[^.]+$ [NC]';
            $lines[] = '    RewriteCond %{HTTP_HOST} !^localhost [NC]';
            $lines[] = '    RewriteCond %{HTTP_HOST} !^\\d+\\.\\d+\\.\\d+\\.\\d+$';
            $lines[] = '    RewriteRule ^ %{ENV:BH_PROTO}://www.%{HTTP_HOST}%{REQUEST_URI} [R=301,L]';
        }
        if ($wantNoWww) {
            $lines[] = '    RewriteCond %{HTTP_HOST} ^www\\.(.+)$ [NC]';
            $lines[] = '    RewriteRule ^ %{ENV:BH_PROTO}://%1%{REQUEST_URI} [R=301,L]';
        }
        $lines[] = '</IfModule>';
        $lines[] = self::END;
        return implode("\n", $lines);
    }

    /**
     * Once after the 1.4.0 update (RedirectMaintenance): rewrite Basehim's
     * block in the new one-hop form, when the site has one and the file can
     * be written. Same safety as apply(): backup, atomic write, probe,
     * restore on failure. Lines outside the markers are never moved.
     *
     * @return string 'updated' | 'already' | 'none' (no rules wanted) | 'manual' | 'unwritable' | 'failed'
     */
    public function upgrade(): string
    {
        $mode = (string) $this->settings->get('redirects', 'server_rules', 'auto');
        if ($mode !== 'auto') return 'manual';
        $pref = (string) $this->settings->get('permalinks', 'canonical_host', 'none');
        $https = (bool) $this->settings->get('permalinks', 'force_https', false);
        if ($this->buildBlock($pref, $https) === '') return 'none';
        $st = $this->status();
        if (!$st['exists'] || !$st['writable']) return 'unwritable';
        if ($this->drift($pref, $https)['state'] === 'in_sync') return 'already';
        // Checked through the address the administrator is using right now:
        // that is the host the new rules could send away. (The configured
        // origin proves nothing: rules never redirect it to itself.)
        $scheme = \App\Core\Request::serverIsSecure() ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $verify = $host !== '' ? $scheme . '://' . $host . (defined('BASEHIM_BASE') ? BASEHIM_BASE : '') . '/' : null;
        if ($verify !== null && !filter_var($verify, FILTER_VALIDATE_URL)) $verify = null;
        $r = $this->apply($pref, $https, $verify);
        return $r['ok'] ? 'updated' : 'failed';
    }

    /**
     * Safety net (1.4.3, BH-37): a block that sends every host to a named address
     * which the address check has not confirmed is replaced with the
     * generic rules. 1.4.0 to 1.4.2 could write the APP_URL host before checking it
     * (BH-37), so a site whose APP_URL still named a staging or temporary
     * address sent its visitors there. Runs on administrators' admin views
     * and daily; cheap when nothing is wrong (one file read).
     *
     * @return string ok | repaired | failed | skipped
     */
    public function repairUnverified(): string
    {
        if ((string) $this->settings->get('redirects', 'server_rules', 'auto') !== 'auto') return 'skipped';
        $path = $this->path();
        if (!is_file($path)) return 'skipped';
        $content = (string) @file_get_contents($path);
        if (!preg_match('/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '/s', $content, $m)) return 'ok';
        if (!preg_match_all('#RewriteRule \^ https?://([a-z0-9.\-\[\]:]+)%\{REQUEST_URI\}#i', $m[0], $hosts)) return 'ok';
        foreach (array_unique(array_map('strtolower', $hosts[1])) as $h) {
            if (self::hostVerified($h)) continue;
            if (!is_writable($path)) return 'failed';
            $scheme = \App\Core\Request::serverIsSecure() ? 'https' : 'http';
            $reqHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $verify = $reqHost !== '' ? $scheme . '://' . $reqHost . (defined('BASEHIM_BASE') ? BASEHIM_BASE : '') . '/' : null;
            if ($verify !== null && !filter_var($verify, FILTER_VALIDATE_URL)) $verify = null;
            $r = $this->apply((string) $this->settings->get('permalinks', 'canonical_host', 'none'),
                (bool) $this->settings->get('permalinks', 'force_https', false), $verify);
            $this->log('.htaccess named ' . $h . ', which the address check has not confirmed; replaced with the generic rules: ' . $r['message']);
            return $r['ok'] ? 'repaired' : 'failed';
        }
        return 'ok';
    }

    /**
     * Write the block into .htaccess, replacing any previous one.
     *
     * @return array{ok:bool, message:string, backup:?string}
     */
    public function apply(string $host, bool $forceHttps, ?string $verifyUrl = null): array
    {
        $path = $this->path();

        if (!is_file($path)) {
            return ['ok' => false, 'backup' => null, 'message' =>
                'There is no .htaccess at the site root, so these rules cannot be written. '
              . 'This is normal on nginx, where the equivalent belongs in the server config.'];
        }
        if (!is_writable($path)) {
            return ['ok' => false, 'backup' => null, 'message' =>
                'The .htaccess file is not writable. Give it write permission, or paste the '
              . 'rules in by hand using the copy below.'];
        }

        $current = (string) file_get_contents($path);
        $block   = $this->buildBlock($host, $forceHttps);
        $updated = $this->replaceBlock($current, $block);

        if ($updated === $current) {
            return ['ok' => true, 'backup' => null, 'message' => 'No change was needed.'];
        }

        // Keep a copy before touching anything.
        $backup = $path . '.bak-' . date('Ymd-His');
        if (!@copy($path, $backup)) {
            return ['ok' => false, 'backup' => null, 'message' =>
                'Could not write a backup beside .htaccess, so nothing has been changed.'];
        }

        /*
         * Write through a temporary file and rename. A partial write to a live
         * .htaccess is a 500 on every request including the admin, and rename
         * is atomic on the same filesystem — the file is either the old one or
         * the new one, never half of each.
         */
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $updated) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            return ['ok' => false, 'backup' => $backup, 'message' =>
                'Could not write .htaccess. The original is untouched.'];
        }

        // Prove the site still answers. If it does not, put the backup back
        // before the operator discovers it the hard way.
        if ($verifyUrl !== null) {
            $code = $this->probe($verifyUrl);
            if ($code === 0 || $code >= 500) {
                @copy($backup, $path);
                return ['ok' => false, 'backup' => $backup, 'message' =>
                    'The new rules stopped the site responding (' . ($code ?: 'no response')
                  . '), so the previous .htaccess has been restored. Your host may not allow '
                  . 'these directives.'];
            }
        }

        $this->log('canonical URL rules written to .htaccess (' . $host . ', https='
            . ($forceHttps ? 'on' : 'off') . ')');

        return ['ok' => true, 'backup' => $backup, 'message' =>
            $block === '' ? 'The redirect rules were removed.' : 'The redirect rules were saved.'];
    }

    /**
     * Do the rules in .htaccess still match the saved choice? (1.3.2)
     *
     * Settings are saved first and the file written second, and nothing read
     * the file back afterwards: a block removed by hand, by a host's panel or
     * by a manual upload of a release left the screen saying "with www"
     * while every host served the site. Now the screen and System → Health
     * say so.
     *
     * state: in_sync | missing (rules wanted, no block) | different (block
     * differs from what the choice writes) | stale (no rules wanted, a block
     * is there) | none (nothing wanted, nothing there) | no_file.
     *
     * @return array{state:string, expected:string, present:string}
     */
    public function drift(string $host, bool $forceHttps): array
    {
        $expected = $this->buildBlock($host, $forceHttps);
        $path = $this->path();
        if (!is_file($path)) {
            return ['state' => $expected === '' ? 'none' : 'no_file', 'expected' => $expected, 'present' => ''];
        }
        $content = (string) @file_get_contents($path);
        $present = '';
        if (preg_match('/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '/s', $content, $m)) {
            $present = $m[0];
        }
        $norm = static fn(string $t): string => trim((string) preg_replace('/[ \t]+$/m', '', str_replace("\r\n", "\n", $t)));
        $state = match (true) {
            $expected === '' && $present === '' => 'none',
            $expected === ''                    => 'stale',
            $present === ''                     => 'missing',
            $norm($expected) === $norm($present) => 'in_sync',
            default                             => 'different',
        };
        return ['state' => $state, 'expected' => $expected, 'present' => $present];
    }

    /** Swap the managed block, leaving everything else exactly as it was. */
    private function replaceBlock(string $content, string $block): string
    {
        $pattern = '/\n?' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\n?/s';

        if (preg_match($pattern, $content)) {
            return $block === ''
                ? (string) preg_replace($pattern, "\n", $content)
                : (string) preg_replace($pattern, "\n" . $block . "\n", $content);
        }

        if ($block === '') return $content;

        /*
         * A new block goes at the very top. Apache applies rewrite rules in
         * order, and the existing front-controller rule ends with [L] and sends
         * everything to index.php — a redirect placed after it would never be
         * reached.
         */
        return $block . "\n\n" . ltrim($content, "\n");
    }

    // ── Early rules (1.4.0) ──────────────────────────────────────────────────

    private const EARLY_BEGIN = '# BEGIN Basehim early rules';
    private const EARLY_END   = '# END Basehim early rules';

    /**
     * Redirect rules that sit below Basehim's front controller and so never
     * run: cPanel's Domains → Redirects appends its rules at the end of the
     * file, after `RewriteRule ^(.*)$ index.php [QSA,L]`.
     *
     * @return list<array{line:int, text:string}> each rule with the RewriteCond lines above it
     */
    public function strandedRules(?string $content = null): array
    {
        $content ??= is_file($this->path()) ? (string) @file_get_contents($this->path()) : '';
        $lines = preg_split('/\r\n|\n/', $content) ?: [];
        $front = null;
        foreach ($lines as $i => $l) {
            if (preg_match('/^\s*RewriteRule\s+\S+\s+index\.php\b.*\[[^\]]*\bL\b/i', $l)) $front = $i;
        }
        if ($front === null) return [];
        $out = [];
        $inBlock = false;
        $conds = [];
        for ($i = $front + 1; $i < count($lines); $i++) {
            $l = $lines[$i];
            if (str_starts_with(trim($l), '# BEGIN Basehim')) $inBlock = true;
            if (str_starts_with(trim($l), '# END Basehim')) { $inBlock = false; continue; }
            if ($inBlock) continue;
            if (preg_match('/^\s*RewriteCond\s/i', $l)) { $conds[] = $l; continue; }
            $isRedirect = preg_match('/^\s*RewriteRule\s.*\[[^\]]*\bR(=\d+)?\b/i', $l)
                || preg_match('/^\s*Redirect(Match|Permanent|Temp)?\s/i', $l);
            if ($isRedirect) {
                $out[] = ['line' => $i + 1 - count($conds), 'text' => implode("\n", array_merge($conds, [$l]))];
            }
            $conds = [];
        }
        return $out;
    }

    /**
     * Move the stranded redirect rules into Basehim's early-rules block,
     * above the front controller, so they run. Only on an administrator's
     * click (a redirect app's Server screen); same backup and probe as apply().
     *
     * @return array{ok:bool, message:string, moved:int}
     */
    public function moveToEarly(?string $verifyUrl = null): array
    {
        $path = $this->path();
        if (!is_file($path) || !is_writable($path)) return ['ok' => false, 'moved' => 0, 'message' => '.htaccess is missing or not writable.'];
        $content = (string) file_get_contents($path);
        $rules = $this->strandedRules($content);
        if (!$rules) return ['ok' => true, 'moved' => 0, 'message' => 'There are no rules to move.'];

        foreach ($rules as $r) {
            $content = (string) preg_replace('/\n?' . preg_quote($r['text'], '/') . '/', '', $content, 1);
        }
        $body = implode("\n", array_map(static fn($r) => $r['text'], $rules));
        $early = '';
        if (preg_match('/' . preg_quote(self::EARLY_BEGIN, '/') . '\n(.*?)\n?' . preg_quote(self::EARLY_END, '/') . '/s', $content, $m)) {
            $early = trim(str_replace(['<IfModule mod_rewrite.c>', '</IfModule>', '    RewriteEngine On'], '', $m[1]));
            $content = (string) preg_replace('/\n?' . preg_quote(self::EARLY_BEGIN, '/') . '.*?' . preg_quote(self::EARLY_END, '/') . '\n?/s', "\n", $content);
        }
        $block = self::EARLY_BEGIN . "\n# Rules moved here by Basehim so they run before its front controller.\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n"
            . ($early !== '' ? $early . "\n" : '') . $body . "\n</IfModule>\n" . self::EARLY_END;
        // Right after Basehim's canonical block, or at the very top.
        if (str_contains($content, self::END)) {
            $content = str_replace(self::END, self::END . "\n\n" . $block, $content);
        } else {
            $content = $block . "\n\n" . ltrim($content, "\n");
        }
        $r = $this->writeSafely($content, $verifyUrl);
        return ['ok' => $r['ok'], 'moved' => $r['ok'] ? count($rules) : 0, 'message' => $r['ok'] ? count($rules) . ' rule(s) moved above the front controller.' : $r['message']];
    }

    /** Backup, atomic write, probe, restore: the steps apply() takes. */
    private function writeSafely(string $updated, ?string $verifyUrl): array
    {
        $path = $this->path();
        $backup = $path . '.bak-' . date('Ymd-His');
        if (!@copy($path, $backup)) return ['ok' => false, 'message' => 'Could not write a backup beside .htaccess, so nothing has been changed.'];
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $updated) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            return ['ok' => false, 'message' => 'Could not write .htaccess. The original is untouched.'];
        }
        if ($verifyUrl !== null) {
            $code = $this->probe($verifyUrl);
            if ($code === 0 || $code >= 500) {
                @copy($backup, $path);
                return ['ok' => false, 'message' => 'The site stopped responding (' . ($code ?: 'no response') . '), so the previous .htaccess has been restored.'];
            }
        }
        return ['ok' => true, 'message' => 'Saved.'];
    }

    /** The nginx equivalent of the block, to paste into a server { } block. */
    public function nginxRules(string $host, bool $forceHttps): string
    {
        $app = '';
        try { $app = (string) (\App\Core\Env::get('APP_URL', '') ?? ''); } catch (\Throwable) {}
        $c = CanonicalOrigin::compute($app, $host, $forceHttps);
        if ($c['host'] === null) return '# Set APP_URL to the site\'s public address first.';
        $lines = ['# Basehim canonical URL (paste inside the site\'s server { } block)', 'location ^~ /.well-known/acme-challenge/ { try_files $uri =404; }'];
        if (in_array($host, ['www', 'root'], true)) {
            $lines[] = 'if ($host != "' . $c['host'] . '") { return 301 ' . $c['scheme'] . '://' . $c['host'] . '$request_uri; }';
        }
        if ($forceHttps) {
            $lines[] = 'set $bh_https off;';
            $lines[] = 'if ($http_x_forwarded_proto = "https") { set $bh_https on; }';
            $lines[] = 'if ($https = "on") { set $bh_https on; }';
            $lines[] = 'if ($bh_https != "on") { return 301 https://' . (in_array($host, ['www', 'root'], true) ? $c['host'] : '$host') . '$request_uri; }';
        }
        return implode("\n", $lines);
    }

    private function probe(string $url): int
    {
        if (!function_exists('curl_init')) return -1;   // cannot check; do not judge
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_USERAGENT      => 'Basehim/self-check',
        ]);
        curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        // A redirect loop is as broken as a 500 (1.4.0).
        if (curl_errno($c) === 47) $code = 0;
        unset($c);   // frees the handle; the old explicit close is a no-op since PHP 8.0 and deprecated in 8.5 (BH-106)
        return $code;
    }

    private function log(string $msg): void
    {
        try { $this->logger?->info('Basehim: ' . $msg); } catch (\Throwable) {}
    }
}
