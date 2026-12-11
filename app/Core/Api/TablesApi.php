<?php

declare(strict_types=1);

namespace App\Core\Api;

use App\Core\Table\TableRegistry;

/**
 * TablesApi (1.4.0) — `$this->api()->tables()`: an app's own Data Tables.
 *
 * Before 1.4.0 an app could only add a column to a core table. Now it can
 * register a whole table and get everything core's list screens have:
 * search, filters, sorting, paging, selection and bulk actions, column
 * choice, density, list and card views on phones, saved per person.
 *
 *     // boot()
 *     $this->api()->tables()->register('rules', [
 *         'label'    => 'Redirects',
 *         'provider' => new RulesProvider($this->api()),   // implements App\Core\Table\TableProvider
 *         'columns'  => [ ['id' => 'source', 'label' => 'From', 'value' => 'source'], … ],
 *         'actions'  => [ ['id' => 'delete', 'label' => 'Delete', 'danger' => true] ],
 *     ]);
 *
 *     // in a view rendered by $this->adminView()
 *     <?= $app->tables()->render('rules', ['bulkEndpoint' => $base . '/admin/my-app/bulk']) ?>
 *
 * The key is `app.{slug}.{name}`; the capability defaults to
 * `access_app:{slug}`; column HTML is sanitized like any app column's. The
 * definition is checked as for core (TableRegistry::registerForApp()); a bad
 * one is refused with a line in the app's log and register() returns null.
 * See docs/DATA-TABLE.md, "An app's own table".
 */
class TablesApi extends Resource
{
    /** @return string|null the table's key, or null when the definition was refused */
    public function register(string $name, array $def): ?string
    {
        try {
            $reg = $this->make(TableRegistry::class);
            $key = $this->key($name);
            if ($reg->has($key)) return $key;   // boot() ran twice in one request (tests)
            return $reg->registerForApp($this->slug, $name, $def)->key;
        } catch (\Throwable $e) {
            $this->log("Table '{$name}' was not registered: " . $e->getMessage(), [], 'warning');
            return null;
        }
    }

    /** The full key of one of this app's tables. */
    public function key(string $name): string
    {
        return 'app.' . str_replace('-', '_', strtolower($this->slug)) . '.' . $name;
    }

    /**
     * The table's HTML: toolbar, the first page rendered on the server, and
     * the script that takes it over. $vars are the partial's: bulkEndpoint
     * (a POST route that receives `_csrf`, `bulk_action` and `ids[]`),
     * bulkEvents (handle the `bh:dt-bulk` event yourself instead), editBase
     * (`…/{id}`), heading, subheading, newUrl, newLabel, deleteConfirm.
     */
    public function render(string $name, array $vars = []): string
    {
        $tableKey = $this->key($name);
        if (!$this->make(TableRegistry::class)->has($tableKey)) {
            return '<div class="bh-note bh-note--warn">This table is not available.</div>';
        }
        $base = defined('BASEHIM_BASE') ? BASEHIM_BASE : '';
        unset($vars['tableKey'], $vars['base']);
        return (static function (string $__file, array $__vars, string $tableKey, string $base): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
        })(BASEHIM_ROOT . '/admin/views/partials/datatable.php', $vars, $tableKey, $base);
    }
}
