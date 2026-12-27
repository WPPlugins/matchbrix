<?php
/**
 * Plugin Name:       Matchbrix — 3-Way Invoice Matching for WooCommerce
 * Description:       Catch duplicate and over-billed supplier invoices before you pay: 3-way match purchase orders, goods receipts, and invoices for WooCommerce.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 * Author:            Matchbrix
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       matchbrix
 * Domain Path:       /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('SMATCH_VERSION', '1.0.0');
define('SMATCH_PLUGIN_FILE', __FILE__);
define('SMATCH_PLUGIN_DIR', __DIR__);
define('SMATCH_PLUGIN_URL', plugin_dir_url(__FILE__));

// Load Composer autoloader when present, otherwise register built-in PSR-4 loader for src/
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

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use SupplierMatch\Infrastructure\Database\SchemaMigrator;
use SupplierMatch\WordPress\Capabilities;
use SupplierMatch\WordPress\Plugin;

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', SMATCH_PLUGIN_FILE, true);
    }
});

register_activation_hook(SMATCH_PLUGIN_FILE, static function (bool $networkWide = false): void {
    if (version_compare(PHP_VERSION, '7.4', '<')) {
        deactivate_plugins(plugin_basename(SMATCH_PLUGIN_FILE));
        wp_die(
            esc_html__('Matchbrix requires PHP 7.4 or higher.', 'matchbrix'),
            esc_html__('Plugin Activation Error', 'matchbrix'),
            ['back_link' => true]
        );
    }

    global $wp_version;
    if (isset($wp_version) && version_compare((string) $wp_version, '6.2', '<')) {
        deactivate_plugins(plugin_basename(SMATCH_PLUGIN_FILE));
        wp_die(
            esc_html__('Matchbrix requires WordPress 6.2 or higher.', 'matchbrix'),
            esc_html__('Plugin Activation Error', 'matchbrix'),
            ['back_link' => true]
        );
    }

    global $wpdb;
    $migrator = new SchemaMigrator($wpdb);
    if (!$migrator->isInnoDbAvailable()) {
        deactivate_plugins(plugin_basename(SMATCH_PLUGIN_FILE));
        wp_die(
            esc_html__('Matchbrix requires MySQL or MariaDB with InnoDB storage engine enabled.', 'matchbrix'),
            esc_html__('Plugin Activation Error', 'matchbrix'),
            ['back_link' => true]
        );
    }

    if ($networkWide && is_multisite()) {
        $siteIds = get_sites(['fields' => 'ids', 'number' => 0]);
        foreach ($siteIds as $siteId) {
            switch_to_blog((int) $siteId);
            $siteMigrator = new SchemaMigrator($wpdb);
            if (!$siteMigrator->migrate()) {
                restore_current_blog();
                deactivate_plugins(plugin_basename(SMATCH_PLUGIN_FILE));
                wp_die(
                    esc_html__('Matchbrix could not create its required database tables. Please verify InnoDB and database permissions.', 'matchbrix'),
                    esc_html__('Plugin Activation Error', 'matchbrix'),
                    ['back_link' => true]
                );
            }
            Capabilities::register();
            update_option('smatch_plugin_version', SMATCH_VERSION, false);
            restore_current_blog();
        }
        return;
    }

    if (!$migrator->migrate()) {
        deactivate_plugins(plugin_basename(SMATCH_PLUGIN_FILE));
        wp_die(
            esc_html__('Matchbrix could not create its required database tables. Please verify InnoDB and database permissions.', 'matchbrix'),
            esc_html__('Plugin Activation Error', 'matchbrix'),
            ['back_link' => true]
        );
    }
    Capabilities::register();
    update_option('smatch_plugin_version', SMATCH_VERSION, false);
});

register_deactivation_hook(SMATCH_PLUGIN_FILE, static function (): void {
    // Data and tables are preserved on deactivation by design.
    // Remove only short-lived staged notice transient for current user if present.
    $userId = get_current_user_id();
    if ($userId > 0) {
        delete_transient('smatch_last_notice_' . $userId);
    }
});

add_action('wp_initialize_site', static function ($newSite): void {
    if (!is_object($newSite) || !isset($newSite->blog_id)) {
        return;
    }
    if (!function_exists('is_plugin_active_for_network')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (!is_plugin_active_for_network(plugin_basename(SMATCH_PLUGIN_FILE))) {
        return;
    }
    global $wpdb;
    switch_to_blog((int) $newSite->blog_id);
    $migrator = new SchemaMigrator($wpdb);
    if ($migrator->migrate()) {
        Capabilities::register();
        update_option('smatch_plugin_version', SMATCH_VERSION, false);
    }
    restore_current_blog();
});

add_filter('plugin_action_links_' . plugin_basename(SMATCH_PLUGIN_FILE), static function (array $links): array {
    if (!class_exists('WooCommerce') || !current_user_can(Capabilities::VIEW_MATCHES)) {
        return $links;
    }
    $url = admin_url('admin.php?page=matchbrix');
    $openLink = sprintf(
        '<a href="%s">%s</a>',
        esc_url($url),
        esc_html__('Open Matchbrix', 'matchbrix')
    );
    array_unshift($links, $openLink);
    return $links;
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', static function (): void {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__(
                    'Matchbrix requires WooCommerce 8.0 or later to be installed and active. No reconciliation actions are loaded.',
                    'matchbrix'
                )
            );
        });
        return;
    }

    global $wpdb;
    $plugin = new Plugin($wpdb);
    $plugin->boot();
});
