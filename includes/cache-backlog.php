<?php
declare(strict_types=1);
namespace SDD;

final class CacheBacklog {
    private const OPTION = 'sdd_cache_backlog_run';
    public const URL_LIMIT = 10;
    public const WAIT_SECONDS = 61;

    public static function state(): ?array {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s", self::OPTION));
        if ($wpdb->last_error) { throw new \RuntimeException('backlog_read'); }
        return $raw === null ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }

    private static function replace(?array $old, array $new): bool {
        global $wpdb;
        $json = wp_json_encode($new);
        $written = $old === null
            ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,%s,'no')", self::OPTION, $json))
            : $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s", $json, self::OPTION, wp_json_encode($old)));
        if ($written === false) { throw new \RuntimeException('backlog_write'); }
        return $written === 1;
    }

    public static function open(?array $run): bool {
        return $run !== null && in_array($run['state'], ['running','paused'], true);
    }

    public static function active(?array $run): bool {
        return $run !== null && $run['state'] === 'running';
    }

    public static function filters(?array $run, string $alias = ''): string {
        if (!$run) { return ''; }
        $column = $alias === 'j' ? 'j.' : '';
        return " AND {$column}id<=" . (int)$run['upper'] . " AND {$column}mode='" . (($run['mode']??'live')==='dry_run'?'dry_run':'live') . "'";
    }

    /** Only saved URL payloads belong to a paced run. Prefix coverage stays pending. */
    public static function urlTarget(): string {
        return "(CASE WHEN JSON_VALID(t.payload_json) THEN JSON_EXTRACT(t.payload_json,'$.kind') IS NULL ELSE 0 END)";
    }

    public static function targetFilter(?array $run): string {
        return ($run['scope']??'url')==='all' ? '1=1' : self::urlTarget();
    }

    private static function hasUrlWork(array $run): string {
        $targets = CacheSchema::table('targets');
        $url = self::targetFilter($run);
        return "(j.enumerated=0 OR EXISTS (SELECT 1 FROM $targets t WHERE t.outbox_id=j.id
            AND t.status IN ('pending','processing','retry_wait') AND $url))";
    }

    public static function compatible(array $run, array $settings): bool {
        $expanded=($run['scope']??'url')==='all';
        if (!$expanded && ($settings['dispatch_enabled'] || $settings['dry_run'])) return false;
        if ($expanded && (($run['mode']??'live') !== ($settings['dry_run']?'dry_run':'live'))) return false;
        return $run['zone'] === CloudflareClient::zone() && $run['home'] === home_url('/')
            && ($settings['dry_run'] || (CachePurge::liveVerified() && CloudflareClient::configured() && !CachePurge::originError($settings)));
    }

    public static function beginRound(array $run): bool {
        if ($run['worker_started_at']) {
            // The caller owns the queue lock; the earlier worker is no longer holding it.
            self::finishRound($run['id'], 'interrupted');
            return false;
        }
        return self::replace($run, array_replace($run, ['worker_started_at'=>time()]));
    }

    public static function reserve(string $id): bool {
        $run = self::state();
        if (!self::active($run) || $run['id'] !== $id || $run['next_at'] > time() || !self::compatible($run, CachePurge::settings())) { return false; }
        return self::replace($run, array_replace($run, [
            'next_at'=>time()+self::WAIT_SECONDS, 'reserved_in_round'=>true,
            'pause_after_request'=>$run['pace']==='once',
        ]));
    }

    public static function finishRound(string $id, string $reason = ''): void {
        for ($attempt=0; $attempt<3; $attempt++) {
            $run = self::state();
            if (!$run || $run['id'] !== $id) { return; }
            $next = array_replace($run, ['worker_started_at'=>0,'reserved_in_round'=>false]);
            if (!empty($run['reserved_in_round'])) {
                $next['next_at'] = max($next['next_at'], time()+self::WAIT_SECONDS);
            }
            if (self::active($run)) {
                if ($reason !== '') {
                    $next['state'] = 'paused';
                    $next['reason'] = $reason;
                } elseif (!self::remaining($run)) {
                    $next['state'] = 'finished';
                    $next['reason'] = 'urls_complete';
                } elseif ($run['pause_after_request']) {
                    $next['state'] = 'paused';
                    $next['reason'] = 'single_round';
                }
            }
            $next['pause_after_request'] = false;
            if ($next === $run || self::replace($run, $next)) { return; }
        }
    }

    private static function remaining(array $run): bool {
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $urlWork = self::hasUrlWork($run);
        $found = $wpdb->get_var("SELECT 1 FROM $jobs j WHERE j.status IN ('pending','enumerating','processing','retry_wait') AND $urlWork" . self::filters($run,'j') . ' LIMIT 1');
        if ($wpdb->last_error) { throw new \RuntimeException('backlog_read'); }
        return $found !== null;
    }

    private static function totals(array $run, bool $targets = false): array {
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $filter = self::filters($run, 'j');
        $urlWork = self::hasUrlWork($run);
        $counts = $wpdb->get_row("SELECT COUNT(CASE WHEN j.status IN ('pending','enumerating','processing') AND $urlWork THEN 1 END) AS ready,
             COUNT(CASE WHEN j.status='retry_wait' AND $urlWork THEN 1 END) AS waiting,
             COUNT(CASE WHEN j.status='needs_attention' THEN 1 END) AS attention,
             COUNT(CASE WHEN j.enumerated=0 AND j.status IN ('pending','enumerating','processing','retry_wait') THEN 1 END) AS unprepared
             FROM $jobs j WHERE 1=1 $filter", ARRAY_A);
        if (!$counts || $wpdb->last_error) { throw new \RuntimeException('backlog_read'); }
        $result = array_map('intval', $counts);
        if ($targets) {
            $table = CacheSchema::table('targets');
            $url = self::targetFilter($run);
            $exact=self::urlTarget();
            $prepared = $wpdb->get_row("SELECT COUNT(DISTINCT CASE WHEN $url THEN t.target_hash END) AS prepared_unique,
                COUNT(DISTINCT CASE WHEN NOT $url THEN t.outbox_id END) AS jobs_with_other_targets,
                COUNT(DISTINCT CASE WHEN $exact THEN t.target_hash END) AS prepared_urls,
                COUNT(DISTINCT CASE WHEN NOT $exact THEN t.target_hash END) AS prepared_prefixes
                FROM $jobs j JOIN $table t ON j.id=t.outbox_id AND t.status IN ('pending','processing','retry_wait')
                WHERE j.status IN ('pending','enumerating','processing','retry_wait') $filter", ARRAY_A);
            if (!$prepared || $wpdb->last_error) { throw new \RuntimeException('backlog_read'); }
            $result += array_map('intval',$prepared);
        }
        return $result;
    }

    /** Called under the dispatch lock after an accepted zone purge. */
    public static function settleCoveredRun(): void {
        $run=self::state();
        if (!self::open($run)||self::remaining($run)) return;
        self::replace($run,array_replace($run,['state'=>'finished','reason'=>'urls_complete','worker_started_at'=>0,'reserved_in_round'=>false,'pause_after_request'=>false]));
    }

    public static function status(): array|\WP_Error {
        if (!CacheSchema::ready()) { return API::error('cache_unavailable','คิวไม่พร้อม',503); }
        try { return self::response(self::state()); }
        catch (\Throwable) { return self::error(); }
    }

    private static function response(?array $run, bool $includeCounts = true): array {
        $status = $run ? array_intersect_key($run, array_flip(['id','upper','state','pace','reason','next_at','worker_started_at','scope','mode'])) : null;
        if ($includeCounts && $status && self::open($run)) { $status['counts'] = self::totals($run); }
        $throttle = (int)get_option('sdd_cache_throttle_until', 0);
        if ($status) { $status['next_at'] = max($status['next_at'], $throttle); }
        return ['run'=>$status];
    }

    private static function error(): \WP_Error {
        return API::error('backlog_unavailable','อ่านหรือบันทึกสถานะการทยอยส่งไม่ได้ กรุณารีเฟรช',503);
    }

    public static function command(mixed $in): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        if (!is_array($in) || !is_string($in['action']??null) || array_diff(array_keys($in), ['action','id','pace','scope'])) {
            return API::error('invalid_input','ตรวจข้อมูลการทยอยส่งอีกครั้ง',400);
        }
        $action = $in['action'];
        if ((isset($in['scope'])&&!in_array($in['scope'],['url','all'],true)) || !in_array($action, ['preview','start','pause','resume','stop'], true)
            || ($action!=='preview' && (!is_string($in['id']??null) || !preg_match('/^[a-f0-9-]{36}$/D',$in['id'])))
            || (in_array($action,['start','resume'],true) && !in_array($in['pace']??null,['once','continuous'],true))) {
            return API::error('invalid_input','ตรวจข้อมูลการทยอยส่งอีกครั้ง',400);
        }
        try {
            if ($action==='pause' || $action==='stop') { return self::pause($in['id'], $action==='stop'); }
            if (!CacheSchema::ready()) { return API::error('cache_unavailable','คิวไม่พร้อม',503); }
            $settings = CachePurge::settings();
            $identity = ['home'=>home_url('/'), 'zone'=>CloudflareClient::zone(),'scope'=>($in['scope']??'url')==='all'?'all':'url','mode'=>$settings['dry_run']?'dry_run':'live'];
            if ($action!=='preview') {
                $candidate=$action==='start'?get_transient('sdd_backlog_'.$in['id']):self::state();
                if (is_array($candidate)) { $identity['scope']=$candidate['scope']??'url';$identity['mode']=$candidate['mode']??'live'; }
            }
            if (!self::compatible($identity, $settings) || !CachePurge::schedulerReady()) {
                return API::error('backlog_not_ready','พักการส่งอัตโนมัติและตรวจการเชื่อมต่อ Cloudflare ก่อนทยอยส่งงานค้าง',409);
            }
            if ($action==='preview') { return self::preview($identity); }
            return CachePurge::withDispatchLock(static function () use ($action,$in,$identity) {
                $old = self::state();
                if (!self::compatible($identity, CachePurge::settings())) { return API::error('backlog_not_ready','การตั้งค่าคิวเปลี่ยน กรุณารีเฟรช',409); }
                if ($action==='start') {
                    if (self::open($old)) { return self::conflict(); }
                    $next = get_transient('sdd_backlog_'.$in['id']);
                    if (!is_array($next) || $next['actor']!==get_current_user_id() || $next['zone']!==$identity['zone'] || $next['home']!==$identity['home']) {
                        return API::error('backlog_preview_expired','ตรวจจำนวนงานค้างอีกครั้งก่อนยืนยัน',409);
                    }
                    $next += ['next_at'=>(int)($old['next_at']??0)];
                } else {
                    if (!$old || $old['id']!==$in['id'] || $old['state']!=='paused') { return self::conflict(); }
                    if (!self::compatible($old, CachePurge::settings())) {
                        return API::error('backlog_configuration_changed','การตั้งค่าเว็บไซต์เปลี่ยน กรุณาจบรอบนี้และตรวจคิวใหม่',409);
                    }
                    $next = $old;
                }
                $next = array_replace($next, [
                    'state'=>'running','pace'=>$in['pace'],'reason'=>'','worker_started_at'=>0,'pause_after_request'=>false,'reserved_in_round'=>false,
                ]);
                if (!self::remaining($next)) { $next['state']='finished'; $next['reason']='urls_complete'; }
                if (!self::replace($old,$next)) { return self::conflict(); }
                if ($action==='start') { delete_transient('sdd_backlog_'.$in['id']); }
                CachePurge::kick();
                return self::response($next);
            });
        } catch (\Throwable) { return self::error(); }
    }

    private static function preview(array $identity): array|\WP_Error {
        if (self::open(self::state())) { return self::conflict(); }
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $id = wp_generate_uuid4();
        $upper = (int)$wpdb->get_var("SELECT MAX(id) FROM $jobs");
        if ($wpdb->last_error) { throw new \RuntimeException('backlog_read'); }
        $run = $identity + ['upper'=>$upper,'id'=>$id,'actor'=>get_current_user_id()];
        $counts = self::totals($run, true);
        if ($counts['ready']+$counts['waiting']>0) {
            set_transient('sdd_backlog_'.$id, $run, 300);
        }
        return ['id'=>$id,'upper'=>$upper,'counts'=>$counts];
    }

    private static function pause(string $id, bool $stop): array|\WP_Error {
        for ($attempt=0; $attempt<3; $attempt++) {
            $run = self::state();
            if (!self::open($run) || $run['id']!==$id) { return self::conflict(); }
            $next = array_replace($run, ['state'=>$stop?'stopped':'paused','reason'=>'manual']);
            if ($next===$run || self::replace($run, $next)) { return self::response($next, false); }
        }
        return self::conflict();
    }

    private static function conflict(): \WP_Error {
        return API::error('backlog_changed','สถานะการทยอยส่งเปลี่ยนแล้ว กรุณารีเฟรช',409);
    }
}
