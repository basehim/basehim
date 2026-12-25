<?php

declare(strict_types=1);

namespace App\Core\Api;

use App\Services\Content\ContentSources;
use App\Services\Content\ContentStats;

/**
 * Content kept in an app's own tables, reported to core (1.4.4, BH-DEC-15).
 *
 *     // boot(): describe this app's content once
 *     $this->api()->contentSources()->register('apps', [
 *         'label'     => 'Linux apps',
 *         'singular'  => 'Linux app',
 *         'icon'      => 'squares-2x2',
 *         'admin_url' => '/admin/ubuntuhub/software',
 *         'prefix'    => '/apps/',
 *         'counts'    => fn(?string $since) => ['published' => 148, 'draft' => 12, 'recent' => 9],
 *         'published' => fn(string $from, string $to) => $this->listedTimes($from, $to),
 *         'recent'    => fn(int $limit, string $status) => $this->newestListings($limit, $status),
 *         'resolve'   => fn(string $path) => $this->listingForPath($path),
 *     ]);
 *
 * The dashboard's At a glance, Recent posts and Publishing activity cards then
 * count it next to posts. Other apps (an analytics app, say) read every kind of
 * content the same way with kinds(), counts(), published(), recent() and
 * resolve(). See docs/CONTENT-TYPES.md, "Content in an app's own tables".
 *
 * Registering needs no permission. Reading needs posts.read, like reading posts.
 */
class ContentSourcesApi extends Resource
{
    /** Describe one kind of this app's content (from boot()). The id is "{slug}.{name}". */
    public function register(string $name, array $def): bool
    {
        return (bool) $this->attempt(fn() => $this->make(ContentSources::class)->register($this->slug, $name, $def), false, 'register');
    }

    /** Every kind of content: posts, registered types and app sources. */
    public function kinds(): array
    {
        return (array) $this->attempt(fn() => $this->stats()->kinds(null), [], 'kinds');
    }

    /** Items of one kind by status, plus 'total' and 'recent' (created since $since). */
    public function counts(string $key, ?string $since = null): array
    {
        return (array) $this->attempt(fn() => $this->stats()->counts($key, null, $since), ['total' => 0, 'recent' => 0], 'counts');
    }

    /** When items of one kind were published between two UTC times: list of [time, count]. */
    public function published(string $key, string $from, string $to): array
    {
        return (array) $this->attempt(fn() => $this->stats()->published($key, $from, $to), [], 'published');
    }

    /** The newest items of one kind. */
    public function recent(string $key, int $limit = 10, string $status = 'any'): array
    {
        return (array) $this->attempt(fn() => $this->stats()->recent($key, $limit, $status), [], 'recent');
    }

    /** Which app content a public address shows, or null. */
    public function resolve(string $path): ?array
    {
        $r = $this->attempt(fn() => $this->stats()->resolve($path), null, 'resolve');
        return is_array($r) ? $r : null;
    }

    private function stats(): ContentStats
    {
        return $this->make(ContentStats::class);
    }
}
