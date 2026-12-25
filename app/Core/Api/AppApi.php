<?php

declare(strict_types=1);

namespace App\Core\Api;

use App\Core\Application;

/**
 * AppApi — the core services facade handed to every app.
 *
 * Reached from an app as `$this->api()`. The point is that an app should never
 * need to know which service class does what, nor reach into the container, nor
 * HTTP-call its own site to do something the core can do in-process:
 *
 *     $id   = $this->api()->posts()->create(['title' => 'Hi', 'status' => 'published']);
 *     $post = $this->api()->posts()->find($id);
 *     $this->api()->posts()->update($id, ['title' => 'Hello']);
 *     $this->api()->cache()->remember('key', 300, fn() => expensive());
 *     $this->api()->schedule()->hourly('sync', [$this, 'runSync']);
 *
 * Every resource exposes the same CRUD shape — find/all/paginate/create/
 * update/delete — so once you have used one you know all of them.
 *
 * Errors: methods return null or false rather than throwing, matching the
 * behaviour of the core services underneath. An app that wants exceptions can
 * check the return and raise its own.
 *
 * The owning app's slug travels with the facade so writes can be attributed in
 * logs, and so the future permission broker has something to gate on without
 * the API shape changing again.
 */
class AppApi
{
    private array $resources = [];

    public function __construct(
        private Application $app,
        private string $slug = 'core'
    ) {
    }

    /** The slug of the app this facade belongs to. */
    public function slug(): string
    {
        return $this->slug;
    }

    /** Posts (type = "post"). */
    public function posts(): PostsApi
    {
        return $this->resources['posts'] ??= new PostsApi($this->app, $this->slug, 'post');
    }

    /** Pages (type = "page") — same API as posts(). */
    public function pages(): PostsApi
    {
        return $this->resources['pages'] ??= new PostsApi($this->app, $this->slug, 'page');
    }

    /** Any custom post type registered by an app. */
    public function content(string $type): PostsApi
    {
        return $this->resources['content:' . $type] ??= new PostsApi($this->app, $this->slug, $type);
    }

    public function media(): MediaApi
    {
        return $this->resources['media'] ??= new MediaApi($this->app, $this->slug);
    }

    public function users(): UsersApi
    {
        return $this->resources['users'] ??= new UsersApi($this->app, $this->slug);
    }

    public function comments(): CommentsApi
    {
        return $this->resources['comments'] ??= new CommentsApi($this->app, $this->slug);
    }

    public function terms(): TermsApi
    {
        return $this->resources['terms'] ??= new TermsApi($this->app, $this->slug);
    }

    public function menus(): MenusApi
    {
        return $this->resources['menus'] ??= new MenusApi($this->app, $this->slug);
    }

    /** Site settings. App-owned settings stay on $this->getSetting(). */
    public function settings(): SettingsApi
    {
        return $this->resources['settings'] ??= new SettingsApi($this->app, $this->slug);
    }

    /** App-scoped cache — keys are namespaced, so no collisions. */
    public function cache(): CacheApi
    {
        return $this->resources['cache'] ??= new CacheApi($this->app, $this->slug);
    }

    public function mail(): MailApi
    {
        return $this->resources['mail'] ??= new MailApi($this->app, $this->slug);
    }

    /** Recurring background work. */
    public function schedule(): ScheduleApi
    {
        return $this->resources['schedule'] ??= new ScheduleApi($this->app, $this->slug);
    }

    /** BH Search (1.2.92): index this app's records, search them and the site. */
    public function search(): SearchApi
    {
        return $this->resources['search'] ??= new SearchApi($this->app, $this->slug);
    }

    /**
     * Content kept in this app's own tables, reported to core (1.4.4): the
     * dashboard counts it next to posts. Also reads every kind of content.
     */
    public function contentSources(): ContentSourcesApi
    {
        return $this->resources['contentSources'] ??= new ContentSourcesApi($this->app, $this->slug);
    }

    /** The frontend admin bar (1.2.96): menus, items, panels, badges, notices and search. */
    public function adminBar(): AdminBarApi
    {
        return $this->resources['adminBar'] ??= new AdminBarApi($this->app, $this->slug);
    }

    /** Counting limits (1.2.90): per visitor, per target, site-wide. */
    public function rateLimit(): RateLimitApi
    {
        return $this->resources['rateLimit'] ??= new RateLimitApi($this->app, $this->slug);
    }

    /** This app's own admin Data Tables (1.4.0): register one, render it in a view. */
    public function tables(): TablesApi
    {
        return $this->resources['tables'] ??= new TablesApi($this->app, $this->slug);
    }

    /**
     * Redirect rules and old addresses (1.4.0). Rules an app adds are its
     * own; with redirects.manage an app (a redirect manager) looks after
     * every rule on the site and the redirect settings.
     */
    public function redirects(): RedirectsApi
    {
        return $this->resources['redirects'] ??= new RedirectsApi($this->app, $this->slug);
    }

    /** Outbound HTTP with sane defaults and timeouts. */
    public function http(): HttpApi
    {
        return $this->resources['http'] ??= new HttpApi($this->app, $this->slug);
    }

    /**
     * The signed-in person's admin appearance (1.3.0), for an app that draws
     * something on the server that must match it (an image, an email preview,
     * an inline SVG):
     *
     *     ['mode' => 'light'|'dark'|'system', 'theme' => 'light'|'dark'|null,
     *      'accent' => 'kiwi', 'accent_label' => 'Kiwi']
     *
     * theme is null for "system": only the browser knows the device's setting,
     * so prefer CSS (rgb(var(--bh-accent)), [data-theme="dark"]) or
     * Basehim.appearance in the browser where you can. Nobody signed in: the
     * defaults. Needs no permission: it is the viewer's own choice.
     */
    public function appearance(): array
    {
        $userId = $this->app->make(\App\Services\AuthService::class)->currentUserId();
        $a = $this->app->make(\App\Services\AppearanceService::class)->forUser($userId);
        return [
            'mode'         => $a['mode'],
            'theme'        => $a['mode'] === 'system' ? null : $a['mode'],
            'accent'       => $a['accent'],
            'accent_label' => \App\Services\AppearanceService::ACCENTS[$a['accent']],
        ];
    }

    /**
     * Run $fn in one database transaction (1.2.75, CR-08): every write made
     * inside it, through this API or the app's own tables, is kept together
     * or not at all.
     *
     *     $orderId = $this->api()->transaction(function () use ($cart) {
     *         $id = $this->api()->content('order')->create([...]);
     *         if (!$id) throw new \RuntimeException('Could not create the order.');
     *         // ... decrement stock, record the payment intent ...
     *         return $id;
     *     });
     *
     * Throw to roll back. The API's own methods do not throw (they log and
     * return false or null), so check their results and throw yourself.
     * A deadlock or serialization failure runs $fn again, up to 3 times, so
     * do only database work inside it: send mail or call other servers after
     * it returns. A call inside another transaction joins it. Needs no
     * permission: it only groups writes the app may already make.
     */
    public function transaction(callable $fn): mixed
    {
        return $this->app->make(\App\Core\Database::class)->transaction(fn() => $fn());
    }

    /**
     * Idempotency for an app's own endpoints and webhooks (1.2.75, CR-27/28).
     * See App\Services\IdempotencyStore; once() runs work at most once per
     * key, which is what a payment provider's retried webhook needs:
     *
     *     $this->api()->idempotency()->once('stripe', $event['id'], fn() => $this->markPaid($event));
     */
    public function idempotency(): \App\Services\IdempotencyStore
    {
        return $this->app->make(\App\Services\IdempotencyStore::class);
    }
}
