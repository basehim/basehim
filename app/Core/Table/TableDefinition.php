<?php

declare(strict_types=1);

namespace App\Core\Table;

/**
 * A registered table: its identity, who may see it, where its data comes from,
 * and its core columns. Apps add further columns at query time through the
 * `datatable.columns.{key}` filter; this object holds only what core declared.
 *
 * `capability` and `area` mirror the admin screen the table serves, so the
 * AJAX action that reads it is never more open than that screen — the area is
 * resolved through AdminAreaPolicy::requiredFor(), which honours a site's
 * admin.area_policy overrides.
 */
final class TableDefinition
{
    /**
     * @param Column[]  $columns      Core columns, in default order
     * @param int[]     $pageSizes    Allowed rows-per-page values
     * @param string[]  $rowActions   Row action ids the UI may offer (edit, trash, …)
     * @param string[]  $bulkActions  Bulk action ids the UI may offer (publish, delete, …)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $capability,
        public readonly ?string $area,
        public readonly string $provider,
        public readonly string $defaultSort,
        public readonly array $pageSizes,
        public readonly array $columns,
        public readonly array $rowActions = [],
        public readonly array $bulkActions = [],
        public readonly string $searchPlaceholder = 'Search…',
        /** A QuickEditor class, or null when the table has no Quick Edit (1.2.61). */
        public readonly ?string $quickEdit = null,
        /**
         * callable(array $rows): array<int,array{url:string,live:bool}> — the
         * public address of each row, by id, for the View / Preview row action
         * (1.2.62). Called once per page, like a column's prepare().
         */
        public readonly mixed $rowLinks = null,
        /**
         * Declared actions (1.2.85): each {id, label, icon, tone, danger,
         * confirm, when, flag, bulk, row, href, event}. A table that declares
         * them gets its row menu and bulk bar from this list instead of the
         * built-in publish/draft/approve/… ids. See docs/DATA-TABLE.md.
         *
         * @var array<int,array<string,mixed>>
         */
        public readonly array $actions = [],
        /**
         * Quick View (1.2.101): callable(int $id, ?array $user): ?array, the
         * details of one row for a read-only dialog. See docs/DATA-TABLE.md
         * and TableActions::quickView() for the shape.
         */
        public readonly mixed $quickView = null,
        /**
         * The empty state when nothing is listed and no search or filter is
         * on (1.2.122): {title, text, icon}; icon is `inbox` or `trash`.
         * Empty means the generic "Nothing here yet".
         *
         * @var array{title?:string,text?:string,icon?:string}
         */
        public readonly array $empty = [],
        /**
         * An app's table (1.4.0, AppApi::tables()): the provider object the
         * app built (it may carry the app's API handle), and the app's slug.
         * Core tables leave both null.
         */
        public readonly ?TableProvider $providerInstance = null,
        public readonly ?string $app = null,
    ) {
    }

    /** The provider to read rows from: the app's own object, or core's class from the container. */
    public function providerObject(): TableProvider
    {
        return $this->providerInstance ?? \App\Core\Application::getInstance()->make($this->provider);
    }

    public function defaultPageSize(): int
    {
        return $this->pageSizes[0] ?? 20;
    }

    public function maxPageSize(): int
    {
        return $this->pageSizes === [] ? 100 : max($this->pageSizes);
    }

    public function allowsPageSize(int $n): bool
    {
        return in_array($n, $this->pageSizes, true);
    }
}
