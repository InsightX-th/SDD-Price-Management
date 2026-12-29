<?php
declare(strict_types=1);
namespace SDD;

/** Durable post-commit invalidation. Price operation results are immutable and independent. */
final class CachePurge {
    private const ENUMERATION_LIMIT = 20;
    private const DISPATCH_LIMIT = 20;
    private const ROUND_SECONDS = 25;
    private const HTTP_RESERVE_SECONDS = 15;
    private static float $workerStarted = 0;
    private static array $workerProgress = [];
    private static function progress(string $stage,array $details = []): void {
        self::$workerProgress=array_replace(self::$workerProgress,$details,[
            'stage'=>$stage,'updated_at'=>time(),
            'elapsed_ms'=>(int)round(max(0,microtime(true)-self::$workerStarted)*1000),
        ]);
        // Diagnostics cannot fail the queue or expose SQL, URLs or credentials.
        try{update_option('sdd_cache_worker_progress',self::$workerProgress,false);}catch(\Throwable){}
    }
    private static function workerProgress(): ?array {
        $value=get_option('sdd_cache_worker_progress');
        if(!is_array($value)||!in_array($value['stage']??null,['start','enumerate','select','select_done','claim','http','acknowledge','settle','finish'],true)
            ||!in_array($value['state']??null,['running','completed','yielded','failed'],true)){return null;}
        $result=['stage'=>$value['stage'],'state'=>$value['state']];
        foreach(['started_at','updated_at','elapsed_ms','job_id','prepared','claimed','acknowledged'] as $key){$result[$key]=max(0,(int)($value[$key]??0));}
        foreach (['select_started_at','select_ms','selected','claim_started_at','claim_ms'] as $key) {
            if (isset($value[$key])) { $result[$key] = max(0, (int)$value[$key]); }
        }
        if (in_array($value['reason'] ?? null, ['no_due_targets','no_valid_targets','no_owned_targets','round_budget'], true)) {
            $result['reason'] = $value['reason'];
        }
        if (in_array($value['database_error'] ?? null, ['timeout','lock_wait','deadlock','connection_lost','connection_limit','permission','schema','unknown'], true)) {
            $result['database_error'] = $value['database_error'];
        }
        return $result;
    }
    private static function databaseErrorCategory(string $message): string {
        return match (true) {
            preg_match('/lock wait|lock timeout/i', $message) === 1 => 'lock_wait',
            preg_match('/deadlock/i', $message) === 1 => 'deadlock',
            preg_match('/gone away|lost connection|connection (?:refused|reset|closed)/i', $message) === 1 => 'connection_lost',
            preg_match('/too many connections|max_user_connections/i', $message) === 1 => 'connection_limit',
            preg_match('/access denied|command denied/i', $message) === 1 => 'permission',
            preg_match('/unknown column|table .*doesn.t exist/i', $message) === 1 => 'schema',
            preg_match('/timed? out|timeout|maximum statement execution time/i', $message) === 1 => 'timeout',
            default => 'unknown',
        };
    }
    public static function settings(): array {
        $saved=(array)get_option('sdd_cache_settings', []);
        return array_replace(['purge_mode'=>!empty($saved['capture_enabled'])||!empty($saved['dispatch_enabled'])?'automatic':'hybrid','capture_enabled'=>false,'dispatch_enabled'=>false,'dry_run'=>true,'inventory_ack'=>false,'per_page'=>12,'devices'=>[],'extra_urls'=>[],'purge_page_urls'=>false], $saved);
    }
    public static function originError(array $settings): ?\WP_Error {
        if (!$settings['dry_run'] && wp_parse_url(home_url('/'), PHP_URL_SCHEME) !== 'https') {
            return API::error('cache_https_required','เว็บไซต์ใช้ HTTP จึงเปิดอัปเดตราคาหน้าร้านโหมดส่งจริงไม่ได้ ให้ใช้โหมดทดลองหรือเปิด HTTPS ก่อน',503,['retryable_before_write'=>true]);
        }
        return null;
    }
    public static function boot(): void {
        add_filter('cron_schedules', static function ($s) { $s['sdd_cache_minute']=['interval'=>60,'display'=>'SoundDD cache recovery']; return $s; });
        add_action('sdd_cache_dispatch',[self::class,'dispatch']);
        add_action('sdd_cache_recover',[self::class,'recover']);
        add_action('sdd_business_retention',[self::class,'prune']);
        add_action('init',[self::class,'schedule'],30);
        add_action('admin_init',static function () {
            if (current_user_can('manage_options') && get_option('sdd_cache_schema_version') !== CacheSchema::VERSION) { CacheSchema::migrate(); }
        });
    }
    public static function schedule(): void {
        if (get_option('sdd_cache_schema_version') !== CacheSchema::VERSION) { return; }
        if (!wp_next_scheduled('sdd_cache_recover')) { wp_schedule_event(time()+60,'sdd_cache_minute','sdd_cache_recover'); }
    }
    public static function deactivate(): void {
        wp_clear_scheduled_hook('sdd_cache_recover'); wp_clear_scheduled_hook('sdd_cache_dispatch');
        if (function_exists('as_unschedule_all_actions')) { as_unschedule_all_actions('sdd_cache_dispatch',[],'sdd-cache'); }
    }
    /** Called before final COMMIT. Failure must roll back both the price and the outbox. */
    public static function capture(int $product, int $parent, string $item, string $operation, string $source): void {
        $settings = self::settings(); if (!$settings['capture_enabled']) { return; }
        if (!CacheSchema::ready()) { throw new \RuntimeException('cache_outbox_unavailable'); }
        $p = wc_get_product($product);
        if (!$p) { throw new \RuntimeException('cache_product_unavailable'); }
        $snapshot = CacheURLs::snapshot($p,$settings); $now=time(); global $wpdb;
        $ok = $wpdb->insert(CacheSchema::table('outbox'),[
            'item_id'=>$item,'operation_id'=>$operation,'product_id'=>$product,'parent_id'=>$parent,'source'=>$source,
            'mode'=>$settings['dry_run']?'dry_run':'live','status'=>'pending','snapshot_json'=>wp_json_encode($snapshot),
            'lease_until'=>$now+5,'created_at'=>$now,'updated_at'=>$now,
        ]);
        if ($ok === false) { throw new \RuntimeException('cache_outbox_insert'); }
    }
    private static function backlog(): ?array {
        return class_exists(CacheBacklog::class) ? CacheBacklog::state() : null;
    }

    public static function withDispatchLock(callable $callback): mixed {
        global $wpdb;
        $lock = self::dispatchLock();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))!=='1') {
            return API::error('cache_busy','ระบบกำลังส่งงาน กรุณาลองอีกครั้ง',409);
        }
        try { return $callback(); }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
    }

    private static function autoFilter(array $settings,string $alias='j'): string {
        if (!$settings['dispatch_enabled'] || $settings['purge_mode']==='manual') return ' AND 1=0';
        $column=$alias===''?'source':$alias.'.source';
        return $settings['purge_mode']==='hybrid'?" AND $column IN ('temporary_start','temporary_restore','price_update')":'';
    }

    private static function due(string $filter,string $targetFilter=''): ?int {
        global $wpdb;
        $j=CacheSchema::table('outbox');$t=CacheSchema::table('targets');
        $value=$wpdb->get_var("SELECT MIN(due_at) FROM (SELECT MIN(j.lease_until) AS due_at FROM $j j WHERE j.enumerated=0 AND j.status IN ('pending','enumerating') $filter UNION ALL SELECT MIN(GREATEST(t.next_attempt_at,t.lease_until)) FROM $t t JOIN $j j ON j.id=t.outbox_id WHERE j.enumerated=1 AND j.status IN ('processing','retry_wait') AND t.status IN ('pending','processing','retry_wait') $filter $targetFilter) cache_due");
        if ($wpdb->last_error) throw new \RuntimeException('queue_read');
        return $value===null?null:(int)$value;
    }

    /** Best effort only: exceptions here must never enter the committed writer's failure handler. */
    public static function kick(): void {
        try {
            if (!self::schedulerReady()) { return; }
            $run=self::backlog();$settings=self::settings();
            if (!CacheSchema::ready()) return;
            $scoped=$run&&CacheBacklog::open($run);
            $legacy=$scoped&&($run['scope']??'url')==='url';
            $due=$legacy?null:self::due(self::autoFilter($settings));
            if ($scoped&&CacheBacklog::active($run)) {
                $manual=self::due(CacheBacklog::filters($run,'j'),' AND '.CacheBacklog::targetFilter($run));
                $manual=max((int)$manual,(int)$run['next_at']);
                $due=$due===null?$manual:min($due,$manual);
            }
            if ($due===null) return;
            $at=max(time()+5,$due,(int)get_option('sdd_cache_throttle_until',0));
            // A later retry must not delay a newly committed, earlier job. Ignore running actions.
            $pending=function_exists('as_get_scheduled_actions')?as_get_scheduled_actions(['hook'=>'sdd_cache_dispatch','group'=>'sdd-cache','status'=>'pending','date'=>$at,'date_compare'=>'<=','per_page'=>1],'ids'):[];
            if (!$pending) { as_schedule_single_action($at,'sdd_cache_dispatch',[],'sdd-cache'); }
        } catch (\Throwable) { self::log('scheduler_unavailable'); }
    }
    public static function recover(): void {
        // Recovery does not require an administrator browser tab and does not modify prices.
        if (CacheSchema::ready()) {
            global $wpdb;
            $lock = self::dispatchLock();
            if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1') {
                try {
                    $jobs = CacheSchema::table('outbox');
                    $targets = CacheSchema::table('targets');
                    // Repair interrupted acknowledgements and jobs stranded by older releases.
                    $active = "SELECT 1 FROM $targets t WHERE t.outbox_id=j.id AND t.status IN ('pending','processing','retry_wait')";
                    $resume = self::settings()['dispatch_enabled'] ? "OR (j.status='needs_attention' AND j.error_code NOT IN ('configuration_changed','enumeration_failed') AND EXISTS ($active))" : '';
                    $ids = $wpdb->get_col("SELECT j.id FROM $jobs j WHERE j.enumerated=1
                        AND ((j.status IN ('processing','retry_wait') AND NOT EXISTS ($active))
                            $resume)
                        ORDER BY j.id LIMIT 25");
                    self::settleMany(array_map('intval',$ids));
                } catch(\Throwable){self::log('worker_failure');}
                finally {
                    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
                }
            }
        }
        self::kick();
    }
    private static function dispatchLock(): string {
        global $wpdb;
        return 'sdd:cf:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 40);
    }
    private static function log(string $code): void {
        try {
            if (!function_exists('wc_get_logger') || !SystemLogs::claimLogEmission()) { return; }
            $event=str_starts_with($code,'settings_changed_')?'cache_settings_changed':(str_starts_with($code,'retry_job_')?'cache_retry_requested':($code==='scheduler_unavailable'?'cache_scheduler_failure':'cache_purge_failure'));
            wc_get_logger()->warning($event,['source'=>SystemLogs::SOURCE,'request_id'=>API::requestId()]);
        } catch (\Throwable) { /* Logging is never a price or queue transaction. */ }
    }
    private static function failJob(int $id, string $code, string $token = ''): void {
        global $wpdb; $where=['id'=>$id]; if ($token !== '') { $where['lease_token']=$token; }
        $wpdb->update(CacheSchema::table('outbox'),['status'=>'needs_attention','error_code'=>$code,'lease_token'=>'','lease_until'=>0,'updated_at'=>time()],$where);
        self::log($code);
    }
    private static function compatible(array $job, array $snapshot, array $settings): bool {
        return ($job['mode']==='dry_run') === $settings['dry_run'] && ($snapshot['home']??'') === home_url('/') && ($job['mode']==='dry_run' || ($snapshot['zone']??'')===CloudflareClient::zone());
    }
    private static function enumerate(array $settings, ?array $run = null): bool {
        global $wpdb; $jobs=CacheSchema::table('outbox'); $targets=CacheSchema::table('targets'); $now=time();
        self::progress('enumerate');
        $filter = $run ? CacheBacklog::filters($run) : self::autoFilter($settings,'');
        $job=$wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE enumerated=0 AND status IN ('pending','enumerating') AND lease_until<=%d $filter ORDER BY id LIMIT 1",$now),ARRAY_A);
        if($wpdb->last_error){throw new \RuntimeException('enumeration_read');}
        if (!$job) { return false; }
        $id=(int)$job['id']; $token=wp_generate_uuid4();
        self::progress('enumerate',['job_id'=>$id]);
        $lease=$wpdb->query($wpdb->prepare("UPDATE $jobs SET lease_token=%s,lease_until=%d,status='enumerating',updated_at=%d WHERE id=%d AND lease_until<=%d AND status IN ('pending','enumerating')",$token,$now+60,$now,$id,$now));
        if($lease===false){throw new \RuntimeException('enumeration_claim');}
        if($lease!==1){return true;}
        try {
            $snapshot=json_decode($job['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
            if (!self::compatible($job,$snapshot,$settings)) { self::failJob($id,'configuration_changed',$token); return true; }
            $batch=CacheURLs::batch($snapshot,(int)$job['enumeration_cursor'],self::ENUMERATION_LIMIT);
            $values=[];
            foreach ($batch['items'] as $file) {
                if (!CacheURLs::validPayload($file,$job['mode']==='dry_run')) { throw new \RuntimeException('unsafe_target'); }
                $json=wp_json_encode($file); $hash=hash('sha256',$json);
                // A crash after inserting some targets repeats safely from the persisted cursor.
                $values[]=$wpdb->prepare("(%d,%s,%s,'pending',%d)",$id,$hash,$json,$now);
            }
            if($values&&$wpdb->query("INSERT INTO $targets (outbox_id,target_hash,payload_json,status,next_attempt_at) VALUES ".implode(',',$values).' ON DUPLICATE KEY UPDATE id=id')===false){throw new \RuntimeException('enumeration_database');}
            if ($wpdb->update($jobs,['enumeration_cursor'=>$batch['cursor'],'enumerated'=>$batch['done']?1:0,'status'=>$batch['done']?'processing':'enumerating','lease_token'=>'','lease_until'=>0,'updated_at'=>$now],['id'=>$id,'lease_token'=>$token])!==1) { throw new \RuntimeException('enumeration_lease'); }
            self::progress('enumerate',['prepared'=>count($batch['items'])]);
        } catch (\Throwable) { self::failJob($id,'enumeration_failed',$token); }
        return true;
    }
    private static function settle(int $id): void {
        self::settleMany([$id]);
    }
    private static function settleMany(array $ids): void {
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn($id)=>$id>0)));
        if(!$ids){return;}
        $safe=implode(',',$ids);
        global $wpdb; $t=CacheSchema::table('targets'); $j=CacheSchema::table('outbox');
        $jobs=$wpdb->get_results("SELECT id,mode,enumerated FROM $j WHERE id IN ($safe) AND enumerated=1 AND status IN ('pending','enumerating','processing','retry_wait','needs_attention')",ARRAY_A);
        if($wpdb->last_error){throw new \RuntimeException('status_read');}
        if(!$jobs){return;}
        $counts=$wpdb->get_results("SELECT outbox_id,status,COUNT(*) AS n,MIN(error_code) AS error_code FROM $t WHERE outbox_id IN ($safe) GROUP BY outbox_id,status",ARRAY_A);
        if($wpdb->last_error){throw new \RuntimeException('status_read');}
        $groups=[];foreach($counts as $count){$groups[(int)$count['outbox_id']][$count['status']]=$count;}
        // One failed target must not strand later targets from the same product update.
        $pausedForCredentials = !self::settings()['dispatch_enabled'] && get_option('sdd_cache_pause_reason', '') !== '';
        $statuses=[];$errors=[];$settled=[];
        foreach($jobs as $job){
        $id=(int)$job['id'];$states=$groups[$id]??[];
        $status = !$states?'needs_attention':match (true) {
            $pausedForCredentials && isset($states['needs_attention']) => 'needs_attention',
            isset($states['retry_wait']) => 'retry_wait',
            isset($states['pending']) || isset($states['processing']) => 'processing',
            isset($states['needs_attention']) => 'needs_attention',
            default => $job['mode'] === 'dry_run' ? 'simulated' : 'accepted',
        };
        $error=!$states?'status_unavailable':($status==='needs_attention'?(string)($states['needs_attention']['error_code']??''):'');
        $statuses[]=$wpdb->prepare('WHEN %d THEN %s',$id,$status);$errors[]=$wpdb->prepare('WHEN %d THEN %s',$id,$error);$settled[]=$id;
        }
        $done=implode(',',$settled);
        if($wpdb->query("UPDATE $j SET status=CASE id ".implode(' ',$statuses)." ELSE status END,error_code=CASE id ".implode(' ',$errors).' ELSE error_code END,updated_at='.time()." WHERE id IN ($done) AND enumerated=1 AND status IN ('pending','enumerating','processing','retry_wait','needs_attention')")===false){throw new \RuntimeException('status_update');}
    }
    public static function dispatch(): void {
        try { $run = self::backlog(); }
        catch (\Throwable) { self::log('worker_failure'); return; }
        $scoped = $run && CacheBacklog::open($run);
        if ((!$scoped && !self::settings()['dispatch_enabled']) || !CacheSchema::ready()) { return; }
        // A connection-scoped lock bounds HTTP concurrency. No DB transaction is held during HTTP.
        global $wpdb; $lock = self::dispatchLock();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') { return; }
        self::$workerStarted=microtime(true);
        self::$workerProgress=['state'=>'running','started_at'=>time(),'job_id'=>0,'prepared'=>0,'claimed'=>0,'acknowledged'=>0];
        self::progress('start');
        $deadline=self::$workerStarted+self::ROUND_SECONDS;
        $runId = null;
        $runError = '';
        try {
            $settings = self::settings();
            $run = self::backlog();
            $scoped=$run&&CacheBacklog::open($run);
            $legacy=$scoped&&($run['scope']??'url')==='url';
            $autoDue=$legacy?null:self::due(self::autoFilter($settings));
            if ($scoped && ($legacy || $autoDue===null || $autoDue>time())) {
                if (!CacheBacklog::active($run) || !CacheBacklog::beginRound($run)) return;
                $runId=$run['id'];
                if (!CacheBacklog::compatible($run,$settings)) {$runError='connection';return;}
                if ($run['next_at']>time()) {self::progress('start',['state'=>'yielded']);return;}
            } elseif (!$settings['dispatch_enabled'] || $settings['purge_mode']==='manual') return;
            $zone = CloudflareClient::zone();
            update_option('sdd_cache_worker_at',time(),false);
            if ((int)get_option('sdd_cache_throttle_until',0)>time()) { self::progress('start',['state'=>'yielded']);return; }
            // Persist one small inventory slice; existing cursors and targets are retained.
            self::enumerate($settings, $runId ? $run : null);
            if(microtime(true)+self::HTTP_RESERVE_SECONDS>=$deadline){self::progress('enumerate',['state'=>'yielded']);return;}
            self::progress('select', ['job_id'=>0, 'select_started_at'=>time()]);
            $j=CacheSchema::table('outbox');$t=CacheSchema::table('targets');$now=time();$token=wp_generate_uuid4();
            $selectStarted = microtime(true);
            $filter = $runId ? CacheBacklog::filters($run, 'j').' AND '.CacheBacklog::targetFilter($run) : self::autoFilter($settings);
            $limit = $runId ? CacheBacklog::URL_LIMIT : self::DISPATCH_LIMIT;
            $suppress = $wpdb->suppress_errors();
            try {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT t.*,j.mode,j.snapshot_json FROM $t t JOIN $j j ON j.id=t.outbox_id WHERE j.enumerated=1 AND j.status IN ('processing','retry_wait') AND t.status IN ('pending','retry_wait','processing') AND t.next_attempt_at<=%d AND t.lease_until<=%d $filter ORDER BY t.id LIMIT %d",$now,$now,$limit),ARRAY_A);
                if ($wpdb->last_error || !is_array($rows)) { throw new \RuntimeException($wpdb->last_error); }
            } catch (\Throwable $error) {
                self::progress('select', [
                    'state'=>'failed',
                    'select_ms'=>(int)round((microtime(true)-$selectStarted)*1000),
                    'database_error'=>self::databaseErrorCategory($error->getMessage()),
                ]);
                self::log('worker_failure');
                $runError='queue_read';
                return;
            } finally {
                $wpdb->suppress_errors($suppress);
            }
            self::progress('select_done', [
                'select_ms'=>(int)round((microtime(true)-$selectStarted)*1000),
                'selected'=>count($rows),
            ]);
            if (!$rows) { self::progress('finish', ['state'=>'completed', 'reason'=>'no_due_targets']); return; }
            $claimed=[];$files=[];$invalidJobs=[];$payloadKind=null;
            foreach ($rows as $row) {
                $jobId = (int)$row['outbox_id'];
                if (isset($invalidJobs[$jobId])) { continue; }
                $snapshot=json_decode($row['snapshot_json'],true);$file=json_decode($row['payload_json'],true);
                if (!is_array($snapshot) || !self::compatible($row, $snapshot, $settings)
                    || ($row['mode'] === 'live' && ($snapshot['zone'] ?? '') !== $zone)) {
                    self::failJob($jobId, 'configuration_changed');
                    $invalidJobs[$jobId] = true;
                    continue;
                }
                if (!is_array($file) || !CacheURLs::validPayload($file, $settings['dry_run'])) {
                    $wpdb->update($t, ['status'=>'needs_attention','error_code'=>'unsafe_target','lease_token'=>'','lease_until'=>0], ['id'=>$row['id']]);
                    self::settle($jobId);
                    continue;
                }
                // Files and prefixes are separate Cloudflare requests. A failed request may only affect its own targets.
                $kind = $file['kind'] ?? 'file';
                if ($runId && ($run['scope']??'url')==='url' && $kind!=='file') { continue; }
                $payloadKind ??= $kind;
                if (!$settings['dry_run'] && $kind !== $payloadKind) { continue; }
                $claimed[]=$row;$files[$row['target_hash']]=$file;
            }
            if (!$claimed) { self::progress('finish', ['state'=>'completed', 'reason'=>'no_valid_targets']); return; }
            // A new manual run may cover many products with the same cache key.
            // Claim additional already-prepared references in this exact run, bounded
            // independently of the number of distinct payloads sent to Cloudflare.
            if ($runId && ($run['scope']??'url')==='all' && count($claimed)<200) {
                $hashes=array_filter(array_keys($files),static fn($hash)=>preg_match('/^[a-f0-9]{64}$/D',(string)$hash));
                if ($hashes) {
                    $keys=implode(',',array_map(fn($hash)=>$wpdb->prepare('%s',$hash),$hashes));
                    $seen=array_fill_keys(array_column($claimed,'id'),true);
                    $exclude=implode(',',array_map('intval',array_keys($seen)));
                    $extra=$wpdb->get_results($wpdb->prepare("SELECT t.*,j.mode,j.snapshot_json FROM $t t JOIN $j j ON j.id=t.outbox_id WHERE j.enumerated=1 AND j.status IN ('processing','retry_wait') AND t.status IN ('pending','retry_wait','processing') AND t.next_attempt_at<=%d AND t.lease_until<=%d AND t.target_hash IN ($keys) AND t.id NOT IN ($exclude) $filter ORDER BY t.id LIMIT %d",$now,$now,200-count($claimed)),ARRAY_A);
                    if ($wpdb->last_error) throw new \RuntimeException('queue_read');
                    foreach ($extra as $row) {
                        $snapshot=json_decode($row['snapshot_json'],true);$file=json_decode($row['payload_json'],true);
                        if (!is_array($snapshot)||!self::compatible($row,$snapshot,$settings)||!is_array($file)||!CacheURLs::validPayload($file,$settings['dry_run'])) continue;
                        if (isset($files[$row['target_hash']]) && $files[$row['target_hash']]===$file) $claimed[]=$row;
                    }
                }
            }
            // No target is claimed until enough time remains for the bounded HTTP call.
            if(microtime(true)+self::HTTP_RESERVE_SECONDS>=$deadline){self::progress('select_done',['state'=>'yielded','reason'=>'round_budget']);return;}
            self::progress('claim', ['claim_started_at'=>time()]);
            $claimStarted = microtime(true);
            $ids=implode(',',array_map(static fn($row)=>(int)$row['id'],$claimed));
            if($wpdb->query($wpdb->prepare("UPDATE $t SET status='processing',lease_token=%s,lease_until=%d,attempts=attempts+1 WHERE id IN ($ids) AND lease_until<=%d AND status IN ('pending','retry_wait','processing')",$token,$now+60,$now))===false){throw new \RuntimeException('claim_failed');}
            $owned=$wpdb->get_col($wpdb->prepare("SELECT id FROM $t WHERE id IN ($ids) AND lease_token=%s AND status='processing'",$token));
            if($wpdb->last_error){throw new \RuntimeException('claim_read');}
            $owned=array_map('intval',$owned);$claimed=array_values(array_filter($claimed,static fn($row)=>in_array((int)$row['id'],$owned,true)));
            $claimMs = (int)round((microtime(true)-$claimStarted)*1000);
            if (!$claimed) { self::progress('finish', ['state'=>'completed', 'reason'=>'no_owned_targets', 'claim_ms'=>$claimMs]); return; }
            $files=[];foreach($claimed as $row){$files[$row['target_hash']]=json_decode($row['payload_json'],true);}
            self::progress('claim',['claimed'=>count($claimed), 'claim_ms'=>$claimMs]);
            $elapsedBudget = microtime(true)+self::HTTP_RESERVE_SECONDS>=$deadline;
            if ($elapsedBudget || ($runId && !CacheBacklog::reserve($runId))){
                // No HTTP has been sent. Return these leases without consuming an attempt.
                if($wpdb->query($wpdb->prepare("UPDATE $t SET status='pending',lease_token='',lease_until=0,attempts=GREATEST(0,attempts-1) WHERE id IN ($ids) AND lease_token=%s AND status='processing'",$token))===false){throw new \RuntimeException('claim_release');}
                self::progress('claim',['state'=>'yielded','reason'=>'round_budget']);return;
            }
            self::progress('http');
            if (!$settings['dry_run'] && !self::liveVerified()) { $result=['ok'=>false,'permanent'=>true,'code'=>'live_not_verified','retry_after'=>0]; }
            else { $result=$settings['dry_run']?['ok'=>true,'permanent'=>false,'code'=>'','retry_after'=>0]:CloudflareClient::purge(array_values($files), $zone, array_column($claimed, 'outbox_id'), $runId); }
            $now=time(); // Retry-After starts when the response arrives, not before enumeration/HTTP.
            if (!$result['ok']) { self::log($result['code']); }
            $delay=max((int)$result['retry_after'],5);
            if ($result['code']==='cloudflare_429') { update_option('sdd_cache_throttle_until',$now+$delay,false); }
            // Permanent authorization errors pause dispatch globally until administrator intervention.
            $authRejected = in_array($result['code'], ['cloudflare_401','cloudflare_403','cloudflare_404'], true);
            if ($authRejected) {
                $runError='connection';
                // Another request may have saved new credentials while this HTTP call was in flight.
                wp_cache_delete_multiple(['sdd_cf_connection', 'sdd_cf_verification_failure', 'notoptions'], 'options');
            }
            $failedActiveCredential = $authRejected && (!CloudflareClient::hasSavedCredentials() || !CloudflareClient::verified());
            if (!$result['ok'] && ($failedActiveCredential || in_array($result['code'], ['live_not_verified','configuration'], true))) {
                $runError='connection';
                update_option('sdd_cache_pause_reason', $result['code'], false);
                $paused = self::settings();
                $paused['dispatch_enabled'] = false;
                update_option('sdd_cache_settings', $paused, false);
            }
            // Acknowledge the whole HTTP result in one statement, guarded by our lease.
            self::progress('acknowledge');
            $jobs=[];$statuses=[];$retryTimes=[];
            foreach ($claimed as $row) {
                $attempt=(int)$row['attempts']+1;
                $status=$result['ok']?($row['mode']==='dry_run'?'simulated':'accepted'):($result['permanent']||$attempt>=8?'needs_attention':'retry_wait');
                $wait=max($delay,min(3600,15*(2**min($attempt,8)))+wp_rand(0,10));
                $statuses[]=$wpdb->prepare('WHEN %d THEN %s',(int)$row['id'],$status);
                $retryTimes[]=$wpdb->prepare('WHEN %d THEN %d',(int)$row['id'],$now+$wait);
                $jobs[(int)$row['outbox_id']]=true;
            }
            $accepted=$result['ok']?(string)$now:'NULL';
            $ack=$wpdb->query($wpdb->prepare("UPDATE $t SET status=CASE id ".implode(' ',$statuses)." ELSE status END,next_attempt_at=CASE id ".implode(' ',$retryTimes)." ELSE next_attempt_at END,accepted_at=$accepted,error_code=%s,lease_token='',lease_until=0 WHERE id IN ($ids) AND lease_token=%s AND status='processing'",$result['code'],$token));
            if($ack!==count($claimed)){throw new \RuntimeException('acknowledgement_failed');}
            self::progress('settle',['acknowledged'=>$ack]);
            self::settleMany(array_keys($jobs));
        } catch (\Throwable) { $runError='worker_failure';self::progress(self::$workerProgress['stage'],['state'=>'failed']);self::log('worker_failure'); }
        finally {
            if(self::$workerProgress['state']==='running'){self::progress('finish',['state'=>'completed']);}
            try {
                if ($runId) { CacheBacklog::finishRound($runId, $runError); }
            } catch (\Throwable) { self::log('worker_failure'); }
            finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
            self::kick();
        }
    }
    public static function zoneChangeBlocked(string $zone): bool {
        if ($zone === CloudflareClient::zone() || !CacheSchema::ready()) { return false; }
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $pending = $wpdb->get_var("SELECT 1 FROM $jobs WHERE mode='live' AND status NOT IN ('accepted','simulated','closed') LIMIT 1");
        return $wpdb->last_error !== '' || $pending !== null;
    }
    public static function liveVerified(): bool {
        if (CloudflareClient::hasSavedCredentials()) { return CloudflareClient::verified(); }
        $reason = (string)get_option('sdd_cache_pause_reason', '');
        return defined('SDD_CF_LIVE_VERIFIED') && SDD_CF_LIVE_VERIFIED === true
            && !in_array($reason, ['cloudflare_401','cloudflare_403','cloudflare_404'], true);
    }
    /** Snapshot visible committed jobs before a zone-wide request. Caller owns dispatch lock. */
    public static function zoneCoverage(string $zone): array {
        if (!CacheSchema::ready()) throw new \RuntimeException('coverage_unavailable');
        global $wpdb;
        $jobs=CacheSchema::table('outbox');
        $rows=$wpdb->get_results("SELECT id,snapshot_json FROM $jobs WHERE mode='live' AND status NOT IN ('accepted','simulated','closed')",ARRAY_A);
        if ($wpdb->last_error) throw new \RuntimeException('coverage_read');
        $ids=[];
        foreach ($rows as $row) {
            $snapshot=json_decode($row['snapshot_json'],true);
            if (is_array($snapshot) && ($snapshot['zone']??'')===$zone && ($snapshot['home']??'')===home_url('/')) $ids[]=(int)$row['id'];
        }
        return $ids;
    }

    public static function acknowledgeZoneCoverage(array $ids): int|false {
        if (!$ids) return 0;
        global $wpdb;
        $jobs=CacheSchema::table('outbox');$targets=CacheSchema::table('targets');$count=0;$now=time();
        if ($wpdb->query('START TRANSACTION')===false) return false;
        try {
            foreach (array_chunk($ids,200) as $chunk) {
                $in=implode(',',array_map('intval',$chunk));
                if ($wpdb->query("UPDATE $targets SET status='accepted',accepted_at=$now,lease_token='',lease_until=0,error_code='covered_by_zone_purge' WHERE outbox_id IN ($in) AND status IN ('pending','processing','retry_wait','needs_attention')")===false) throw new \RuntimeException();
                $n=$wpdb->query("UPDATE $jobs SET status='accepted',enumerated=1,updated_at=$now,lease_token='',lease_until=0,error_code='covered_by_zone_purge' WHERE id IN ($in) AND status NOT IN ('accepted','simulated','closed') AND mode='live'");
                if ($n===false) throw new \RuntimeException();
                $count+=$n;
            }
            if ($wpdb->query('COMMIT')===false) throw new \RuntimeException();
            return $count;
        } catch (\Throwable) {$wpdb->query('ROLLBACK');return false;}
    }

    public static function configResponse(): array {
        return ['discovered_pages'=>CacheDiscovery::urls(self::settings()['dry_run']),'settings'=>self::settings(),'connection'=>CloudflareClient::connection(),'schema_ready'=>CacheSchema::ready(),'credentials_ready'=>CloudflareClient::configured(),'live_verified'=>self::liveVerified(),'scheduler_ready'=>self::schedulerReady(),'coverage'=>'sdd_only','last_settings_change'=>get_option('sdd_cache_settings_audit',null),'note'=>'ครอบคลุมการแก้ผ่าน SoundDD เท่านั้น การแก้จาก WooCommerce/import/ระบบอื่นต้องตรวจระบบล้างแคชเดิม'];
    }
    public static function saveSettings(mixed $in): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        $previous = self::settings();
        if (is_array($in)) { $in=array_replace(['inventory_ack'=>true,'per_page'=>12,'devices'=>[],'purge_page_urls'=>$previous['purge_page_urls'],'purge_mode'=>$previous['purge_mode']],$in); }
        $keys=['purge_mode','capture_enabled','dispatch_enabled','dry_run','inventory_ack','per_page','devices','extra_urls','purge_page_urls'];
        if (!is_array($in)||array_diff(array_keys($in),$keys)||array_diff($keys,array_keys($in))) { return API::error('invalid_input','ข้อมูลตั้งค่าแคชไม่ครบ',400); }
        if (!in_array($in['purge_mode'],['manual','hybrid','automatic'],true)) return API::error('invalid_input','เลือกโหมด Purge',400);
        foreach (['capture_enabled','dispatch_enabled','dry_run','inventory_ack','purge_page_urls'] as $key) { if (!is_bool($in[$key])) { return API::error('invalid_input','รูปแบบการตั้งค่าไม่ถูกต้อง',400); } }
        if (!is_int($in['per_page'])||$in['per_page']<1||$in['per_page']>100||!is_array($in['devices'])||!array_is_list($in['devices'])||count($in['devices'])>3||count(array_filter($in['devices'],'is_string'))!==count($in['devices'])||array_diff($in['devices'],['desktop','mobile','tablet'])||!is_array($in['extra_urls'])||!array_is_list($in['extra_urls'])||count($in['extra_urls'])>100) { return API::error('invalid_input','ตรวจจำนวนสินค้าต่อหน้าและประเภทอุปกรณ์',400); }
        foreach ($in['extra_urls'] as $url) { if (!is_string($url)||!CacheURLs::allowed($url,$in['dry_run'])) { return API::error('invalid_url','URL ต้องเป็นหน้าสาธารณะบนโดเมนเว็บไซต์นี้',400); } }
        $in['devices']=array_values(array_unique($in['devices']));sort($in['devices']);$in['extra_urls']=array_values(array_unique($in['extra_urls']));
        if ($in['purge_mode']==='manual') $in['dispatch_enabled']=false;
        if (($in['capture_enabled']||$in['dispatch_enabled']) && (!CacheSchema::ready()||!$in['inventory_ack'])) { return API::error('cache_not_ready','ตรวจฐานข้อมูลและยืนยันรายการหน้าเว็บก่อนเปิดใช้',503); }
        if ($in['dispatch_enabled'] && !self::schedulerReady()) { return API::error('scheduler_unavailable','Action Scheduler ยังไม่พร้อม งานจะถูกเก็บไว้',503); }
        if ($in['dispatch_enabled'] || ($in['capture_enabled'] && !$previous['capture_enabled']) || ($in['capture_enabled'] && $previous['dry_run'])) {
            if ($originError=self::originError($in)) { return $originError; }
        }
        $enteringLive = $in['capture_enabled'] && ($previous['dry_run'] || !$previous['capture_enabled']);
        if (!$in['dry_run'] && ($in['dispatch_enabled'] || $enteringLive) && (!CloudflareClient::configured() || !self::liveVerified())) {
            return API::error('live_not_ready','ตรวจการเชื่อมต่อ Cloudflare ก่อนเริ่มส่งคำขอจริง',503);
        }
        if ($in['dry_run'] !== $previous['dry_run'] && CacheSchema::ready()) {
            global $wpdb;
            $jobs = CacheSchema::table('outbox');
            $oldMode = $in['dry_run'] ? 'live' : 'dry_run';
            $pending = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $jobs WHERE mode=%s AND status NOT IN ('accepted','simulated','closed') LIMIT 1", $oldMode));
            if ($wpdb->last_error || $pending !== null) {
                return API::error('mode_change_pending','รอให้งานเดิมจบก่อนเปลี่ยนโหมด หากพักการส่งอยู่ ให้เปิดการส่งและจัดการงานที่ต้องตรวจสอบก่อน',409);
            }
        }
        $commit = static function () use ($in, $previous) {
            if (self::settings() !== $previous) { return API::error('settings_changed','การตั้งค่าเปลี่ยน กรุณารีเฟรชแล้วลองอีกครั้ง',409); }
            $run = self::backlog();
            if ($run && CacheBacklog::open($run) && (($run['scope']??'url')==='url' && $in['dispatch_enabled'] || $in['dry_run']!==$previous['dry_run'] || $in['purge_mode']!==$previous['purge_mode'])) {
                return API::error('backlog_active','จบรอบทยอยส่งก่อนเปิดส่งอัตโนมัติหรือเปลี่ยนโหมด',409);
            }
            update_option('sdd_cache_settings',$in,false);
            if ($in['dispatch_enabled']) { delete_option('sdd_cache_pause_reason'); }
            update_option('sdd_cache_settings_audit',['actor_id'=>get_current_user_id(),'at'=>gmdate('c')],false);
            self::log('settings_changed_by_' . get_current_user_id());
            return true;
        };
        try { $saved = class_exists(CacheBacklog::class) ? self::withDispatchLock($commit) : $commit(); }
        catch (\Throwable) { return API::error('settings_failed','บันทึกการตั้งค่าคิวไม่ได้',503); }
        if (is_wp_error($saved)) { return $saved; }
        self::schedule();self::kick();
        return self::configResponse();
    }
    /** Batch projection for visible products only; do not leak errors, credentials, URLs or actors. */
    public static function statuses(array $ids): array {
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));if (!$ids) { return []; }
        $fallback=self::settings()['capture_enabled']?'unavailable':'disabled';$result=[];
        foreach ($ids as $id) { $result[(string)$id]=['state'=>$fallback]; }
        if (!CacheSchema::ready()) { return $result; }
        global $wpdb;$j=CacheSchema::table('outbox');$marks=implode(',',array_fill(0,count($ids),'%d'));
        // Two bounded aggregates avoid loading a full product's historical job list on each heartbeat.
        $sql="SELECT product_id,MAX(id) AS latest, SUM(status NOT IN ('accepted','simulated','closed')) AS pending,
            MAX(CASE WHEN status='needs_attention' THEN id END) AS error_job,
            MAX(CASE WHEN status IN ('pending','enumerating','processing','retry_wait') THEN id END) AS active_job,
            MAX(CASE WHEN status='retry_wait' THEN id END) AS retry_job,
            MAX(CASE WHEN status='processing' THEN id END) AS processing_job
            FROM (SELECT id,product_id,status FROM $j WHERE product_id IN ($marks)
            UNION ALL SELECT id,parent_id AS product_id,status FROM $j WHERE parent_id IN ($marks) AND parent_id<>product_id) visible_jobs GROUP BY product_id";
        $groups=$wpdb->get_results($wpdb->prepare($sql,...array_merge($ids,$ids)),ARRAY_A);
        if ($wpdb->last_error) { return $result; }
        foreach ($ids as $id) { $result[(string)$id]=['state'=>self::settings()['capture_enabled']?'idle':'disabled']; }
        if (!$groups) { return $result; }
        $currentSettings=self::settings();$dispatchEnabled=$currentSettings['dispatch_enabled'];
        $statusId = static fn(array $g) => (int)($g['error_job'] ?? ($dispatchEnabled ? ($g['processing_job'] ?? $g['retry_job']) : null) ?? $g['active_job'] ?? $g['latest']);
        $jobIds=array_values(array_unique(array_map($statusId,$groups)));$m=implode(',',array_fill(0,count($jobIds),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,status,updated_at,mode,source FROM $j WHERE id IN ($m)",...$jobIds),OBJECT_K);
        if ($wpdb->last_error) { foreach ($ids as $id) { $result[(string)$id]=['state'=>'unavailable']; }return $result; }
        foreach ($groups as $g) {
            $jobId = $statusId($g);
            $row=$rows[$jobId]??null;
            if (!$row) { continue; }
            $manual=$currentSettings['purge_mode']==='manual'||($currentSettings['purge_mode']==='hybrid'&&!in_array($row->source??'',['temporary_start','temporary_restore','price_update'],true));
            $state = match (true) {
                $row->status === 'needs_attention' => 'needs_attention',
                (int)$g['pending'] === 0 => $row->status,
                $manual => 'awaiting_manual',
                !$dispatchEnabled => 'paused',
                $row->status === 'processing' => 'processing',
                $row->status === 'retry_wait' => 'retry_wait',
                default => 'pending',
            };
            $result[(string)$g['product_id']]=['state'=>$state,'job_id'=>(string)$jobId,'pending'=>(int)$g['pending'],'updated_at'=>gmdate('c',(int)$row->updated_at),'mode'=>$row->mode];
        }
        return $result;
    }
    public static function summary(): array {
        $settings = self::settings();
        $dispatch = $settings['dispatch_enabled'];
        $worker = (int)get_option('sdd_cache_worker_at', 0);
        $reason = $dispatch ? '' : (string)get_option('sdd_cache_pause_reason', '');
        if (!$settings['dry_run'] && !$reason && !self::liveVerified()) { $reason = 'live_not_verified'; }
        $base = [
            'state'=>'disabled', 'operational_state'=>'disabled', 'pending'=>0, 'attention'=>0,
            'oldest_at'=>null, 'next_retry_at'=>null, 'last_accepted_at'=>null, 'counts'=>null,
            'dispatch_enabled'=>$dispatch, 'dry_run'=>$settings['dry_run'],
            'worker_at'=>$worker, 'worker_stale'=>false, 'pause_reason'=>$reason ?: null,
            'worker_progress'=>self::workerProgress(),
        ];
        $unavailable = ['state'=>'unavailable', 'operational_state'=>'unavailable'];
        if (!CacheSchema::ready()) {
            return $settings['capture_enabled'] || $dispatch ? array_replace($base, $unavailable) : $base;
        }
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $targets = CacheSchema::table('targets');
        $queue = $wpdb->get_row("SELECT
            COUNT(*) AS total,
            SUM(status='accepted') AS accepted,
            SUM(status IN ('enumerating','processing')) AS processing,
            COUNT(DISTINCT CASE WHEN status NOT IN ('accepted','simulated','closed') THEN product_id END) AS pending_products,
            SUM(status='simulated') AS simulated,
            SUM(status='closed') AS closed,
            SUM(status='retry_wait') AS retry_wait,
            SUM(status NOT IN ('accepted','simulated','closed')) AS pending,
            SUM(status='needs_attention') AS attention,
            MIN(CASE WHEN status NOT IN ('accepted','simulated','closed') THEN created_at END) AS oldest,
            MIN(CASE WHEN status IN ('pending','enumerating','processing','retry_wait') THEN created_at END) AS oldest_active,
            MAX(CASE WHEN status='accepted' THEN updated_at END) AS last_accepted
            FROM $jobs", ARRAY_A);
        if ($wpdb->last_error || !$queue) { return array_replace($base, $unavailable); }
        $next = $wpdb->get_row("SELECT
            MIN(CASE WHEN t.status='retry_wait' THEN GREATEST(t.next_attempt_at,t.lease_until) END) AS retry_at,
            MIN(GREATEST(t.next_attempt_at,t.lease_until)) AS due_at
            FROM $targets t JOIN $jobs j ON j.id=t.outbox_id
            WHERE j.status IN ('processing','retry_wait') AND t.status IN ('pending','processing','retry_wait')", ARRAY_A);
        if ($wpdb->last_error || !$next) { return array_replace($base, $unavailable); }
        $incomplete = $wpdb->get_var("SELECT MIN(lease_until) FROM $jobs WHERE status IN ('pending','enumerating')");
        if ($wpdb->last_error) { return array_replace($base, $unavailable); }
        $due = array_filter([$incomplete, $next['due_at']], static fn($value) => $value !== null);
        $throttle = (int)get_option('sdd_cache_throttle_until', 0);
        $staleBefore = time() - 180;
        $stale = $dispatch && $due && max(min(array_map('intval', $due)), $throttle, $worker, (int)$queue['oldest_active']) < $staleBefore;
        if ($settings['purge_mode']!=='automatic') {
            try { $autoDue=self::due(self::autoFilter($settings));$stale=$autoDue!==null&&max($autoDue,$throttle,$worker)<$staleBefore; }catch (\Throwable) {$stale=false;}
        }
        $available = $settings['capture_enabled'] || $dispatch || (int)$queue['pending'] > 0;
        $operationalState = match (true) {
            !$available => 'disabled',
            $reason !== '' => 'paused_error',
            !$dispatch => 'paused',
            !self::schedulerReady() => 'unavailable',
            $stale => 'stalled',
            $settings['dry_run'] => 'dry_run',
            default => 'running',
        };
        return array_replace($base, [
            'state'=>$available ? 'available' : 'disabled',
            'operational_state'=>$operationalState,
            'pending'=>(int)$queue['pending'],
            'attention'=>(int)$queue['attention'],
            'counts'=>[
                'total'=>(int)$queue['total'], 'accepted'=>(int)$queue['accepted'],
                'waiting'=>max(0,(int)$queue['pending']-(int)$queue['attention']),
                'retry_wait'=>(int)$queue['retry_wait'], 'attention'=>(int)$queue['attention'],
                'simulated'=>(int)$queue['simulated'], 'closed'=>(int)$queue['closed'],
            ],
            'oldest_at'=>self::timestamp($queue['oldest']),
            'next_retry_at'=>$dispatch && $reason === '' && $next['retry_at'] !== null ? self::timestamp(max((int)$next['retry_at'], $throttle)) : null,
            'last_accepted_at'=>self::timestamp($queue['last_accepted']),
            'worker_stale'=>$stale,
        ]);
    }
    private static function timestamp(mixed $value): ?string {
        return (int)$value > 0 ? gmdate('c', (int)$value) : null;
    }
    public static function schedulerReady(): bool {
        return function_exists('as_schedule_single_action') && did_action('action_scheduler_init') > 0;
    }
    /** Called only after Bulk::owned() has authorized the immutable batch preview. Units are jobs. */
    public static function operationSummary(array $operations): array {
        if (!CacheSchema::ready()) { return ['state'=>'unavailable','jobs'=>null,'pending'=>null]; }
        $operations=array_values(array_unique($operations));
        if (!$operations) { return ['state'=>'available','jobs'=>0,'pending'=>0]; }
        global $wpdb;$marks=implode(',',array_fill(0,count($operations),'%s'));
        $r=$wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS jobs,SUM(status NOT IN ('accepted','simulated','closed')) AS pending FROM ".CacheSchema::table('outbox')." WHERE operation_id IN ($marks)",...$operations),ARRAY_A);
        return $wpdb->last_error||!$r?['state'=>'unavailable','jobs'=>null,'pending'=>null]:['state'=>'available','jobs'=>(int)$r['jobs'],'pending'=>(int)$r['pending']];
    }
    public static function health(int $page = 1, string $filter = 'all', ?int $jobId = null, string $search = ''): array {
        $filters = [
            'all' => '1=1',
            'attention' => "j.status='needs_attention'",
            'pending' => "j.status IN ('pending','enumerating','processing','retry_wait')",
            'accepted' => "j.status='accepted'",
            'retry_wait' => "j.status='retry_wait'",
            'simulated' => "j.status='simulated'",
            'closed' => "j.status='closed'",
        ];
        $filter = isset($filters[$filter]) ? $filter : 'all';
        $where = $jobId === null ? $filters[$filter] : 'j.id='.$jobId;
        $perPage = 25;
        $response = self::configResponse() + [
            'queue'=>self::summary(), 'jobs'=>[], 'jobs_error'=>false, 'server_time'=>gmdate('c'),
            'jobs_pagination'=>['page'=>1, 'per_page'=>$perPage, 'total'=>0, 'total_pages'=>0, 'filter'=>$filter],
        ];
        if (!$response['schema_ready']) { return $response; }
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $targets = CacheSchema::table('targets');
        if ($search!=='') {
            $like='%'.$wpdb->esc_like($search).'%';
            $where.=$wpdb->prepare(" AND (CAST(j.id AS CHAR)=%s OR CAST(j.product_id AS CHAR)=%s OR EXISTS (SELECT 1 FROM $wpdb->posts p LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id=p.ID WHERE p.ID IN (j.product_id,j.parent_id) AND (p.post_title LIKE %s OR l.sku LIKE %s)))",$search,$search,$like,$like);
        }
        $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM $jobs j WHERE $where");
        if ($wpdb->last_error) { $response['jobs_error'] = true; return $response; }
        $totalPages = (int)ceil($total / $perPage);
        $page = max(1, min($page, $totalPages));
        $response['jobs_pagination'] = ['page'=>$page, 'per_page'=>$perPage, 'total'=>$total, 'total_pages'=>$totalPages, 'filter'=>$filter];
        if (!$total) { return $response; }

        $rows = $wpdb->get_results($wpdb->prepare("SELECT j.id,j.product_id,j.parent_id,j.operation_id,j.source,j.mode,j.status,
            j.enumeration_cursor,j.enumerated,j.error_code,j.retry_count,j.last_retry_actor,j.created_at,j.updated_at,j.snapshot_json,
            (SELECT MIN(GREATEST(t.next_attempt_at,t.lease_until)) FROM $targets t WHERE t.outbox_id=j.id AND t.status='retry_wait') AS retry_at,
            (SELECT MAX(t.accepted_at) FROM $targets t WHERE t.outbox_id=j.id AND t.status='accepted') AS accepted_at
            FROM $jobs j WHERE $where ORDER BY (j.status='needs_attention') DESC,j.id DESC LIMIT %d OFFSET %d",
            $perPage, ($page - 1) * $perPage), ARRAY_A);
        if ($wpdb->last_error) { $response['jobs_error'] = true; return $response; }
        $settings = $response['settings'];
        $throttle = (int)get_option('sdd_cache_throttle_until', 0);
        foreach ((array)$rows as $row) {
            $product = wc_get_product((int)$row['product_id']);
            $url = get_permalink((int)$row['parent_id'] ?: (int)$row['product_id']);
            $snapshot = json_decode($row['snapshot_json'], true);
            $blocked = false;
            if (in_array($row['status'], ['needs_attention','retry_wait'], true)) {
                if (!is_array($snapshot) || !self::compatible($row, $snapshot, $settings)) { $blocked = 'configuration_changed'; }
                elseif ((int)$row['retry_count'] >= 5) { $blocked = 'replay_limit'; }
            }
            $row['product_name'] = $product ? $product->get_name() : '';
            $row['sku'] = $product ? $product->get_sku() : '';
            $row['current_price'] = $product ? $product->get_price('edit') : null;
            $row['permalink'] = is_string($url) && CacheURLs::allowed($url, $settings['dry_run']) ? $url : null;
            $row['next_retry_at'] = $settings['dispatch_enabled'] && $row['retry_at'] !== null
                ? self::timestamp(max((int)$row['retry_at'], $throttle)) : null;
            $row['last_accepted_at'] = self::timestamp($row['accepted_at']);
            $row['retry_blocked'] = $blocked;
            $row['can_close'] = self::canClose($row['status'], $settings['dispatch_enabled']);
            unset($row['retry_at'], $row['accepted_at'], $row['snapshot_json']);
            $response['jobs'][] = $row;
        }
        return $response;
    }
    public static function retry(int $id): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        if (!CacheSchema::ready()) { return API::error('cache_unavailable','คิวไม่พร้อม',503); }
        global $wpdb;$j=CacheSchema::table('outbox');$t=CacheSchema::table('targets');
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $j WHERE id=%d",$id),ARRAY_A);
        if($wpdb->last_error){return API::error('retry_failed','อ่านงานล่าสุดไม่ได้ กรุณารีเฟรชสถานะ',503);}
        if (!$row) { return API::error('not_found','ไม่พบงาน',404); }
        if (!in_array($row['status'],['needs_attention','retry_wait'],true)) { return API::error('not_retryable','งานนี้ยังทำงานอยู่หรือจบแล้ว',409); }
        $snapshot=json_decode($row['snapshot_json'],true);
        if (!is_array($snapshot)||!self::compatible($row,$snapshot,self::settings())) { return API::error('configuration_changed','โหมดหรือเว็บไซต์เปลี่ยนแล้ว ต้องตรวจแผนงานเดิม ห้าม replay ข้าม dry run/live',409); }
        if ((int)$row['retry_count']>=5) { return API::error('replay_limit','ลองใหม่ครบจำนวนแล้ว ให้ตรวจสาเหตุก่อน',409); }
        // Serialize against dispatch, including the non-transactional HTTP window.
        $lock = self::dispatchLock();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') { return API::error('cache_busy','ระบบกำลังทำงาน กรุณาลองอีกครั้ง',409); }
        try {
            // A worker or settings save may have completed since the initial read.
            $run = self::backlog();
            if ($run && CacheBacklog::open($run) && $id <= (int)$run['upper']) {
                return API::error('backlog_active','จบรอบทยอยส่งก่อนสั่งลองงานนี้ใหม่ เพื่อคงขอบเขตและเวลารอลองเดิม',409);
            }
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $j WHERE id=%d",$id),ARRAY_A);
            if($wpdb->last_error){return API::error('retry_failed','อ่านงานล่าสุดไม่ได้ กรุณารีเฟรชสถานะ',503);}
            if(!$row){return API::error('not_found','ไม่พบงาน',404);}
            if(!in_array($row['status'],['needs_attention','retry_wait'],true)){return API::error('not_retryable','งานนี้ยังทำงานอยู่หรือจบแล้ว',409);}
            $snapshot=json_decode($row['snapshot_json'],true);
            if(!is_array($snapshot)||!self::compatible($row,$snapshot,self::settings())){return API::error('configuration_changed','โหมดหรือเว็บไซต์เปลี่ยนแล้ว ต้องตรวจแผนงานเดิม',409);}
            if((int)$row['retry_count']>=5){return API::error('replay_limit','ลองใหม่ครบจำนวนแล้ว ให้ตรวจสาเหตุก่อน',409);}
            if ($wpdb->query('START TRANSACTION')===false) { throw new \RuntimeException(); }
            if ($wpdb->query($wpdb->prepare("UPDATE $t SET status='pending',attempts=0,next_attempt_at=%d,lease_token='',lease_until=0,error_code='' WHERE outbox_id=%d AND status IN ('needs_attention','retry_wait')",time(),$id))===false) { throw new \RuntimeException(); }
            if ($wpdb->query($wpdb->prepare("UPDATE $j SET status=IF(enumerated=1,'processing','pending'),lease_token='',lease_until=0,error_code='',retry_count=retry_count+1,last_retry_actor=%d,updated_at=%d WHERE id=%d AND retry_count=%d AND status IN ('needs_attention','retry_wait')",get_current_user_id(),time(),$id,(int)$row['retry_count']))!==1) { throw new \RuntimeException(); }
            if ($wpdb->query('COMMIT')===false) { throw new \RuntimeException(); }
        } catch (\Throwable) { $wpdb->query('ROLLBACK');return API::error('retry_failed','ยังยืนยันการลองใหม่ไม่ได้ กรุณารีเฟรชสถานะ',503); }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
        self::log('retry_job_' . $id . '_by_' . get_current_user_id());
        self::kick();
        return ['ok'=>true,'job_id'=>(string)$id,'queued'=>true,'dispatch_enabled'=>self::settings()['dispatch_enabled']];
    }
    public static function close(int $id): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden', 'สิทธิ์ไม่เพียงพอ', 403); }
        if (!CacheSchema::ready()) { return API::error('cache_unavailable', 'คิวไม่พร้อม', 503); }
        global $wpdb;
        $jobs = CacheSchema::table('outbox');
        $targets = CacheSchema::table('targets');
        $lock = self::dispatchLock();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return API::error('cache_busy', 'ระบบกำลังทำงาน กรุณาลองอีกครั้ง', 409);
        }
        try {
            $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM $jobs WHERE id=%d", $id));
            if ($wpdb->last_error) { throw new \RuntimeException(); }
            if ($status === null) { return API::error('not_found', 'ไม่พบงาน', 404); }
            if ($status === 'closed') { return ['ok'=>true, 'job_id'=>(string)$id]; }
            if (!self::canClose($status, self::settings()['dispatch_enabled'])) {
                return API::error('not_closeable', 'ปิดได้เฉพาะงานที่ต้องตรวจสอบ หรืองานที่ยังค้างระหว่างพักการส่ง', 409);
            }
            if ($wpdb->query('START TRANSACTION') === false) { throw new \RuntimeException(); }
            if ($wpdb->query($wpdb->prepare("UPDATE $targets SET status='closed', lease_token='', lease_until=0
                WHERE outbox_id=%d AND status IN ('pending','processing','retry_wait','needs_attention')", $id)) === false) {
                throw new \RuntimeException();
            }
            if ($wpdb->update($jobs, [
                'status'=>'closed', 'error_code'=>'closed_by_admin', 'last_retry_actor'=>get_current_user_id(),
                'updated_at'=>time(), 'lease_token'=>'', 'lease_until'=>0,
            ], ['id'=>$id, 'status'=>$status]) !== 1 || $wpdb->query('COMMIT') === false) {
                throw new \RuntimeException();
            }
        } catch (\Throwable) {
            $wpdb->query('ROLLBACK');
            return API::error('close_failed', 'ยังยืนยันการปิดงานไม่ได้ กรุณารีเฟรชสถานะ', 503);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return ['ok'=>true, 'job_id'=>(string)$id];
    }
    private static function canClose(string $status, bool $dispatchEnabled): bool {
        return $status === 'needs_attention'
            || (!$dispatchEnabled && in_array($status, ['pending','enumerating','processing','retry_wait'], true));
    }
    public static function protectsOperation(string $alias = 'o'): string {
        if (!CacheSchema::ready()) { return self::settings()['capture_enabled']?' AND 1=0':''; }
        return " AND NOT EXISTS (SELECT 1 FROM " . CacheSchema::table('outbox') . " cq WHERE cq.status NOT IN ('accepted','simulated','closed') AND (cq.operation_id=$alias.operation_id OR JSON_SEARCH(CASE WHEN JSON_VALID($alias.preview_json)=1 THEN $alias.preview_json ELSE '{}' END,'one',cq.operation_id,NULL,'$.items[*].child_operation') IS NOT NULL))";
    }
    public static function prune(): void {
        if (!CacheSchema::ready()) { return; }global $wpdb;$j=CacheSchema::table('outbox');$t=CacheSchema::table('targets');
        $ids=$wpdb->get_col($wpdb->prepare("SELECT id FROM $j WHERE status IN ('accepted','simulated','closed') AND updated_at<%d ORDER BY id LIMIT 25",time()-30*DAY_IN_SECONDS));
        if (!$ids) { return; }$ids=array_map('intval',$ids);$marks=implode(',',array_fill(0,count($ids),'%d'));
        if ($wpdb->query('START TRANSACTION')===false) { return; }
        if ($wpdb->query($wpdb->prepare("DELETE FROM $t WHERE outbox_id IN ($marks)",...$ids))===false||$wpdb->query($wpdb->prepare("DELETE FROM $j WHERE id IN ($marks) AND status IN ('accepted','simulated','closed')",...$ids))===false) { $wpdb->query('ROLLBACK');return; }
        $wpdb->query('COMMIT');
    }
}
