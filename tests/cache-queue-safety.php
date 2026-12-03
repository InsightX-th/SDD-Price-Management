<?php
/** Standalone queue reporting and retry race checks. No WordPress DB or Cloudflare calls. */
declare(strict_types=1);
namespace {
    set_error_handler(static function(int $severity,string $message,string $file,int $line): never {throw new ErrorException($message,0,$severity,$file,$line);});
    const ARRAY_A='ARRAY_A';const DB_NAME='fixture';
    final class WP_Error {public function __construct(public string $code,public string $message,public array $data){}}
    function get_option(string $name,mixed $default=false): mixed {return $GLOBALS['options'][$name]??$default;}
    function current_user_can(string $cap): bool {return $GLOBALS['allowed'];}
    function get_current_user_id(): int {return 7;}
    function home_url(string $path): string {return 'https://fixture.test/';}
    function did_action(string $hook): int {return 1;}
    function as_schedule_single_action(mixed ...$args): void {throw new RuntimeException('No real scheduling in this fixture');}
    function wp_generate_uuid4(): string {return '12345678-1234-4234-8234-123456789abc';}
    final class QueueDatabase {
        public string $prefix='wp_', $last_error='';public array $queries=[],$statuses=[],$targets=[];
        public array $job;public mixed $onLock=null;public bool $failSummary=false,$failJobUpdate=false;private array $rollback=[];
        public function prepare(string $sql,mixed ...$args): string {return vsprintf(str_replace('%s',"'%s'",$sql),$args);}
        public function get_row(string $sql,string $format): ?array {
            $this->queries[]=$sql;$this->last_error='';
            if(str_contains($sql,'SELECT *')){return $this->job;}
            if(str_contains($sql,'COUNT(*) AS total')){
                if($this->failSummary){$this->last_error='fixture';return null;}
                $n=array_count_values($this->statuses);$terminal=['accepted','simulated','closed'];
                return ['total'=>count($this->statuses),'accepted'=>$n['accepted']??0,'simulated'=>$n['simulated']??0,'closed'=>$n['closed']??0,'retry_wait'=>$n['retry_wait']??0,'attention'=>$n['needs_attention']??0,'pending'=>count(array_filter($this->statuses,static fn($s)=>!in_array($s,$terminal,true))),'oldest'=>null,'oldest_active'=>null,'last_accepted'=>null];
            }
            return ['retry_at'=>null,'due_at'=>null];
        }
        public function get_var(string $sql): mixed {
            $this->queries[]=$sql;$this->last_error='';
            if(str_contains($sql,'GET_LOCK')){if($this->onLock){($this->onLock)();}$this->onLock=null;return '1';}
            if(str_contains($sql,'RELEASE_LOCK')){return '1';}
            if(str_contains($sql,'SELECT COUNT(*)')){return 0;}
            return null;
        }
        public function query(string $sql): int {
            $this->queries[]=$sql;$this->last_error='';
            if($sql==='START TRANSACTION'){$this->rollback=[$this->job,$this->targets];}
            if($sql==='ROLLBACK'){[$this->job,$this->targets]=$this->rollback;}
            if(str_contains($sql,'UPDATE wp_sdd_cache_targets')){
                if(!str_contains($sql,"status IN ('needs_attention','retry_wait')")){throw new RuntimeException('Retry touches accepted targets');}
                foreach($this->targets as &$status){if(in_array($status,['needs_attention','retry_wait'],true)){$status='pending';}}unset($status);
            }
            if(str_contains($sql,'UPDATE wp_sdd_cache_outbox')){
                if($this->failJobUpdate){return 0;}
                $this->job['status']='processing';$this->job['retry_count']++;
            }
            return 1;
        }
    }
}
namespace SDD {
    final class CacheSchema {public static function ready(): bool {return true;}public static function table(string $name): string {return 'wp_sdd_cache_'.$name;}}
    final class CacheDiscovery {public static function urls(bool $dry): array {return [];}}
    final class CloudflareClient {
        public static function zone(): string {return 'fixture-zone';}
        public static function hasSavedCredentials(): bool {return false;}
        public static function configured(): bool {return true;}
        public static function connection(): array {return [];}
    }
}
namespace {
    require __DIR__.'/../includes/api.php';require __DIR__.'/../includes/cache-purge.php';
    $allowed=true;$options=['sdd_cache_settings'=>['dry_run'=>true,'capture_enabled'=>true,'dispatch_enabled'=>true]];
    $wpdb=new QueueDatabase();$checks=0;
    $check=static function(bool $ok,string $label) use (&$checks): void {if(!$ok){throw new RuntimeException($label);}$checks++;};
    $wpdb->statuses=['accepted','accepted','pending','retry_wait','needs_attention','simulated','closed'];
    $summary=\SDD\CachePurge::summary();
    $check($summary['counts']===['total'=>7,'accepted'=>2,'waiting'=>2,'retry_wait'=>1,'attention'=>1,'simulated'=>1,'closed'=>1],'Counts use jobs and never count simulation or closure as Cloudflare acceptance');
    $c=$summary['counts'];$check($c['total']===$c['accepted']+$c['waiting']+$c['attention']+$c['simulated']+$c['closed'],'Reporting categories reconcile; retry_wait is a waiting subset');
    $wpdb->failSummary=true;$unknown=\SDD\CachePurge::summary();
    $check($unknown['state']==='unavailable'&&$unknown['counts']===null,'A DB error must not appear as zero successful jobs');$wpdb->failSummary=false;
    foreach(['accepted','retry_wait','simulated','closed'] as $filter){
        $wpdb->queries=[];$health=\SDD\CachePurge::health(1,$filter);
        $check((bool)array_filter($wpdb->queries,static fn($sql)=>str_contains($sql,"WHERE j.status='$filter'")),'Each filter selects the exact status');
        $check($health['jobs_pagination']['filter']===$filter&&isset($health['server_time']),'Response identifies filter and observation time');
    }
    $base=['id'=>1,'mode'=>'dry_run','status'=>'retry_wait','snapshot_json'=>json_encode(['home'=>home_url('/')]),'retry_count'=>0];
    foreach(['accepted','processing','closed'] as $status){
        $wpdb->job=$base;$wpdb->queries=[];$wpdb->onLock=static function() use ($wpdb,$status): void {$wpdb->job['status']=$status;};
        $r=\SDD\CachePurge::retry(1);$check($r instanceof WP_Error&&$r->code==='not_retryable','Reread under lock must reject jobs completed by another worker');
        $check(!in_array('START TRANSACTION',$wpdb->queries,true),'No target writes after a status race');
    }
    $wpdb->job=$base;$wpdb->queries=[];$wpdb->onLock=static function() use (&$options): void {$options['sdd_cache_settings']['dry_run']=false;};
    $r=\SDD\CachePurge::retry(1);$check($r instanceof WP_Error&&$r->code==='configuration_changed','Retry must recheck the saved mode under lock');
    $check(!in_array('START TRANSACTION',$wpdb->queries,true),'A changed configuration must not mutate targets');$options['sdd_cache_settings']['dry_run']=true;
    $wpdb->job=$base;$wpdb->onLock=static function() use ($wpdb): void {$wpdb->job['retry_count']=5;};
    $r=\SDD\CachePurge::retry(1);$check($r instanceof WP_Error&&$r->code==='replay_limit','Retry limit is rechecked under lock');
    $wpdb->job=$base;$wpdb->targets=['accepted','retry_wait','needs_attention','closed'];$wpdb->queries=[];
    $r=\SDD\CachePurge::retry(1);
    $check(is_array($r)&&$r['queued']===true&&$wpdb->targets===['accepted','pending','pending','closed'],'Only failed targets are requeued; successful and closed targets stay intact');
    $check(!array_filter($wpdb->queries,static fn($sql)=>str_contains($sql,'wp_postmeta')||str_contains($sql,'wp_posts')),'Retry does not touch product data');
    $wpdb->job=$base;$wpdb->targets=['accepted','retry_wait'];$wpdb->failJobUpdate=true;
    $r=\SDD\CachePurge::retry(1);$check($r instanceof WP_Error&&$r->code==='retry_failed'&&$wpdb->targets===['accepted','retry_wait'],'An uncertain job update rolls back the target reset');
    $allowed=false;$wpdb->queries=[];$r=\SDD\CachePurge::retry(1);$check($r instanceof WP_Error&&$r->data['status']===403&&$wpdb->queries===[],'Unauthorized retries cannot access the queue');
    echo "$checks cache queue safety checks passed\n";
}
