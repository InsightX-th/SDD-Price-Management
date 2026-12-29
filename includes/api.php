<?php
declare(strict_types=1);
namespace SDD;
final class API {
    private static ?string $requestId = null;
    public static function requestId(): string { return self::$requestId ??= wp_generate_uuid4(); }
    public static function error(string $code, string $message, int $status, array $data = []): \WP_Error { return new \WP_Error($code, $message, ['status' => $status, 'request_id' => self::requestId()] + $data); }
    public static function log(string $code, array $diagnostics = []): void {
        if (!in_array($code, ['writer_failure','schema_failure','publication_failure','external_observation_failure','external_reduction_failure','promotion_alert_failed','price_import_staff_permission_changed','price_update_failure'], true) || !function_exists('wc_get_logger')) { return; }
        if (class_exists(SystemLogs::class) && !SystemLogs::claimLogEmission()) { return; }
        // WC logger owns rotation/storage. Limit this adapter's error emission to 10/minute (soft).
        $key = 'sdd_log_' . gmdate('YmdHi'); $n = (int) get_transient($key);
        if ($n >= 10) { return; } set_transient($key, $n+1, 120);
        $context=['source'=>'sdd-stock-price','request_id'=>self::requestId()];
        if($code==='price_import_staff_permission_changed'){
            $context+=['actor_id'=>get_current_user_id(),'target_user_id'=>(int)($diagnostics['user_id']??0),'granted'=>!empty($diagnostics['granted'])];
        }
        if($code==='publication_failure'){
            if(in_array($diagnostics['stage']??null,['connect','setup','begin','lock','scan','insert','advance','commit'],true)){$context['stage']=$diagnostics['stage'];}
            if(in_array($diagnostics['database_error']??null,['lock_wait','deadlock','connection_lost','connection_limit','permission','schema','duplicate','unknown'],true)){$context['database_error']=$diagnostics['database_error'];}
        }
        try { wc_get_logger()->error($code, $context); } catch (\Throwable $e) { /* Technical logger cannot turn a committed write into a failure. */ }
    }
    public static function permission(\WP_REST_Request $r, string $cap = 'sdd_view_products'): true|\WP_Error {
        // Cookie identity must agree with WordPress's authenticated user; reject JWT/application passwords.
        $cookie = wp_validate_auth_cookie('', 'logged_in');
        if (!$cookie || (int) $cookie !== get_current_user_id()) { return self::error('cookie_required', 'กรุณาเข้าสู่ระบบ WordPress', 401); }
        if (!wp_verify_nonce($r->get_header('X-WP-Nonce'), 'wp_rest')) { return self::error('rest_cookie_invalid_nonce', 'กรุณาเข้าสู่ระบบอีกครั้งหรือโหลด nonce ใหม่', 403); }
        if (!current_user_can($cap) && !($cap === 'sdd_manage_cache' && current_user_can('manage_options'))) { return self::error('forbidden', 'สิทธิ์ไม่เพียงพอ', 403); }
        if (strlen((string) $r->get_body()) > 262144) { return self::error('body_too_large', 'คำขอมีขนาดใหญ่เกินไป', 413); }
        $write = $r->get_method() !== 'GET'; $key = 'sdd_rate_' . get_current_user_id() . '_' . ($write ? 'w' : 'r') . '_' . gmdate('YmdHi');
        $n = (int) get_transient($key); if ($n >= 120) { return self::error('rate_limited', 'คำขอถี่เกินไป กรุณารอหนึ่งนาที', 429, ['retry_after' => 60]); }
        set_transient($key, $n+1, 120); return true;
    }
    public static function register(): void {
        $routes = [
            ['/debug/rest', 'GET', static fn($r) => DebugHistory::listing('rest', $r->get_query_params()), 'sdd_view_system_logs'],
            ['/debug/rest', 'POST', static fn($r) => DebugHistory::setRest($r->get_json_params()), 'manage_options'],
            ['/debug/cloudflare', 'GET', static fn($r) => DebugHistory::listing('cloudflare', $r->get_query_params()), 'sdd_manage_cache'],
            ['/debug/cloudflare-test/(?P<id>[1-9][0-9]{0,17})', 'GET', static fn($r) => CloudflareClient::probeProduct((int)$r->get_url_params()['id']), 'sdd_manage_cache'],
            ['/debug/cloudflare-test/(?P<id>[1-9][0-9]{0,17})', 'POST', static function($r) {
                $in = $r->get_json_params();
                if (!is_array($in) || array_keys($in)!==['url'] || !is_string($in['url']) || strlen($in['url'])>2048) {
                    return self::error('invalid_input','ตรวจ URL ก่อนยืนยันการทดสอบ',400);
                }
                return CloudflareClient::probeProduct((int)$r->get_url_params()['id'],$in['url']);
            }, 'sdd_manage_cache'],
            ['/debug/cloudflare-purge-all', 'POST', static fn($r) => CloudflareClient::purgeAll($r->get_json_params()), 'sdd_manage_cache'],
            ['/cache-connection-test', 'POST', static fn($r) => CloudflareClient::testConnection($r->get_json_params()), 'sdd_manage_cache'],
            ['/cache-connection', 'POST', static fn($r) => CachePurge::withDispatchLock(static fn()=>CloudflareClient::connect($r->get_json_params())), 'sdd_manage_cache'],
            ['/cache-backlog', 'GET', static fn() => CacheBacklog::status(), 'sdd_manage_cache'],
            ['/cache-backlog', 'POST', static fn($r) => CacheBacklog::command($r->get_json_params()), 'sdd_manage_cache'],
            ['/cache-settings', 'GET', static fn() => CachePurge::configResponse(), 'sdd_manage_cache'],
            ['/cache-settings', 'POST', static fn($r) => CachePurge::saveSettings($r->get_json_params()), 'sdd_manage_cache'],
            ['/cache-health', 'GET', static function($r) {
                $query = $r->get_query_params();
                $page = $query['page'] ?? '1';
                $filter = $query['filter'] ?? 'all';
                if (array_diff(array_keys($query), ['page', 'filter','job_id','q']) || !is_scalar($page) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string)$page) || !is_string($filter) || !in_array($filter, ['all', 'attention', 'pending', 'accepted', 'retry_wait', 'simulated', 'closed'], true)) {
                    return self::error('invalid_query', 'ตรวจหน้ารายการและตัวกรองงานอีกครั้ง', 400);
                }
                $q = $query['q'] ?? '';
                if (!is_string($q) || strlen($q)>200) { return self::error('invalid_query','คำค้นไม่ถูกต้อง',400); }
                $job = $query['job_id'] ?? null;
                if ($job !== null && (!is_scalar($job) || !preg_match('/^[1-9][0-9]{0,17}$/D',(string)$job))) {
                    return self::error('invalid_query','รหัสคิวไม่ถูกต้อง',400);
                }
                return CachePurge::health((int)$page, $filter, $job === null ? null : (int)$job, $q);
            }, 'sdd_manage_cache'],
            ['/cache-updates/(?P<id>[1-9][0-9]{0,17})/retry', 'POST', static fn($r) => CachePurge::retry((int)$r->get_url_params()['id']), 'sdd_manage_cache'],
            ['/cache-updates/(?P<id>[1-9][0-9]{0,17})/close', 'POST', static function($r) {
                $input = $r->get_json_params();
                if (!is_array($input) || array_keys($input) !== ['confirmed'] || $input['confirmed'] !== true) {
                    return self::error('confirmation_required', 'ยืนยันการปิดงานอัปเดตหน้าร้านก่อนดำเนินการ', 400);
                }
                return CachePurge::close((int)$r->get_url_params()['id']);
            }, 'sdd_manage_cache'],
            ['/cache-updates', 'GET', static function($r) {
                $in=$r->get_query_params();
                if (array_diff(array_keys($in),['ids']) || !is_string($in['ids']??null) || strlen($in['ids'])>2000 || !preg_match('/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}){0,99}$/D',$in['ids'])) { return self::error('invalid_query','ระบุรหัสสินค้าไม่เกิน 100 รายการ',400); }
                $ids=array_values(array_filter(array_map('intval',explode(',',$in['ids'])),static fn($id)=>Policy::accessible($id)));
                return ['items'=>(object)CachePurge::statuses($ids)];
            }, 'sdd_view_products'],
            ['/promotion-import', 'GET', static fn() => TemporarySales::importHistory(), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})/stop', 'POST', static fn($r) => TemporarySales::stopPermanentImport($r->get_url_params()['id'], $r->get_json_params()), 'sdd_bulk_edit'],
            ['/promotion-import', 'POST', [TemporarySales::class,'importPreview'], 'sdd_bulk_edit'],
            ['/promotion-bulk', 'POST', static fn($r) => TemporarySales::bulkCreatePreview($r->get_json_params()), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})', 'GET', static fn($r) => TemporarySales::importStatus($r->get_url_params()['id']), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})', 'POST', static fn($r) => TemporarySales::importConfirm($r->get_url_params()['id'], $r->get_json_params()['revision'] ?? null, ($r->get_json_params()['large_change']??false)===true, $r->get_json_params()['reason']??''), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})/search', 'GET', static fn($r) => TemporarySales::importSearch($r->get_url_params()['id'],$r->get_query_params()['q'] ?? null,(int)($r->get_query_params()['row'] ?? 0)), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})/selection', 'POST', static fn($r) => TemporarySales::importSelect($r->get_url_params()['id'],$r->get_json_params()), 'sdd_bulk_edit'],
            ['/promotion-import/(?P<id>[a-f0-9-]{36})/cancel', 'POST', static fn($r) => TemporarySales::importCancel($r->get_url_params()['id']), 'sdd_bulk_edit'],
            ['/promotion-alerts', 'GET', static fn($r) => Dashboard::alerts($r->get_query_params()), 'sdd_manage_settings'],
            ['/promotion-calendar', 'GET', static fn($r) => Dashboard::calendar($r->get_query_params()), 'sdd_manage_settings'],
            ['/dashboard', 'GET', static fn($r) => Dashboard::read($r->get_query_params()), 'sdd_manage_settings'],
            ['/health', 'GET', static fn($r) => Inspection::health($r->get_query_params()), 'sdd_manage_settings'],
            ['/audit', 'GET', static fn($r) => Inspection::audit($r->get_query_params()), 'sdd_view_audit'],
            ['/logs', 'GET', static fn($r) => SystemLogs::listing($r->get_query_params()), 'sdd_view_system_logs'],
            ['/logs/(?P<id>[a-z0-9_.-]{1,120})', 'GET', static fn($r) => SystemLogs::read($r->get_url_params()['id']), 'sdd_view_system_logs'],
            ['/events', 'GET', static fn($r) => Feed::changes($r->get_query_params()), 'sdd_view_products'],
            ['/bulk/preview', 'POST', static fn($r) => is_wp_error($rate=Bulk::rate())?$rate:Bulk::preview($r->get_json_params()), 'sdd_bulk_edit'],
            ['/operations/(?P<id>[a-f0-9-]{36})/execute', 'POST', static fn($r) => is_wp_error($rate=Bulk::rate())?$rate:Bulk::execute($r->get_url_params()['id'],$r->get_json_params()), 'sdd_edit_products'],
            ['/operations/(?P<id>[a-f0-9-]{36})/stop', 'POST', static fn($r) => Bulk::stop($r->get_url_params()['id'],$r->get_json_params()), 'sdd_edit_products'],
            ['/operations/(?P<id>[a-f0-9-]{36})/rollback-preview', 'POST', static fn($r) => is_wp_error($rate=Bulk::rate())?$rate:Bulk::rollbackBatch($r->get_url_params()['id'],$r->get_json_params()), 'sdd_rollback'],
            ['/events/(?P<id>[1-9][0-9]{0,17})/rollback-preview', 'POST', static fn($r) => is_wp_error($rate=Bulk::rate())?$rate:Bulk::rollbackPreview($r->get_url_params()['id'],$r->get_json_params()), 'sdd_rollback'],
            ['/products/(?P<id>[1-9][0-9]{0,17})', 'GET', static fn($r) => Catalog::product((int)$r->get_url_params()['id']), 'sdd_view_products'],
            ['/products', 'GET', static fn($r) => Catalog::products($r->get_query_params()), 'sdd_view_products'],
            ['/product-counts', 'GET', static fn($r) => Catalog::counts($r->get_query_params()), 'sdd_view_products'],
            ['/workspace-sync', 'POST', static fn($r) => WorkspaceSync::read($r->get_json_params()), 'sdd_view_products'],
            ['/promotion-articles', 'GET', static fn() => Catalog::promotionArticles(), 'sdd_view_products'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/variations', 'GET', static fn($r) => Catalog::variations((int)$r->get_url_params()['id'], $r->get_query_params()), 'sdd_view_products'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/sale-plan', 'POST', static fn($r) => Writer::salePlan((int)$r->get_url_params()['id'], $r->get_json_params()), 'sdd_edit_products'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/temporary-sales', 'GET', static fn($r) => TemporarySales::listing((int)$r->get_url_params()['id']), 'sdd_manage_settings'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/temporary-sales', 'POST', static fn($r) => TemporarySales::create((int)$r->get_url_params()['id'], $r->get_json_params()), 'sdd_manage_settings'],
            ['/temporary-sales/scan', 'POST', static fn($r) => ($r->get_json_params()['confirmed']??null)===true && current_user_can('sdd_manage_settings') && current_user_can('sdd_edit_products') ? TemporarySales::scan() : self::error('forbidden','ต้องมีสิทธิ์และยืนยันตรวจงานค้าง',403), 'manage_options'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/temporary-sales/(?P<promotion>[a-f0-9-]{36})/restore', 'POST', static fn($r) => TemporarySales::restore((int)$r->get_url_params()['id'],$r->get_url_params()['promotion'],$r->get_json_params()), 'manage_options'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/temporary-sales/(?P<promotion>[a-f0-9-]{36})/review', 'GET', static fn($r) => TemporarySales::reviewOperations((int)$r->get_url_params()['id'], $r->get_url_params()['promotion']), 'sdd_manage_settings'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/temporary-sales/(?P<promotion>[a-f0-9-]{36})/cancel', 'POST', static fn($r) => TemporarySales::cancel((int)$r->get_url_params()['id'], $r->get_url_params()['promotion'], $r->get_json_params()), 'sdd_manage_settings'],
            ['/brands', 'GET', static fn($r) => self::terms('product_tag', 1, true), 'sdd_view_products'],
            ['/categories', 'GET', static fn($r) => self::terms('product_cat', (int) ($r['page'] ?? 1), false), 'sdd_view_products'],
            ['/brand-terms', 'GET', static fn($r) => self::terms('product_tag', (int) ($r['page'] ?? 1), false), 'sdd_manage_settings'],
            ['/settings', 'GET', static fn() => self::settingsResponse(), 'sdd_manage_settings'],
            ['/settings', 'POST', [self::class, 'saveSettings'], 'manage_options'],
            ['/session', 'GET', static fn() => ['ok' => true, 'nonce' => wp_create_nonce('wp_rest')], 'sdd_view_products'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/field', 'POST', static function ($r) { $input = self::writeInput($r->get_json_params()); return is_wp_error($input) ? $input : Writer::execute((int) $r->get_url_params()['id'], $input); }, 'sdd_edit_products'],
            ['/operations/(?P<id>[a-f0-9-]{36})', 'GET', [self::class, 'operation'], 'sdd_view_products'],
            ['/products/(?P<id>[1-9][0-9]{0,17})/commands/(?P<operation>[a-f0-9-]{36})/abandon', 'POST', static fn($r) => Writer::abandonInline((int)$r->get_url_params()['id'],$r->get_url_params()['operation'],$r->get_json_params()), 'sdd_edit_products'],
        ];
        foreach ($routes as [$path, $method, $handler, $cap]) {
            register_rest_route('sdd/v1', $path, ['methods' => $method, 'sdd_debug_route' => class_exists(DebugHistory::class) ? DebugHistory::registerRoute($path, $method) : '', 'callback' => $handler, 'permission_callback' => static fn($r) => self::permission($r, $cap)]);
        }
        add_filter('rest_post_dispatch', static function ($response, $server, $request) {
            if (str_starts_with($request->get_route(), '/sdd/v1/')) {
                $response = rest_ensure_response($response); $response->header('Cache-Control', 'private, no-store, max-age=0'); $response->header('Vary', 'Cookie'); $response->header('X-Content-Type-Options', 'nosniff');
            } return $response;
        }, 10, 3);
        add_filter('rest_pre_serve_request', static function ($served, $result, $request) {
            if (str_starts_with($request->get_route(), '/sdd/v1/')) { header_remove('Access-Control-Allow-Origin'); header_remove('Access-Control-Allow-Credentials'); }
            return $served;
        }, 20, 3);
    }
    public static function writeInput(mixed $in): array|\WP_Error {
        $bad = static fn() => self::error('invalid_input', 'รูปแบบคำสั่งไม่ถูกต้อง', 400);
        if (!is_array($in) || array_diff(array_keys($in), ['operation_id','field','value','base_value','base_revision','acknowledgements','reason'])) { return $bad(); }
        foreach (['operation_id','field','value','base_value','base_revision'] as $k) { if (!isset($in[$k]) || !is_string($in[$k])) { return $bad(); } }
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $in['operation_id']) || !in_array($in['field'], Policy::FIELDS, true) || !preg_match('/^(0|[1-9][0-9]{0,17})$/D', $in['base_revision']) || strlen($in['value']) > 64 || strlen($in['base_value']) > 64) { return $bad(); }
        if (array_key_exists('reason',$in)) {
            $reason=Policy::changeReason($in['reason']);
            if (is_wp_error($reason)) { return $reason; }
            $in['reason']=$reason;
        }
        $acks = $in['acknowledgements'] ?? [];
        if (!is_array($acks) || !array_is_list($acks) || count($acks)>4 || count(array_filter($acks, 'is_string')) !== count($acks) || array_diff($acks, ['zero_price','price_change','expired_schedule','schedule_change','large_change'])) { return $bad(); }
        $in['acknowledgements'] = array_values(array_unique($acks)); return $in;
    }
    public static function terms(string $taxonomy, int $page, bool $allowed): array|\WP_Error {
        if ($page < 1 || $page > 10000) { return self::error('invalid_page', 'หน้าไม่ถูกต้อง', 400); }
        $ids = Policy::settings()['brand_ids'] ?? [];
        if ($allowed && !$ids) { return ['items' => [], 'pages' => 0]; }
        $args = ['taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 100, 'offset' => ($page-1)*100, 'orderby' => 'name'];
        if ($allowed) { $args['include'] = $ids; $args['number'] = 500; }
        $terms = get_terms($args); if (is_wp_error($terms)) { return self::error('terms_unavailable', 'โหลดรายการไม่ได้', 503); }
        $total = $allowed ? count($terms) : (int) wp_count_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
        return ['items' => array_map(static fn($t) => ['id' => (string) $t->term_id, 'name' => html_entity_decode($t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')], $terms), 'pages' => (int) ceil($total/100)];
    }
    public static function settingsResponse(): array { return ['settings' => Policy::settings(), 'schema_ready' => Schema::ready(), 'currency' => get_woocommerce_currency(), 'prices_include_tax' => wc_prices_include_tax(), 'php' => PHP_VERSION, 'version' => SDD_VERSION]; }
    public static function saveSettings(\WP_REST_Request $r): array|\WP_Error {
        if (!current_user_can('manage_options')) { return self::error('forbidden', 'เฉพาะผู้ดูแลเว็บไซต์ที่เปลี่ยนการตั้งค่าร้านได้', 403); }
        $in = $r->get_json_params();
        if (!is_array($in) || array_diff(array_keys($in), ['brand_ids','write_stop','local_ack','warning_percent','promotion_email_alerts']) || (!$in)
            || (array_key_exists('promotion_email_alerts',$in) && !is_bool($in['promotion_email_alerts']))
            || (array_key_exists('warning_percent',$in) && (!is_int($in['warning_percent']) || $in['warning_percent']<1 || $in['warning_percent']>100))
            || (array_key_exists('write_stop',$in) && !is_bool($in['write_stop']))
            || (array_key_exists('local_ack',$in) && (!is_bool($in['local_ack']) || !isset($in['write_stop'])))) {
            return self::error('invalid_settings', 'ข้อมูลตั้งค่าไม่ถูกต้อง', 400);
        }
        if (array_key_exists('brand_ids',$in)) {
            if (!is_array($in['brand_ids']) || !array_is_list($in['brand_ids']) || count($in['brand_ids']) > 500) { return self::error('invalid_settings', 'ข้อมูลตั้งค่าไม่ถูกต้อง', 400); }
            $ids = [];
            foreach ($in['brand_ids'] as $id) {
                if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id) || !term_exists((int) $id, 'product_tag')) { return self::error('invalid_brand', 'ไม่พบแท็กแบรนด์ที่เลือก', 400); }
                $ids[] = (int) $id;
            }
            $in['brand_ids'] = array_values(array_unique($ids));
        }
        if (($in['write_stop'] ?? true) === false) {
            $blockers = Policy::enableReasons(true);
            $confirmed = $in['local_ack'] ?? false;
            if (!$confirmed || $blockers) { return self::error('write_unavailable', 'ยังไม่ผ่านเงื่อนไขเปิดการแก้ไขสินค้า', 503, ['blockers' => $blockers, 'confirmation_required' => !$confirmed]); }
        }
        if (!Policy::updateSettings($in + ['confirmation_mode'=>'always'])) { return self::error('settings_unavailable', 'ยังบันทึกการตั้งค่าไม่ได้ กรุณาตรวจอีกครั้ง', 503); }
        return self::settingsResponse();
    }
    public static function operation(\WP_REST_Request $r): array|\WP_Error {
        global $wpdb;
        if (!Schema::ready()) { return self::error('schema_unavailable', 'Schema ไม่พร้อม', 503); }
        $operationId = $r->get_url_params()['id'] ?? $r['id'];
        if (Bulk::isBatch($operationId)) { return Bulk::status($operationId); }
        $row = $wpdb->get_row($wpdb->prepare('SELECT o.actor_id,i.product_id,i.status,i.canonical_result_json FROM ' . Schema::table('operations') . ' o JOIN ' . Schema::table('operation_items') . ' i ON o.operation_id=i.operation_id WHERE o.operation_id=%s', $operationId), ARRAY_A);
        if (!$row || (int) $row['actor_id'] !== get_current_user_id() || !Policy::accessible((int) $row['product_id'])) { return self::error('not_found', 'ไม่พบคำสั่งที่มีสิทธิ์ดู', 404); }
        return ['operation_id' => $operationId, 'status' => $row['canonical_result_json'] ? $row['status'] : 'unknown', 'result' => $row['canonical_result_json'] ? json_decode($row['canonical_result_json'], true) : null];
    }
}
