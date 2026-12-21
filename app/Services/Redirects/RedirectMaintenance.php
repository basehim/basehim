<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use App\Core\Application;
use App\Core\Database;
use App\Core\Logger;
use App\Services\PostTypeRegistry;
use App\Services\SettingService;
use App\Services\TaxonomyRegistry;

/**
 * Upkeep for the redirect system (1.4.0), run on an administrator's admin
 * page view (never a visitor's) and by the daily core task.
 *
 *  - prefixes():  an app changed a content type's or taxonomy's URL prefix
 *                 (/projects → /work): one prefix rule keeps every old item
 *                 address working, instead of one row per item.
 *  - server rules: once after the update, Basehim's .htaccess block is
 *                 rewritten in the 1.4.0 form (HtaccessService::upgrade()).
 *  - every admin view and daily (1.4.3): a block naming a host the address
 *                 check hasn't confirmed is replaced (repairUnverified()).
 *  - daily(): the .htaccess drift check, logged.
 */
final class RedirectMaintenance
{
    private const KEY_PREFIXES = 'prefixes';
    private const KEY_SERVER = 'server_upgrade';

    private bool $ranThisRequest = false;

    public function __construct(private Database $db, private SettingService $settings, private RedirectService $rules) {}

    /** Everything that is cheap and due; once per request. */
    public function onAdminView(): void
    {
        if ($this->ranThisRequest) return;
        $this->ranThisRequest = true;
        try { $this->prefixes(); } catch (\Throwable $e) { $this->log('prefix check failed: ' . $e->getMessage()); }
        try {
            if ((string) $this->settings->get(RedirectService::GROUP, self::KEY_SERVER, '') === '') {
                $res = Application::getInstance()->make(\App\Services\HtaccessService::class)->upgrade();
                $this->settings->set(RedirectService::GROUP, self::KEY_SERVER, $res, false);
                $this->log(".htaccess redirect rules after the 1.4.0 update: {$res}", $res === 'failed' ? 'warning' : 'info');
            }
        } catch (\Throwable $e) { $this->log('.htaccess upgrade failed: ' . $e->getMessage()); }
        $this->repair();
    }

    /** BH-37: never leave .htaccess sending visitors to an unconfirmed host. */
    private function repair(): void
    {
        try {
            $res = Application::getInstance()->make(\App\Services\HtaccessService::class)->repairUnverified();
            if ($res === 'repaired' || $res === 'failed') $this->log(".htaccess named an unconfirmed address: {$res}", $res === 'failed' ? 'warning' : 'info');
        } catch (\Throwable $e) { $this->log('.htaccess repair failed: ' . $e->getMessage()); }
    }

    /**
     * Compare every public type's and taxonomy's prefix with the one seen
     * last time; a change adds one prefix rule from the old to the new.
     *
     * @return int rules added
     */
    public function prefixes(): int
    {
        $now = [];
        foreach (Application::getInstance()->make(PostTypeRegistry::class)->all() as $slug => $def) {
            if (!empty($def['public']) && (string) ($def['rewrite'] ?? '') !== '') $now['type:' . $slug] = (string) $def['rewrite'];
        }
        foreach (Application::getInstance()->make(TaxonomyRegistry::class)->all() as $slug => $def) {
            if ((string) ($def['rewrite'] ?? '') !== '') $now['tax:' . $slug] = (string) $def['rewrite'];
        }
        $raw = $this->settings->get(RedirectService::GROUP, self::KEY_PREFIXES, null);
        $before = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : null);
        $added = 0;
        if (is_array($before)) {
            foreach ($now as $k => $prefix) {
                $old = (string) ($before[$k] ?? '');
                if ($old === '' || $old === $prefix) continue;
                $res = $this->rules->save([
                    'source' => '/' . $old . '/*', 'target' => '/' . $prefix, 'match_type' => 'prefix',
                    'source_kind' => 'type', 'note' => (str_starts_with($k, 'type:') ? 'Content type ' : 'Taxonomy ') . substr($k, strpos($k, ':') + 1) . ' moved from /' . $old . ' to /' . $prefix,
                ]);
                if ($res['ok']) $added++;
                else $this->log("Could not redirect /{$old}/ to /{$prefix}/: " . implode(' ', $res['errors']), 'warning');
            }
            // Types an app no longer registers keep their last prefix, so
            // switching an app off and on doesn't look like a move.
            $now += array_diff_key($before, $now);
        }
        if ($before !== $now) $this->settings->set(RedirectService::GROUP, self::KEY_PREFIXES, json_encode($now), false);
        return $added;
    }

    /** The daily core task: is .htaccess still as Basehim wrote it? */
    public function daily(): void
    {
        $this->repair();
        try {
            $ht = Application::getInstance()->make(\App\Services\HtaccessService::class);
            $pref = (string) $this->settings->get('permalinks', 'canonical_host', 'none');
            $https = (bool) $this->settings->get('permalinks', 'force_https', false);
            $d = $ht->drift($pref, $https);
            $this->settings->set(RedirectService::GROUP, 'last_drift', json_encode(['state' => $d['state'], 'at' => gmdate('Y-m-d H:i:s')]), false);
            if (in_array($d['state'], ['missing', 'different', 'stale'], true)) {
                $this->log(".htaccess redirect rules are {$d['state']}; save Settings → Permalinks to re-apply them.", 'warning');
            }
        } catch (\Throwable) {}
    }

    private function log(string $msg, string $level = 'warning'): void
    {
        try { Application::getInstance()->make(Logger::class)->log($level, 'Redirects: ' . $msg); } catch (\Throwable) {}
    }
}
