<?php
/**
 * Plugin Name: SoundDD Stock & Price
 * Description: Manage WooCommerce product prices, stock, and temporary promotions.
 * Version: 0.9.0-rc.1
 * Update URI: https://github.com/InsightX-th/SDD-Price-Management
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * Text Domain: sdd-stock-price
 */
declare(strict_types=1);
namespace SDD;
if (!defined('ABSPATH')) { exit; }
define('SDD_FILE', __FILE__);
define('SDD_VERSION', '0.9.0-rc.1');
foreach (['schema', 'cache-schema', 'cloudflare-client', 'cache-urls', 'cache-discovery', 'cache-backlog', 'cache-purge', 'policy', 'writer', 'bulk', 'catalog', 'feed', 'external-changes', 'workspace-sync', 'temporary-sales', 'storefront', 'inspection', 'dashboard', 'system-logs', 'debug-history', 'retention', 'api', 'admin', 'updater'] as $module) { require_once __DIR__ . '/includes/' . $module . '.php'; }
register_activation_hook(__FILE__, [Schema::class, 'activate']);
register_activation_hook(__FILE__, [CacheSchema::class, 'migrate']);
register_deactivation_hook(__FILE__, static function (): void { CachePurge::deactivate();wp_clear_scheduled_hook('sdd_debug_retention');wp_clear_scheduled_hook('sdd_feed_publish');wp_clear_scheduled_hook('sdd_external_drain');wp_clear_scheduled_hook('sdd_log_retention');wp_clear_scheduled_hook('sdd_business_retention');wp_clear_scheduled_hook('sdd_temporary_sale_scan');wp_clear_scheduled_hook('sdd_temporary_sale_continue'); });
register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('sdd_ai_cleanup');
    wp_unschedule_hook('sdd_ai_process_page');
    if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions('sdd_ai_process_page', [], 'sdd-ai');
});
add_action('plugins_loaded', static function (): void {
    Updater::boot();
    if (!class_exists('WooCommerce') || version_compare(PHP_VERSION, '8.2', '<')) {
        add_action('admin_notices', static function (): void { echo '<div class="notice notice-error"><p>' . esc_html__('SoundDD ต้องใช้ WooCommerce และ PHP 8.2 ขึ้นไป', 'sdd-stock-price') . '</p></div>'; });
        return;
    }
    require_once __DIR__.'/includes/price-access.php';
    require_once __DIR__.'/includes/price-updates.php';
    require_once __DIR__.'/includes/ai-import.php';
    PriceAccess::boot();
    PriceUpdates::boot();
    AIImport::boot();
    Admin::boot();
    SystemLogs::boot();
    DebugHistory::boot();
    Retention::boot();
    CacheDiscovery::boot();
    CachePurge::boot();
    TemporarySales::boot();
    Feed::boot();
    ExternalChanges::boot();
    Storefront::boot();
    add_action('rest_api_init', [API::class, 'register']);
});
