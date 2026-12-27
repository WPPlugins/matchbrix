<?php
/**
 * Uninstall handler for Matchbrix.
 *
 * Retains all database tables and reconciliation records unless the site
 * administrator explicitly opted into purging data via Settings.
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

use SupplierMatch\Infrastructure\Database\SchemaMigrator;
use SupplierMatch\WordPress\Capabilities;

(static function (): void {
    if (file_exists(__DIR__ . '/vendor/autoload.php')) {
        require_once __DIR__ . '/vendor/autoload.php';
    } else {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'SupplierMatch\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    /**
     * Purge plugin tables, options, user preferences, and capabilities for the active site.
     */
    $purgeSiteData = static function (): void {
        if (get_option('smatch_purge_on_uninstall', '0') !== '1') {
            return;
        }

        global $wpdb;
        $migrator = new SchemaMigrator($wpdb);
        $migrator->dropAllTables();

        Capabilities::remove();

        delete_option('smatch_db_version');
        delete_option('smatch_plugin_version');
        delete_option('smatch_purge_on_uninstall');
        delete_option('smatch_ui_language');
        delete_option('smatch_ui_theme');

        delete_metadata('user', 0, 'smatch_ui_language', '', true);
        delete_metadata('user', 0, 'smatch_ui_theme', '', true);

        // Clean any staged preview transients created by the plugin
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall transient cleanup on authorized purge
        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
                $wpdb->options,
                $wpdb->esc_like('_transient_smatch_') . '%',
                $wpdb->esc_like('_transient_timeout_smatch_') . '%'
            )
        );
    };

    if (is_multisite()) {
        $siteIds = get_sites(['fields' => 'ids', 'number' => 0]);
        foreach ($siteIds as $siteId) {
            switch_to_blog((int) $siteId);
            $purgeSiteData();
            restore_current_blog();
        }
    } else {
        $purgeSiteData();
    }
})();
