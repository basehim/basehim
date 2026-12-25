<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Content an app keeps in its own tables, reported to core (1.4.4, BH-DEC-15).
 *
 * Core counts what is in {posts}: posts, pages and types an app registered with
 * registerPostType(). Some apps keep their main content elsewhere: UbuntuHub's
 * app listings and Codehimblog's software live in the app's own tables, because
 * they carry releases, files and compatibility that a post row cannot hold. Before
 * 1.4.4 that content was invisible to the dashboard (At a glance, Recent posts,
 * Publishing activity) and to any app that reports on the site's content, so a
 * site whose main work is one of these apps looked empty.
 *
 * An app now describes its content once, from boot(), with callables core can
 * ask when it needs a number:
 *
 *     $this->api()->contentSources()->register('apps', [
 *         'label'     => 'Linux apps',
 *         'singular'  => 'Linux app',
 *         'icon'      => 'squares-2x2',
 *         'admin_url' => '/admin/ubuntuhub/software',
 *         'prefix'    => '/apps/',
 *         'counts'    => fn(?string $since) => [...],          // required
 *         'published' => fn(string $from, string $to) => [...],
 *         'recent'    => fn(int $limit, string $status) => [...],
 *         'resolve'   => fn(string $path) => [...] ?: null,
 *     ]);
 *
 * Registration is per request, like post types: a deactivated app's content
 * simply stops being counted, and its data is untouched. A callable that throws
 * is logged to the owning app's log and counts as no data, so one broken app
 * never blanks the dashboard.
 */
class ContentSources
{
    /** id ("{owner}.{name}") => normalised definition. */
    private array $sources = [];

    /** Callables a definition may carry; only counts is required. */
    public const CALLABLES = ['counts', 'published', 'recent', 'resolve'];

    public function register(string $owner, string $name, array $def): bool
    {
        $owner = strtolower(trim($owner));
        $name = strtolower(trim($name));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $owner) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $name)) return false;
        if (!isset($def['counts']) || !is_callable($def['counts'])) return false;

        $label = trim((string) ($def['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 60) $label = ucfirst(str_replace(['-', '_'], ' ', $name));
        $singular = trim((string) ($def['singular'] ?? ''));
        if ($singular === '' || mb_strlen($singular) > 60) $singular = preg_replace('/s$/', '', $label) ?: $label;
        $icon = (string) ($def['icon'] ?? '');
        $admin = (string) ($def['admin_url'] ?? '');
        $prefix = (string) ($def['prefix'] ?? '');
        $cap = trim((string) ($def['capability'] ?? ''));

        $norm = [
            'id'         => $owner . '.' . $name,
            'owner'      => $owner,
            'name'       => $name,
            'label'      => $label,
            'singular'   => $singular,
            'icon'       => preg_match('/^[a-z0-9-]{1,40}$/', $icon) ? $icon : 'document-text',
            // Who may see the numbers. An app's own admin screens need
            // access_app:{slug}, so that is the default.
            'capability' => $cap !== '' && preg_match('/^[a-z0-9_:.-]{1,100}$/', $cap) ? $cap : ($owner === 'core' ? 'edit_posts' : 'access_app:' . $owner),
            'admin_url'  => preg_match('#^/admin(/[A-Za-z0-9._~/-]*)?$#', $admin) ? $admin : '',
            // The public path the content lives under, so resolve() is only
            // asked about addresses that can be its own.
            'prefix'     => preg_match('#^/[A-Za-z0-9._~/-]*$#', $prefix) ? $prefix : '',
        ];
        foreach (self::CALLABLES as $fn) {
            $norm[$fn] = isset($def[$fn]) && is_callable($def[$fn]) ? $def[$fn] : null;
        }
        $this->sources[$norm['id']] = $norm;
        return true;
    }

    /** Drop everything an app registered (its boot() failed, or it was rolled back). */
    public function forgetOwner(string $owner): int
    {
        $n = 0;
        foreach ($this->sources as $id => $s) {
            if ($s['owner'] === $owner) { unset($this->sources[$id]); $n++; }
        }
        return $n;
    }

    /** @return array<string,array> every source, by id, without its callables */
    public function all(): array
    {
        return array_map(fn($s) => array_diff_key($s, array_flip(self::CALLABLES)) + ['has' => array_values(array_filter(self::CALLABLES, fn($f) => $s[$f] !== null))], $this->sources);
    }

    public function has(string $id): bool
    {
        return isset($this->sources[$id]);
    }

    public function get(string $id): ?array
    {
        $all = $this->all();
        return $all[$id] ?? null;
    }

    /**
     * Ask a source. Returns null when it has no such callable or the callable
     * fails; the failure goes to the owning app's log.
     */
    public function call(string $id, string $fn, array $args): mixed
    {
        $s = $this->sources[$id] ?? null;
        if ($s === null || !in_array($fn, self::CALLABLES, true) || $s[$fn] === null) return null;
        try {
            return ($s[$fn])(...$args);
        } catch (\Throwable $e) {
            try {
                \App\Core\Application::getInstance()->make(\App\Services\AppLogger::class)
                    ->log($s['owner'], 'warning', "Content source '{$s['name']}' failed in {$fn}(): " . $e->getMessage());
            } catch (\Throwable) {
            }
            return null;
        }
    }
}
