<?php
/** Isolated MySQL integration. Requires a newly initialized, socket-only server in /private/tmp. */
declare(strict_types=1);
namespace SDD {
    function time(): int {return \time()+($GLOBALS['epochOffset']??0);}
    function microtime(bool $asFloat=false): float|string {return $asFloat?\microtime(true)+($GLOBALS['clockOffset']??0):\microtime();}
}
namespace {
    const ARRAY_A='ARRAY_A';const DB_NAME='sdd_worker_fixture';const SDD_CF_LIVE_VERIFIED=true;
    final class WP_Error {public function __construct(public string $code) {}}
    function is_wp_error(mixed $value): bool {return $value instanceof WP_Error;}
    $session=json_decode(file_get_contents('/private/tmp/sdd-worker-mysql-session.json'),true,512,JSON_THROW_ON_ERROR);
    if(!str_starts_with($session['root'],'/private/tmp/sdd-worker-mysql-')||$session['socket']!==$session['root'].'/mysql.sock'){throw new RuntimeException('Disposable socket-only server required');}
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    final class WorkerDatabase {
        public mysqli $dbh;public string $prefix='wp_', $options='wp_options', $last_error='';public int $insert_id=0;
        public array $queries=[];public mixed $beforeQuery=null;public ?string $failSql=null,$advanceSql=null;
        public string $failureMessage='injected';
        private bool $suppress=false;
        public function suppress_errors(bool $value=true): bool {$previous=$this->suppress;$this->suppress=$value;return $previous;}
        public function __construct(string $socket){$this->dbh=new mysqli('localhost','root','','',0,$socket);$this->dbh->query('CREATE DATABASE IF NOT EXISTS '.DB_NAME);$this->dbh->select_db(DB_NAME);$this->dbh->set_charset('utf8mb4');}
        public function get_charset_collate(): string {return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';}
        public function prepare(string $sql,mixed ...$args): string {
            if(count($args)===1&&is_array($args[0])){$args=$args[0];}$i=0;
            return preg_replace_callback('/%[sd]/',function($m) use (&$i,$args){$v=$args[$i++];return $m[0]==='%d'?(string)(int)$v:"'".$this->dbh->real_escape_string((string)$v)."'";},$sql);
        }
        private function execute(string $sql): mysqli_result|bool {
            $this->queries[]=$sql;$this->last_error='';
            if($this->beforeQuery){($this->beforeQuery)($sql);}
            if($this->failSql!==null&&str_contains($sql,$this->failSql)){$this->last_error=$this->failureMessage;$this->failSql=null;return false;}
            if($this->advanceSql!==null&&str_contains($sql,$this->advanceSql)){$GLOBALS['clockOffset']=11;$this->advanceSql=null;}
            try{return $this->dbh->query($sql);}catch(mysqli_sql_exception $e){$this->last_error=$e->getMessage();return false;}
        }
        public function query(string $sql): int|false {$r=$this->execute($sql);if($r===false){return false;}return $r instanceof mysqli_result?$r->num_rows:$this->dbh->affected_rows;}
        public function get_results(string $sql,string $format=ARRAY_A): array {$r=$this->execute($sql);return $r instanceof mysqli_result?$r->fetch_all(MYSQLI_ASSOC):[];}
        public function get_row(string $sql,string $format=ARRAY_A): ?array {return $this->get_results($sql,$format)[0]??null;}
        public function get_col(string $sql): array {return array_map(static fn($row)=>array_values($row)[0],$this->get_results($sql));}
        public function get_var(string $sql): mixed {return $this->get_col($sql)[0]??null;}
        public function insert(string $table,array $values): int|false {
            $columns=implode(',',array_keys($values));$marks=implode(',',array_fill(0,count($values),'%s'));
            $result=$this->query($this->prepare("INSERT INTO $table ($columns) VALUES ($marks)",...array_values($values)));$this->insert_id=(int)$this->dbh->insert_id;return $result;
        }
        public function update(string $table,array $values,array $where): int|false {
            $sets=[];$conditions=[];foreach($values as $k=>$v){$sets[]=$this->prepare("$k=%s",$v);}foreach($where as $k=>$v){$conditions[]=$this->prepare("$k=%s",$v);}
            return $this->query("UPDATE $table SET ".implode(',',$sets).' WHERE '.implode(' AND ',$conditions));
        }
    }
    $options=['sdd_cache_schema_version'=>'1'];$calls=[];$scheduled=[];$logs=[];$clockOffset=0;$response=['ok'=>true,'permanent'=>false,'code'=>'','retry_after'=>0];
    function get_current_user_id(): int {return $GLOBALS['fixtureActor']??1;}
    function get_transient(string $key): mixed {return $GLOBALS['transients'][$key]??false;}
    function set_transient(string $key,mixed $value,int $ttl): bool {$GLOBALS['transients'][$key]=$value;return true;}
    function delete_transient(string $key): bool {unset($GLOBALS['transients'][$key]);return true;}
    function get_option(string $key,mixed $default=false): mixed {return $GLOBALS['options'][$key]??$default;}
    function update_option(string $key,mixed $value,bool $autoload=false): bool {$GLOBALS['options'][$key]=$value;return true;}
    function home_url(string $path): string {return 'https://fixture.test/';}
    function wp_parse_url(string $url,int $component=-1): mixed {return parse_url($url,$component);}
    function wc_get_page_permalink(string $page): string {return 'https://fixture.test/'.$page.'/';}
    function wc_get_page_id(string $page): int {return ['cart'=>100,'checkout'=>101,'myaccount'=>102][$page]??0;}
    function wp_generate_uuid4(): string {$hex=bin2hex(random_bytes(16));return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);}
    function wp_json_encode(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR);}
    function wp_rand(int $min,int $max): int {return $min;}
    function current_user_can(string $cap): bool {return true;}
    function did_action(string $hook): int {return 1;}
    function as_schedule_single_action(mixed ...$args): void {$GLOBALS['scheduled'][]=$args;}
    function as_get_scheduled_actions(mixed ...$args): array {return [];}
    function wp_cache_delete_multiple(mixed ...$args): void {}
    function wc_get_logger(): object {return new class {public function warning(string $event,array $context): void {$GLOBALS['logs'][]=[$event,$context];}};}
}
namespace SDD {
    final class API {public static function requestId(): string {return 'fixture';} public static function error(string $code,string $message,int $status): \WP_Error {return new \WP_Error($code);}}
    final class SystemLogs {public const SOURCE='sdd-stock-price';public static function claimLogEmission(): bool {return true;}}
    final class CloudflareClient {
        public static function zone(): string {return 'fixture-zone';}
        public static function hasSavedCredentials(): bool {return false;}
        public static function configured(): bool {return true;}
        public static function purge(array $files,?string $zone=null): array {$GLOBALS['calls'][]=$files;return $GLOBALS['response'];}
    }
}
namespace {
    require __DIR__.'/../includes/cache-schema.php';require __DIR__.'/../includes/cache-urls.php';require __DIR__.'/../includes/cache-purge.php';require __DIR__.'/../includes/cache-backlog.php';
    $wpdb=new WorkerDatabase($session['socket']);$j=\SDD\CacheSchema::table('outbox');$t=\SDD\CacheSchema::table('targets');
    foreach(\SDD\CacheSchema::definitions() as $sql){if($wpdb->query($sql)===false){throw new RuntimeException($wpdb->last_error);}}
    $wpdb->query("CREATE TABLE wp_options (option_name varchar(191) PRIMARY KEY, option_value longtext NOT NULL, autoload varchar(20) NOT NULL) ENGINE=InnoDB");
    $checks=0;$check=static function(bool $ok,string $label) use (&$checks): void {if(!$ok){throw new RuntimeException($label);}$checks++;};
    $reset=static function() use ($wpdb,$j,$t,&$options,&$calls,&$scheduled,&$clockOffset,&$response): void {
        $wpdb->query("TRUNCATE $t");$wpdb->query("TRUNCATE $j");$wpdb->query("TRUNCATE wp_options");
        $GLOBALS['epochOffset']=0;$GLOBALS['transients']=[];$wpdb->queries=[];$wpdb->beforeQuery=null;$wpdb->failSql=null;$wpdb->advanceSql=null;$wpdb->failureMessage='injected';
        $options=['sdd_cache_schema_version'=>'1','sdd_cache_settings'=>['capture_enabled'=>true,'dispatch_enabled'=>true,'dry_run'=>false]];
        $calls=[];$scheduled=[];$clockOffset=0;$response=['ok'=>true,'permanent'=>false,'code'=>'','retry_after'=>0];
    };
    $make=static function(int $count,bool $ready=false,bool $dry=false,bool $prefix=true) use ($wpdb,$j,$t): int {
        $entries=[];for($i=0;$i<$count;$i++){$entries[]=['url'=>'https://fixture.test/product/item-'.$i.'/','pages'=>1]+($prefix?['kind'=>'prefix']:[]);}
        $snapshot=['entries'=>$entries,'devices'=>[''],'home'=>home_url('/'),'zone'=>'fixture-zone','pretty'=>true,'pagination_base'=>'page'];
        if($wpdb->insert($j,['item_id'=>wp_generate_uuid4(),'operation_id'=>wp_generate_uuid4(),'product_id'=>11,'source'=>'inline','mode'=>$dry?'dry_run':'live','status'=>$ready?'processing':'pending','snapshot_json'=>wp_json_encode($snapshot),'enumerated'=>$ready?1:0,'created_at'=>time(),'updated_at'=>time()])===false){throw new RuntimeException($wpdb->last_error);}
        $id=$wpdb->insert_id;
        if($ready){foreach($entries as $entry){$payload=wp_json_encode(['url'=>$entry['url']]+($prefix?['kind'=>'prefix']:[]));$wpdb->insert($t,['outbox_id'=>$id,'target_hash'=>hash('sha256',$payload),'payload_json'=>$payload,'status'=>'pending','next_attempt_at'=>0]);}}
        return $id;
    };
    $job=static fn(int $id)=>$wpdb->get_row("SELECT * FROM $j WHERE id=$id");
    try{
        $reset();$id=$make(45);$rounds=0;
        do{\SDD\CachePurge::dispatch();$rounds++;$check($rounds<10,'Finite inventory must finish');}while($job($id)['status']!=='accepted');
        $check((int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE outbox_id=$id")==45,'Persisted cursor must cover every target');
        $check((int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE outbox_id=$id AND status='accepted'")==45,'All targets are acknowledged');
        $check(count($calls)===3&&max(array_map('count',$calls))<=20,'Only 20 targets maximum per HTTP round');
        $sent=array_merge(...$calls);$check(count(array_unique(array_column($sent,'url')))===45,'No target is resent after an acknowledged success');
        $check($options['sdd_cache_worker_progress']['state']==='completed','Completed worker reports completion');
        $check(count($scheduled)>0,'Continuation is scheduled for remaining work');

        $reset();$id=$make(45);\SDD\CachePurge::dispatch();
        $check((int)$job($id)['enumeration_cursor']===20&&(int)$job($id)['enumerated']===0&&!$calls,'An incomplete inventory persists its small cursor without dispatching');
        $wpdb->query("UPDATE $j SET enumeration_cursor=0 WHERE id=$id");\SDD\CachePurge::dispatch();
        $check((int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE outbox_id=$id")===20,'Replaying an interrupted cursor does not duplicate targets');

        $reset();$id=$make(2,true);$wpdb->beforeQuery=static function($sql) use ($wpdb,$t): void {
            if(str_starts_with($sql,"UPDATE $t SET status='processing'")){$wpdb->beforeQuery=null;$wpdb->dbh->query("UPDATE $t SET lease_token='another',lease_until=".(time()+60)." WHERE id=2");}
        };\SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status='accepted'")===1,'Partial claims send and acknowledge only targets actually owned');
        $check($wpdb->get_var("SELECT lease_token FROM $t WHERE id=2")==='another','Another lease is never acknowledged or released');

        $reset();$a=$make(1,true);$b=$make(1,true);\SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&$job($a)['status']==='accepted'&&$job($b)['status']==='accepted','Shared URLs are sent once and both jobs settle');
        $writes=array_filter($wpdb->queries,static fn($sql)=>str_starts_with($sql,"UPDATE $t SET status=CASE"));
        $check(count($writes)===1,'A whole HTTP result is acknowledged with one DB write');

        $reset();$id=$make(25,true);$response=['ok'=>false,'permanent'=>false,'code'=>'cloudflare_429','retry_after'=>120];\SDD\CachePurge::dispatch();
        $check($job($id)['status']==='retry_wait'&&count($calls)===1,'429 retains the job for retry');
        $check((int)$wpdb->get_var("SELECT MIN(next_attempt_at) FROM $t WHERE status='retry_wait'")>=time()+119,'Retry-After starts at response time');
        $check((int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status='pending'")==5,'Targets outside the small round remain untouched');
        \SDD\CachePurge::dispatch();$check(count($calls)===1,'Throttle prevents another HTTP call');

        $reset();$id=$make(25,true);$response=['ok'=>false,'permanent'=>true,'code'=>'cloudflare_403','retry_after'=>0];\SDD\CachePurge::dispatch();
        $check(!$options['sdd_cache_settings']['dispatch_enabled']&&$job($id)['status']==='needs_attention','Credential rejection pauses dispatch and requires attention');
        \SDD\CachePurge::dispatch();$check(count($calls)===1,'A credential failure never automatically sends the remaining targets');

        $reset();$id=$make(1,true);
        $wpdb->query("UPDATE $t SET next_attempt_at=".(time()+120));
        \SDD\CachePurge::dispatch();$progress=\SDD\CachePurge::summary()['worker_progress'];
        $check($progress['state']==='completed'&&$progress['reason']==='no_due_targets'&&$progress['selected']===0&&isset($progress['select_ms'])&&!$calls,'No due targets complete with an explicit reason');
        $check($job($id)['status']==='processing','Future target stays queued');

        $reset();$id=$make(1,true);
        $wpdb->failSql='SELECT t.*,j.mode,j.snapshot_json';$wpdb->failureMessage='Lock wait timeout exceeded: fixture-raw-sql';
        $wpdb->beforeQuery=static function(string $sql) use ($check): void {
            if (!str_starts_with($sql,'SELECT t.*,j.mode,j.snapshot_json')) { return; }
            $start=$GLOBALS['options']['sdd_cache_worker_progress'];
            $check($start['stage']==='select'&&isset($start['select_started_at'])&&!isset($start['selected']), 'Read start is visible while the database query executes');
        };
        \SDD\CachePurge::dispatch();$progress=\SDD\CachePurge::summary()['worker_progress'];
        $check($progress['stage']==='select'&&$progress['state']==='failed'&&$progress['database_error']==='lock_wait'&&isset($progress['select_ms'])&&!$calls,'Failed read records only its safe category and sends nothing');
        $check(!str_contains(wp_json_encode([$options['sdd_cache_worker_progress'],$progress,$logs]),'fixture-raw-sql'),'Raw database message is not stored or shown');
        $check($job($id)['status']==='processing'&&(int)$wpdb->get_var("SELECT attempts FROM $t LIMIT 1")===0,'Failed read preserves the existing job and its retry count');
        $wpdb->beforeQuery=null;\SDD\CachePurge::recover();\SDD\CachePurge::dispatch();
        $progress=\SDD\CachePurge::summary()['worker_progress'];
        $check($job($id)['status']==='accepted'&&count($calls)===1&&$progress['selected']===1&&isset($progress['claim_started_at'],$progress['claim_ms']),'Next round recovers the same job and records claim timing');

        $reset();$id=$make(1,true);$wpdb->advanceSql='SELECT t.*,j.mode,j.snapshot_json';\SDD\CachePurge::dispatch();
        $check(!$calls&&$options['sdd_cache_worker_progress']['state']==='yielded','Budget exhaustion yields before claiming or sending HTTP');
        $check((int)$wpdb->get_var("SELECT attempts FROM $t LIMIT 1")===0&&$options['sdd_cache_worker_progress']['stage']==='select_done','A yielded read reports completion of the read without consuming a retry');

        $reset();$id=$make(1,true);$wpdb->advanceSql="UPDATE $t SET status='processing'";\SDD\CachePurge::dispatch();
        $check(!$calls&&$options['sdd_cache_worker_progress']['state']==='yielded','Budget exhaustion after claiming still avoids HTTP');
        $check((int)$wpdb->get_var("SELECT attempts FROM $t LIMIT 1")===0&&$wpdb->get_var("SELECT lease_token FROM $t LIMIT 1")==='','Unsent claims are released without consuming attempts');
        $clockOffset=0;\SDD\CachePurge::dispatch();$check($job($id)['status']==='accepted','Released claims resume in the next round');

        $reset();$id=$make(2,true);$wpdb->failSql="UPDATE $t SET status=CASE";\SDD\CachePurge::dispatch();
        $check($options['sdd_cache_worker_progress']['state']==='failed'&&$options['sdd_cache_worker_progress']['stage']==='acknowledge','Failed acknowledgement is visible and never reported as success');
        $check($job($id)['status']==='processing'&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status='accepted'")===0,'Unknown acknowledgements remain recoverable');

        $reset();$id=$make(1,true);$wpdb->failSql="UPDATE $j SET status=CASE";\SDD\CachePurge::dispatch();
        $check($options['sdd_cache_worker_progress']['stage']==='settle'&&$options['sdd_cache_worker_progress']['state']==='failed','Settlement failure preserves its diagnostic stage');
        \SDD\CachePurge::recover();$check($job($id)['status']==='accepted'&&count($calls)===1,'Recovery settles accepted targets without another HTTP request');

        $reset();$id=$make(2,true);$other=new mysqli('localhost','root','',DB_NAME,0,$session['socket']);
        $lock='sdd:cf:'.substr(hash('sha256',DB_NAME.':wp_'),0,40);$other->query("SELECT GET_LOCK('$lock',0)");\SDD\CachePurge::dispatch();
        $check(!$calls&&$job($id)['status']==='processing','A second worker cannot dispatch while the lock is owned');$other->query("SELECT RELEASE_LOCK('$lock')");$other->close();

        $reset();$id=$make(1,true);$options['sdd_cache_settings']['dispatch_enabled']=false;\SDD\CachePurge::dispatch();$check(!$calls,'Pause does not send queued work');
        $reset();$id=$make(1,true,true);$options['sdd_cache_settings']['dry_run']=true;\SDD\CachePurge::dispatch();$check(!$calls&&$job($id)['status']==='simulated','Dry run never calls Cloudflare');
        $check(!array_filter($wpdb->queries,static fn($sql)=>str_contains($sql,'wp_posts')||str_contains($sql,'wp_postmeta')),'Worker never changes product data');
        $command=static fn(string $action,array $values=[])=>\SDD\CacheBacklog::command(['action'=>$action]+$values);
        $backlog=static fn()=>\SDD\CacheBacklog::state();
        $reset();$options['sdd_cache_settings']['dispatch_enabled']=false;
        $old=$make(12,true,false,false);$newerAttention=$make(1,true,false,false);
        $wpdb->query("UPDATE $j SET status='needs_attention' WHERE id=$newerAttention");
        $draft=$command('preview');$late=$make(2,true,false,false);
        $check($draft['counts']['ready']===1&&$draft['counts']['prepared_unique']===12&&$draft['counts']['attention']===1,'Backlog preview separates ready, unique and blocked jobs');
        $GLOBALS['fixtureActor']=2;
        $check($command('start',['id'=>$draft['id'],'pace'=>'once'])->code==='backlog_preview_expired','Preview is bound to the administrator');
        $GLOBALS['fixtureActor']=1;
        $start=$command('start',['id'=>$draft['id'],'pace'=>'once']);
        $check($start['run']['state']==='running'&&!$calls&&!$options['sdd_cache_settings']['dispatch_enabled'],'Confirmation schedules the old backlog without enabling auto dispatch');
        \SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===10&&$backlog()['state']==='paused','Single request caps URL count and automatically pauses');
        $check($job($late)['status']==='processing'&&$job($newerAttention)['status']==='needs_attention','New jobs and needs-attention jobs remain untouched');
        $command('resume',['id'=>$draft['id'],'pace'=>'continuous']);
        \SDD\CachePurge::dispatch();
        $check(count($calls)===1,'Resuming and another worker invocation do not bypass the persisted cooldown');
        $GLOBALS['epochOffset']=61;\SDD\CachePurge::dispatch();
        $check(count($calls)===2&&count($calls[1])===2&&$job($old)['status']==='accepted'&&$backlog()['state']==='finished','The remaining scoped work finishes without draining newer work');
        \SDD\CachePurge::dispatch();
        $check(count($calls)===2&&!$options['sdd_cache_settings']['dispatch_enabled'],'Completing the backlog does not enable ordinary sending');

        $reset();$options['sdd_cache_settings']['dispatch_enabled']=false;
        $id=$make(1,true,false,false);$draft=$command('preview');$command('start',['id'=>$draft['id'],'pace'=>'continuous']);
        $response=['ok'=>false,'permanent'=>false,'code'=>'cloudflare_429','retry_after'=>120];
        \SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&$job($id)['status']==='retry_wait','URL-only backlog retains rate-limited targets');
        $GLOBALS['epochOffset']=61;\SDD\CachePurge::dispatch();
        $check(count($calls)===1,'Backlog still honors a longer Retry-After');
        $command('pause',['id'=>$draft['id']]);$GLOBALS['epochOffset']=121;\SDD\CachePurge::dispatch();
        $check(count($calls)===1&&$backlog()['state']==='paused','Manual pause survives subsequent dispatches');

        $reset();$options['sdd_cache_settings']['dispatch_enabled']=false;
        $id=$make(1,true,false,false);$draft=$command('preview');$command('start',['id'=>$draft['id'],'pace'=>'continuous']);
        $wpdb->failSql='SELECT t.*,j.mode,j.snapshot_json';\SDD\CachePurge::dispatch();
        $check(!$calls&&$backlog()['state']==='paused'&&$backlog()['reason']==='queue_read'&&$job($id)['status']==='processing','A failed queue read pauses backlog without losing the job');
        $command('resume',['id'=>$draft['id'],'pace'=>'continuous']);
        \SDD\CacheBacklog::beginRound($backlog());
        \SDD\CachePurge::dispatch();
        $check(!$calls&&$backlog()['reason']==='interrupted','An unfinished worker is reported before another attempt can send');
        $command('resume',['id'=>$draft['id'],'pace'=>'continuous']);
        $wpdb->beforeQuery=static function(string $sql) use($wpdb,$command,$draft): void {
            if (!str_starts_with($sql,"SELECT id FROM wp_sdd_cache_targets WHERE id IN")) { return; }
            $wpdb->beforeQuery=null;
            $command('pause',['id'=>$draft['id']]);
        };
        \SDD\CachePurge::dispatch();
        $check(!$calls&&$backlog()['state']==='paused'&&(int)$wpdb->get_var("SELECT attempts FROM $t LIMIT 1")===0,'Pause after claim and before reservation returns the unsent lease');
        $reset();$options['sdd_cache_settings']['dispatch_enabled']=false;
        $id=$make(1,true);
        $draft=$command('preview');
        $check($draft['counts']['ready']===0&&$draft['counts']['jobs_with_other_targets']===1
            &&$command('start',['id'=>$draft['id'],'pace'=>'once'])->code==='backlog_preview_expired','Prefix-only backlog has no eligible URL targets');
        $payload=wp_json_encode(['url'=>'https://fixture.test/product/precise/','headers'=>['CF-Device-Type'=>'mobile']]);
        $wpdb->insert($t,['outbox_id'=>$id,'target_hash'=>hash('sha256',$payload),'payload_json'=>$payload,'status'=>'pending','next_attempt_at'=>0]);
        $draft=$command('preview');
        $check($draft['counts']['prepared_unique']===1&&$draft['counts']['jobs_with_other_targets']===1,'Preview distinguishes exact URL and retained prefix in the same job');
        $command('start',['id'=>$draft['id'],'pace'=>'continuous']);\SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&!isset($calls[0][0]['kind'])&&$calls[0][0]['headers']['CF-Device-Type']==='mobile','Backlog sends only the exact URL and its cache key');
        $check($backlog()['state']==='finished'&&$job($id)['status']==='processing'&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE outbox_id=$id AND status='pending'")===1,'URL-only round finishes without acknowledging prefix coverage');

        $reset();$options['sdd_cache_settings']['dispatch_enabled']=false;
        for ($i=0; $i<1200; $i++) { $make(1,true,false,false); }
        $draft=$command('preview');
        $check($draft['counts']['ready']===1200&&$draft['counts']['prepared_unique']===1,'Preview counts a large backlog without treating duplicate payloads as separate URLs');
        $command('start',['id'=>$draft['id'],'pace'=>'once']);
        \SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&$backlog()['state']==='paused'
            &&(int)$wpdb->get_var("SELECT COUNT(*) FROM $j WHERE status='accepted'")===10,'Large backlog observes the batch cap and only acknowledges jobs that were actually claimed');

        $reset();$options['sdd_cache_settings']['purge_mode']='hybrid';
        $regular=$make(1,true,false,false);$scheduledId=$make(1,true,false,true);
        $wpdb->query("UPDATE $j SET source='temporary_start' WHERE id=$scheduledId");
        \SDD\CachePurge::dispatch();
        $check($job($scheduledId)['status']==='accepted'&&$job($regular)['status']==='processing','Hybrid sends scheduled promotions ahead of manual jobs');
        $prefixJob=$make(1,true,false,true);
        $draft=$command('preview',['scope'=>'all']);$command('start',['id'=>$draft['id'],'pace'=>'continuous']);
        \SDD\CachePurge::dispatch();
        $GLOBALS['epochOffset']=62;\SDD\CachePurge::dispatch();
        $check($job($regular)['status']==='accepted'&&$job($prefixJob)['status']==='accepted','Expanded manual scope includes URL and Prefix');
        $reset();$options['sdd_cache_settings']['purge_mode']='hybrid';
        for($i=0;$i<40;$i++) $make(1,true,false,false);
        $draft=$command('preview',['scope'=>'all']);$command('start',['id'=>$draft['id'],'pace'=>'continuous']);
        \SDD\CachePurge::dispatch();
        $check(count($calls)===1&&count($calls[0])===1&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $j WHERE status='accepted'")===40,'Expanded run groups identical targets across jobs before HTTP');
        $reset();$old=$make(1,true,false,true);$ids=\SDD\CachePurge::zoneCoverage('fixture-zone');
        $new=$make(1,true,false,true);$dry=$make(1,true,true,true);
        $check(\SDD\CachePurge::acknowledgeZoneCoverage($ids)===1&&$job($old)['status']==='accepted'&&$job($new)['status']==='processing'&&$job($dry)['status']==='processing','Zone coverage only acknowledges exact previously visible live jobs');

        echo "$checks isolated MySQL worker checks passed\n";
    }finally{$wpdb->dbh->query('DROP DATABASE '.DB_NAME);$wpdb->dbh->close();}
}
