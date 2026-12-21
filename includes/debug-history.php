<?php
declare(strict_types=1);
namespace SDD;

final class DebugHistory {
    private const VERSION = '3';
    private const LIMIT = 10000;
    private const DAYS = 7;
    private const CLOUDFLARE_DAYS = 30;
    private const PAGE_SIZE = 25;
    private static ?\WeakMap $requests = null;
    private static array $routes = [];

    public static function boot(): void {
        add_action('init', static function (): void {
            self::migrate();
            if (self::ready() && !wp_next_scheduled('sdd_debug_retention')) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'sdd_debug_retention');
            }
        });
        add_action('sdd_debug_retention', [self::class, 'prune']);
        add_filter('rest_request_before_callbacks', [self::class, 'startRest'], 10, 3);
        add_filter('rest_post_dispatch', [self::class, 'finishRest'], PHP_INT_MAX, 3);
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sdd_debug_history';
    }

    private static function ready(): bool {
        return get_option('sdd_debug_schema_version') === self::VERSION;
    }

    public static function migrate(): void {
        if (self::ready() || get_transient('sdd_debug_schema_attempt_'.self::VERSION)) { return; }
        set_transient('sdd_debug_schema_attempt_'.self::VERSION, '1', HOUR_IN_SECONDS);
        global $wpdb;
        $table = self::table();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $previous = $wpdb->suppress_errors();
        try {
            dbDelta("CREATE TABLE $table (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 kind varchar(12) NOT NULL,
 occurred int unsigned NOT NULL,
 method varchar(8) NOT NULL,
 route varchar(160) NOT NULL,
 status smallint unsigned NOT NULL,
 duration_ms int unsigned NOT NULL,
 outcome varchar(16) NOT NULL DEFAULT '',
 origin varchar(16) NOT NULL DEFAULT '',
 target_kind varchar(10) NOT NULL DEFAULT '',
 target_count smallint unsigned NOT NULL DEFAULT 0,
 job_ids varchar(420) NOT NULL DEFAULT '',
 run_id char(36) NOT NULL DEFAULT '',
 actor_id bigint unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (id),
 KEY kind_id (kind,id),
 KEY run_id (run_id,id),
 KEY occurred (occurred)
) " . $wpdb->get_charset_collate() . ';');
            $columns = $wpdb->get_col("SHOW COLUMNS FROM $table");
            if (!$wpdb->last_error && !array_diff(['id','kind','occurred','method','route','status','duration_ms','outcome','origin','target_kind','target_count','job_ids','run_id','actor_id'], $columns)) {
                update_option('sdd_debug_schema_version', self::VERSION, false);
            }
        } catch (\Throwable) { /* Retry optional storage setup after the cooldown. */ }
        finally {
            $wpdb->suppress_errors($previous);
        }
    }

    private static function routeLabel(string $path): string {
        return '/sdd/v1' . preg_replace('/\(\?P<([a-z_]+)>[^)]+\)/', '{$1}', $path);
    }

    public static function registerRoute(string $path, string $method): string {
        if (str_starts_with($path, '/debug/')) { return ''; }
        $route = self::routeLabel($path);
        self::$routes[$method . ' ' . $route] = true;
        if ($method === 'GET') { self::$routes['HEAD ' . $route] = true; }
        return $route;
    }

    public static function startRest(mixed $response, array $handler, \WP_REST_Request $request): mixed {
        $route = $handler['sdd_debug_route'] ?? '';
        $method = $request->get_method();
        if (isset(self::$routes[$method . ' ' . $route]) && self::ready() && self::restEnabled()) {
            self::$requests ??= new \WeakMap();
            self::$requests[$request] = [$route, $method, hrtime(true)];
        }
        return $response;
    }

    public static function finishRest(mixed $response, mixed $server, \WP_REST_Request $request): mixed {
        if (isset(self::$requests[$request])) {
            [$route, $method, $start] = self::$requests[$request];
            unset(self::$requests[$request]);
            self::append('rest', $method, $route, (int)$response->get_status(), $start);
        }
        return $response;
    }

    public static function startCloudflare(string $origin, array $jobs, string $kind, int $count, int|float $start, ?string $runId = null): int {
        $ids = array_values(array_unique(array_filter(array_map('intval', $jobs), static fn(int $id): bool => $id > 0)));
        $actor=function_exists('get_current_user_id')?get_current_user_id():0;
        if ($runId && class_exists(CacheBacklog::class)) { try { $run=CacheBacklog::state();if (($run['id']??null)===$runId) $actor=(int)($run['actor']??0); }catch (\Throwable) {} }
        return self::append('cloudflare', 'POST', '/client/v4/zones/{zone}/purge_cache', 0, $start, [
            'outcome' => 'started', 'actor_id'=>$actor,
            'origin' => in_array($origin, ['connection','backlog','probe','purge_all'], true) ? $origin : 'queue',
            'run_id' => $runId && preg_match('/^[a-f0-9-]{36}$/D',$runId) ? $runId : '',
            'target_kind' => match ($kind) {'prefixes'=>'prefixes','purge_everything'=>'everything',default=>'files'},
            'target_count' => $count,
            'job_ids' => implode(',', array_slice($ids, 0, 20)),
        ]);
    }

    public static function finishCloudflare(int $id, int $status, bool $accepted, int|float $start): void {
        if (!$id) { return; }
        global $wpdb;
        try {
            $previous = $wpdb->suppress_errors();
            try {
                $wpdb->update(self::table(), [
                    'status' => max(0, min(599, $status)),
                    'duration_ms' => self::duration($start),
                    'outcome' => $accepted ? 'accepted' : ($status ? 'rejected' : 'unconfirmed'),
                ], ['id' => $id, 'kind' => 'cloudflare', 'outcome' => 'started']);
            } finally {
                $wpdb->suppress_errors($previous);
            }
        } catch (\Throwable) { /* Debug storage must not interrupt dispatch. */ }
    }

    private static function duration(int|float $start): int {
        return (int)min(4294967295, max(0, (hrtime(true) - $start) / 1000000));
    }

    private static function append(string $kind, string $method, string $route, int $status, int|float $start, array $details = []): int {
        global $wpdb;
        try {
            if (!self::ready()) { return 0; }
            $previous = $wpdb->suppress_errors();
            try {
                $inserted = $wpdb->insert(self::table(), [
                    'kind' => $kind, 'method' => $method, 'route' => $route, 'status' => max(0, min(599, $status)),
                    'occurred' => time(), 'duration_ms' => self::duration($start),
                ] + $details);
                return $inserted === 1 ? (int)$wpdb->insert_id : 0;
            } finally {
                $wpdb->suppress_errors($previous);
            }
        } catch (\Throwable) { return 0; }
    }

    private static function restEnabled(): bool {
        return get_option('sdd_debug_rest_enabled') === '1';
    }

    public static function setRest(mixed $input): array|\WP_Error {
        if (!is_array($input) || array_keys($input) !== ['enabled'] || !is_bool($input['enabled'])) {
            return API::error('invalid_input', 'ตรวจค่าการบันทึก API อีกครั้ง', 400);
        }
        if (!self::ready()) { return API::error('debug_unavailable', 'ฐานข้อมูล Debug ยังไม่พร้อม', 503); }
        update_option('sdd_debug_rest_enabled', $input['enabled'] ? '1' : '0', false);
        $enabled = self::restEnabled();
        return $enabled === $input['enabled'] ? ['enabled' => $enabled] : API::error('debug_unavailable', 'บันทึกการตั้งค่า Debug ไม่สำเร็จ', 503);
    }

    public static function listing(string $kind, array $query): array|\WP_Error {
        $page = $query['page'] ?? '1';
        $status = $query['status'] ?? '';
        $route = $query['route'] ?? '';
        $runId = $query['run_id'] ?? '';
        if (array_diff(array_keys($query), ['page','status','route','run_id']) || !is_string($page) || !preg_match('/^[1-9][0-9]{0,2}$/D', $page)
            || !in_array($status, ['', '2xx', '3xx', '4xx', '5xx', 'unconfirmed'], true)
            || !is_string($runId) || ($runId!=='' && ($kind!=='cloudflare' || !preg_match('/^[a-f0-9-]{36}$/D',$runId)))
            || !is_string($route) || ($route !== '' && ($kind !== 'rest' || !isset(self::$routes[$route])))) {
            return API::error('invalid_query', 'ตรวจตัวกรองประวัติ API อีกครั้ง', 400);
        }
        if (!self::ready()) { return API::error('debug_unavailable', 'ฐานข้อมูล Debug ยังไม่พร้อม กรุณาลองใหม่ภายหลัง', 503); }
        global $wpdb;
        $table = self::table();
        $where = 'kind=%s AND occurred >= %d';
        $params = [$kind, time() - ($kind==='cloudflare'?self::CLOUDFLARE_DAYS:self::DAYS) * DAY_IN_SECONDS];
        if ($route !== '') {
            [$method, $path] = explode(' ', $route, 2);
            $where .= ' AND method=%s AND route=%s';
            array_push($params, $method, $path);
        }
        if ($runId !== '') {
            $where .= ' AND run_id=%s';
            $params[] = $runId;
        }
        if ($status === 'unconfirmed') {
            $where .= ' AND status=0';
        } elseif ($status !== '') {
            $class = (int)$status[0] * 100;
            $where .= ' AND status BETWEEN %d AND %d';
            array_push($params, $class, $class + 99);
        }
        $previous = $wpdb->suppress_errors();
        try {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,occurred,method,route,status,duration_ms,outcome,origin,target_kind,target_count,job_ids,run_id,actor_id
                FROM $table WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", ...[...$params, self::PAGE_SIZE + 1, ((int)$page - 1) * self::PAGE_SIZE]), ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error) { return API::error('debug_unavailable', 'อ่านประวัติ API ไม่สำเร็จ', 503); }
        } finally {
            $wpdb->suppress_errors($previous);
        }
        $items = array_slice($rows, 0, self::PAGE_SIZE);
        foreach ($items as &$item) {
            $item['job_ids'] = $item['job_ids'] === '' ? [] : explode(',', $item['job_ids']);
        }
        unset($item);
        $routes = $kind === 'rest' ? array_keys(self::$routes) : [];
        sort($routes, SORT_STRING);
        $result = ['items' => $items, 'has_more' => count($rows) > self::PAGE_SIZE, 'routes' => $routes, 'enabled' => $kind === 'cloudflare' || self::restEnabled()];
        if ($kind === 'cloudflare' && $items === [] && $status === '' && $page === '1' && $runId === '') {
            $queue = CachePurge::summary();
            $result['queue_state'] = $queue['operational_state'];
            $result['queue_pending'] = $queue['pending'];
        }
        return $result;
    }

    public static function prune(): void {
        if (!self::ready()) { return; }
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE (kind='cloudflare' AND occurred < %d) OR (kind<>'cloudflare' AND occurred < %d)", time()-self::CLOUDFLARE_DAYS*DAY_IN_SECONDS,time()-self::DAYS*DAY_IN_SECONDS));
        foreach (['cloudflare', 'rest'] as $kind) {
            $oldest = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE kind=%s ORDER BY id DESC LIMIT 1 OFFSET %d", $kind, self::LIMIT - 1));
            if ($oldest) { $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE kind=%s AND id<%d", $kind, $oldest)); }
        }
    }
}
