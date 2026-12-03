<?php
/** Standalone failure injection: publisher diagnostics never include SQL, secrets or product writes. */
declare(strict_types=1);
namespace {
    set_error_handler(static function(int $severity,string $message,string $file,int $line): never { throw new ErrorException($message,0,$severity,$file,$line); });
    const DB_USER='fixture';const DB_PASSWORD='fixture-secret';const DB_NAME='fixture';const DB_HOST='localhost';
    final class wpdb {
        public mixed $dbh;public string $prefix='wp_', $options='wp_options', $last_error='';public array $queries=[];public bool $closed=false;
        public function __construct(mixed ...$args){$this->dbh=match($GLOBALS['connectionMode']??'normal'){'missing'=>null,'shared'=>$GLOBALS['wpdb']->dbh,default=>new \stdClass()};$GLOBALS['connections'][]=$this;}
        public function suppress_errors(bool $value): void {}
        public function set_prefix(string $value): void {$this->prefix=$value;}
        public function prepare(string $sql,mixed ...$args): string {return vsprintf(str_replace('%s',"'%s'",$sql),$args);}
        private function fail(string $stage): void {if(($GLOBALS['failStage']??'')===$stage){throw new \RuntimeException('SQL SELECT password=fixture-secret',1213);}}
        public function query(string $sql): int {
            $this->queries[]=$sql;
            if(str_starts_with($sql,'SET SESSION')||str_starts_with($sql,'SET TRANSACTION')){$this->fail('setup');}
            if($sql==='START TRANSACTION'){$this->fail('begin');}
            if($sql==='COMMIT'){$this->fail('commit');}
            return 1;
        }
        public function get_var(string $sql): string {$this->queries[]=$sql;$this->fail('lock');return '0';}
        public function get_col(string $sql): array {$this->queries[]=$sql;$this->fail('scan');return [1];}
        public function insert(string $table,array $data): int {$this->fail('insert');return 1;}
        public function update(string $table,array $data,array $where): int {$this->fail('advance');return 1;}
        public function close(): void {$this->closed=true;}
    }
    function wp_generate_uuid4(): string {return '12345678-1234-4234-8234-123456789abc';}
    function get_transient(string $key): int {return 0;}
    function set_transient(string $key,mixed $value,int $ttl): void {}
    function wc_get_logger(): object {return new class {public function error(string $code,array $context): void {$GLOBALS['logs'][]=[$code,$context];}};}
}
namespace SDD {
    final class Schema {public static function ready(): bool {return true;}public static function table(string $name): string {return 'wp_sdd_'.$name;}}
}
namespace {
    require __DIR__.'/../includes/api.php';require __DIR__.'/../includes/system-logs.php';require __DIR__.'/../includes/feed.php';
    $wpdb=new wpdb();$logs=[];$checks=0;
    $check=static function(bool $ok,string $label) use (&$checks): void {if(!$ok){throw new RuntimeException($label);}$checks++;};
    foreach(['setup','begin','lock','scan','insert','advance','commit'] as $stage){
        $failStage=$stage;$connections=[];$logs=[];
        $check(!\SDD\Feed::publish(),'Failure must remain separate from the product write result');
        [$code,$context]=$logs[0];
        $check($code==='publication_failure'&&$context['stage']===$stage&&$context['database_error']==='deadlock','Safe diagnostic must identify stage and database category');
        $check(!str_contains(json_encode($logs),'fixture-secret')&&!str_contains(json_encode($logs),'SELECT'),'Raw database error and SQL must not be logged');
        $safe=$context;unset($safe['source']);
        $entry=\SDD\SystemLogs::parseLine(gmdate('c').' ERROR publication_failure CONTEXT: '.json_encode($safe));
        $check($entry&&$entry['stage']===$stage&&$entry['database_error']==='deadlock','Viewer accepts sanitized diagnostics');
        $check($wpdb->queries===[],'Publisher must never operate on the product transaction connection');
        if(in_array($stage,['lock','scan','insert','advance','commit'],true)){$check(in_array('ROLLBACK',$connections[0]->queries,true),'Failed publication transaction must roll back');}
    }
    $failStage='';$check(\SDD\Feed::publish(),'Success path still publishes');
    foreach(['missing','shared'] as $connectionMode){
        $logs=[];$connections=[];$check(!\SDD\Feed::publish(),'Invalid publication connections must fail safely');
        $check($logs[0][1]['stage']==='connect'&&$wpdb->queries===[],'Connection failure reports a safe stage without touching the writer connection');
        if($connectionMode==='shared'){$check(!$connections[0]->closed,'Rejecting a shared handle must not close the writer connection');}
    }
    $connectionMode='normal';
    $id=wp_generate_uuid4();
    $old=\SDD\SystemLogs::parseLine(gmdate('c').' ERROR publication_failure CONTEXT: '.json_encode(['request_id'=>$id]));
    $check($old&&$old['event']==='publication_failure'&&!isset($old['stage']),'Old logs remain readable without fabricated diagnostics');
    foreach([
        ['request_id'=>$id,'stage'=>'SELECT secret'],
        ['request_id'=>$id,'database_error'=>'password=secret'],
        ['request_id'=>$id,'stage'=>'lock','sql'=>'secret'],
    ] as $bad){$check(\SDD\SystemLogs::parseLine(gmdate('c').' ERROR publication_failure CONTEXT: '.json_encode($bad))===null,'Unapproved details must not enter the viewer');}
    $logs=[];\SDD\API::log('publication_failure',['stage'=>'lock','database_error'=>'lock_wait','sql'=>'secret']);
    $check(!isset($logs[0][1]['sql']),'Logger rejects arbitrary context');
    echo "$checks publication diagnostic checks passed\n";
}
