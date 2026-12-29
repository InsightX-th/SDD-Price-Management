<?php
declare(strict_types=1);
namespace SDD;
final class Admin {
    private static string $debugHook = '';
    public static function url(): string { return admin_url('admin.php?page=sdd-stock-price'); }
    public static function shortcut(\WP_Admin_Bar $bar): void {
        if (!current_user_can('sdd_view_products')) { return; }
        $bar->add_node(['id' => 'sdd-stock-price', 'title' => __('สต็อก & ราคา ↗', 'sdd-stock-price'), 'href' => self::url(), 'meta' => ['target' => '_blank', 'rel' => 'noopener noreferrer', 'title' => __('เปิด SoundDD ในแท็บใหม่', 'sdd-stock-price')]]);
    }
    public static function boot(): void {
        add_action('admin_init', static function():void {
            Schema::upgradeRoleCapabilities();
            if (current_user_can('manage_options') && get_option('sdd_p3_caps')!=='1') {
                $role=get_role('administrator');if ($role) { $role->add_cap('sdd_bulk_edit');$role->add_cap('sdd_rollback');update_option('sdd_p3_caps','1',false);wp_get_current_user()->get_role_caps(); }
            }
        });
        add_action('admin_bar_menu', [self::class, 'shortcut'], 80);
        $navigation = static function (): void {
            if (current_user_can('sdd_view_products')) { wp_enqueue_script('sdd-navigation', plugins_url('assets/navigation.js', SDD_FILE), [], SDD_VERSION, true); }
        };
        add_action('admin_enqueue_scripts', $navigation);
        add_action('wp_enqueue_scripts', static function () use ($navigation): void { if (is_admin_bar_showing()) { $navigation(); } });
        add_filter('plugin_action_links_' . plugin_basename(SDD_FILE), static function (array $links): array {
            if (current_user_can('sdd_view_products')) { array_unshift($links, '<a href="' . esc_url(self::url()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('เปิดสต็อก & ราคา ↗', 'sdd-stock-price') . '</a>'); }
            return $links;
        });
        add_action('admin_menu', static function (): void {
            $cap=current_user_can('sdd_view_products')?'sdd_view_products':PriceAccess::PREPARE;
            add_menu_page(__('สต็อก & ราคา', 'sdd-stock-price'), __('สต็อก & ราคา', 'sdd-stock-price'), $cap, 'sdd-stock-price', [self::class, 'page'], 'dashicons-tag', 56);
            self::$debugHook = (string) add_submenu_page('sdd-stock-price', 'Debug', 'Debug', 'sdd_view_system_logs', 'sdd-stock-price-debug', [self::class, 'debugPage']);
        });
        add_action('admin_enqueue_scripts', static function ($hook): void {
            if ($hook !== 'toplevel_page_sdd-stock-price' && (!self::$debugHook || $hook !== self::$debugHook)) { return; }
            wp_enqueue_style('sdd-stock-price', plugins_url('assets/app.css', SDD_FILE), [], SDD_VERSION . '.' . filemtime(dirname(SDD_FILE) . '/assets/app.css'));
            wp_enqueue_style('sdd-ai', plugins_url('assets/ai.css', SDD_FILE), ['sdd-stock-price'], SDD_VERSION . '.' . filemtime(dirname(SDD_FILE).'/assets/ai.css'));
            wp_enqueue_script('sdd-ai', plugins_url('assets/ai.js', SDD_FILE), ['wp-element'], SDD_VERSION . '.' . filemtime(dirname(SDD_FILE).'/assets/ai.js'), true);
            wp_enqueue_script('sdd-stock-price', plugins_url('assets/app.js', SDD_FILE), ['wp-element','sdd-ai'], SDD_VERSION . '.' . filemtime(dirname(SDD_FILE) . '/assets/app.js'), true);
            $config = ['aiAssets'=>plugins_url('assets/pdfjs/',SDD_FILE),'warningPercent'=>Policy::warningPercent(), 'priceWarningPercent'=>PriceUpdates::rules()['warning_percent'], 'priceLeadSeconds'=>PriceUpdates::rules()['lead_seconds'], 'canAdminister'=>current_user_can('manage_options'), 'homeUrl' => home_url('/'), 'debugPage' => $hook === self::$debugHook, 'debugUrl' => admin_url('admin.php?page=sdd-stock-price-debug'), 'workspaceUrl' => self::url(), 'schedulerUrl' => current_user_can('manage_woocommerce') && class_exists('ActionScheduler') ? admin_url('admin.php?page=wc-status&tab=action-scheduler&s=sdd_') : '', 'logo' => plugins_url('assets/sounddd-logo.webp', SDD_FILE), 'api' => esc_url_raw(rest_url('sdd/v1/')), 'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('wp_rest'), 'login' => wp_login_url(admin_url('admin.php?page=sdd-stock-price')), 'back' => admin_url(), 'user' => wp_get_current_user()->display_name, 'userId' => get_current_user_id(), 'currency' => get_woocommerce_currency(), 'canImportPromotions' => TemporarySales::canImport(), 'canBulk' => current_user_can('sdd_bulk_edit'), 'canRollback' => current_user_can('sdd_rollback'), 'canSettings' => current_user_can('sdd_manage_settings'), 'canAudit' => current_user_can('sdd_view_audit'), 'canLogs' => current_user_can('sdd_view_system_logs'), 'canManageCache' => current_user_can('sdd_manage_cache') || current_user_can('manage_options'), 'cacheCapture' => CachePurge::settings()['capture_enabled'], 'version' => SDD_VERSION, 'timezone' => wp_timezone_string()];
            $config+=['canPreparePrices'=>PriceAccess::prepare(),'canApprovePrices'=>PriceAccess::manage(),'priceStaffOnly'=>!current_user_can('sdd_view_products')&&PriceAccess::prepare()];
            wp_add_inline_script('sdd-stock-price', 'window.SDD_CONFIG=' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        });
        // Cookie-authenticated same-origin nonce refresh. No unauthenticated AJAX action is registered.
        add_action('wp_ajax_sdd_session', static function (): void {
            nocache_headers();
            if (!current_user_can('sdd_view_products')&&!PriceAccess::prepare()) { wp_send_json_error(['message' => 'สิทธิ์ไม่เพียงพอ'], 403); }
            wp_send_json_success(['nonce' => wp_create_nonce('wp_rest'), 'user_id' => get_current_user_id()]);
        });
        add_action('admin_notices', static function (): void {
            if (current_user_can('sdd_manage_settings') && !Schema::ready()) { echo '<div class="notice notice-error"><p>' . esc_html__('SoundDD schema ไม่พร้อม: หยุดการเขียน กรุณาตรวจแล้วเปิดใช้ปลั๊กอินใหม่', 'sdd-stock-price') . '</p></div>'; }
        });
    }
    public static function debugPage(): void {
        if (!current_user_can('sdd_view_system_logs')) { wp_die(esc_html__('สิทธิ์ไม่เพียงพอ', 'sdd-stock-price')); }
        nocache_headers();
        echo '<div id="sdd-root" class="wrap"><p>กำลังโหลด Debug…</p></div>';
    }
    public static function page(): void {
        if (!current_user_can('sdd_view_products')&&!PriceAccess::prepare()) { wp_die(esc_html__('สิทธิ์ไม่เพียงพอ', 'sdd-stock-price')); }
        nocache_headers();
        echo '<div id="sdd-root"><p>' . esc_html__('กำลังโหลด SoundDD…', 'sdd-stock-price') . '</p></div>';
        echo '<footer class="sdd-powered-footer"><div class="sdd-powered-inner"><span class="sdd-footer-name"><img src="' . esc_url(plugins_url('assets/sounddd-logo.webp', SDD_FILE)) . '" alt="SoundDD" width="92" height="26"> <span>Stock &amp; Price</span></span><div class="sdd-powered-credit"><span>Powered by</span><a href="https://insightx.in.th/" target="_blank" rel="noopener noreferrer" aria-label="InsightX (opens in a new tab)"><img src="' . esc_url(plugins_url('assets/isx-logo.svg', SDD_FILE)) . '" alt="InsightX" width="86" height="24"></a></div></div></footer>';
    }
}
