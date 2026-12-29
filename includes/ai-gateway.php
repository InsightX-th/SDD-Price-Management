<?php
declare(strict_types=1);
namespace SDD;

/** Pull transport. Only paired devices can claim inference tasks; all price writes stay in AIImport. */
final class AIGateway {
    private const VERSION=1;
    private const ATTEMPTS=4;
    private const OPTION='sdd_ai_gateway_device';
    private const PAIR='sdd_ai_gateway_pair';
    private static function table():string {global $wpdb;return $wpdb->prefix.'sdd_ai_gateway_queue';}

    public static function install():void {
        global $wpdb;
        if (get_option('sdd_ai_gateway_schema')==='1') return;
        $table=self::table();
        if ($wpdb->query("CREATE TABLE IF NOT EXISTS $table (
            id char(64) NOT NULL, job char(36) NOT NULL DEFAULT '', revision bigint unsigned NOT NULL DEFAULT 0,
            actor bigint unsigned NOT NULL, kind varchar(20) NOT NULL, destination char(64) NOT NULL,
            state varchar(16) NOT NULL, available bigint unsigned NOT NULL, expires bigint unsigned NOT NULL,
            attempt int unsigned NOT NULL DEFAULT 0, lease char(64) NOT NULL DEFAULT '', lease_until bigint unsigned NOT NULL DEFAULT 0,
            payload longtext NOT NULL, result longtext NOT NULL,
            PRIMARY KEY(id), KEY ready(state,available), KEY leases(state,lease_until), KEY expiry(expires), KEY job(job)
        ) ENGINE=InnoDB ".$wpdb->get_charset_collate())!==false) update_option('sdd_ai_gateway_schema','1',false);
    }
    public static function cleanup():void {
        global $wpdb;
        if (get_option('sdd_ai_gateway_schema')==='1') $wpdb->query($wpdb->prepare('DELETE FROM '.self::table().' WHERE expires<=%d',time()));
        $pair=get_option(self::PAIR,[]);
        if (is_array($pair)&&($pair['expires']??0)<=time()) delete_option(self::PAIR);
    }
    private static function locked(callable $run):mixed {
        global $wpdb;
        $lock='sdd-gateway-'.md5(DB_NAME.$wpdb->prefix);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1) throw new \RuntimeException('Gateway กำลังดำเนินการ กรุณาลองใหม่');
        try {return $run();} finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    private static function device():array {
        global $wpdb;
        // Authorization must see revocation even if another request cached the previous option.
        return (array)maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",self::OPTION)));
    }
    public static function status(bool $details=false):array {
        global $wpdb;
        $d=self::device();$now=time();
        $paired=!empty($d['id']);
        $online=$paired&&($d['seen']??0)>=$now-90;
        $stats=['queued'=>0,'processing'=>0];
        if ($details&&get_option('sdd_ai_gateway_schema')==='1') {
            foreach ($wpdb->get_results($wpdb->prepare('SELECT state, COUNT(*) n FROM '.self::table()." WHERE expires>%d AND state IN ('queued','leased') GROUP BY state",$now),ARRAY_A) as $row) {
                $stats[$row['state']==='leased'?'processing':'queued']=(int)$row['n'];
            }
        }
        $history=[];
        if ($details&&get_option('sdd_ai_gateway_schema')==='1') {
            $history=$wpdb->get_results($wpdb->prepare('SELECT kind,state,attempt,available FROM '.self::table().' WHERE expires>%d ORDER BY available DESC, id DESC LIMIT 10',$now),ARRAY_A);
        }
        return ['paired'=>$paired,'online'=>$online,'ready'=>$paired&&!empty($d['config']),
            'ai_online'=>$online&&($d['ai']??false),'paused'=>$online&&($d['paused']??false),
            'name'=>$d['name']??'','version'=>$d['version']??'','last_seen'=>(int)($d['seen']??0),
            'worker_issue'=>$d['worker_issue']??'',
            'site'=>home_url('/'),'protocol'=>self::VERSION,'history'=>$history,
            'download'=>is_file(dirname(__DIR__).'/assets/gateway/SoundDD-AI-Gateway.dmg')?plugins_url('assets/gateway/SoundDD-AI-Gateway.dmg',SDD_FILE):'']+$stats;
    }
    public static function destination():string {
        $d=self::device();$s=AIClient::settings();
        return hash('sha256',wp_json_encode(['gateway',$d['id']??'',$d['config']??'',$s['model'],$s['temperature'],$s['timeout']]));
    }
    public static function saveSettings(array $in):array {
        return self::locked(static function()use($in){
            global $wpdb;
            $old=AIClient::settings();
            if ($old['transport']==='gateway'&&($in['transport']??'gateway')!=='gateway'&&get_option('sdd_ai_gateway_schema')==='1'
                &&$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table()." WHERE state='leased' AND lease_until>%d AND expires>%d LIMIT 1",time(),time()))) {
                throw new \RuntimeException('รอ Gateway ประมวลผลหน้านี้ให้เสร็จก่อนเปลี่ยนโหมด');
            }
            return AIClient::save($in);
        });
    }
    public static function ready():bool {
        $d=self::device();return !empty($d['id'])&&!empty($d['config']);
    }
    private static function secure():bool {
        // Production uses HTTPS. Local development may explicitly use a loopback HTTP site.
        if (is_ssl()&&wp_parse_url(home_url('/'),PHP_URL_SCHEME)==='https') return true;
        return in_array(wp_parse_url(home_url('/'),PHP_URL_HOST),['localhost','127.0.0.1','::1','[::1]'],true)
            && in_array(wp_get_environment_type(),['local','development'],true);
    }
    private static function authorized(\WP_REST_Request $r):bool {
        $token=$r->get_header('x-sdd-gateway-token');$d=self::device();
        return self::secure()&&is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)
            && !empty($d['token_hash'])&&hash_equals($d['token_hash'],hash('sha256',$token));
    }
    public static function routes():void {
        foreach (['status'=>'GET','code'=>'POST','revoke'=>'POST','test'=>'POST','test-result'=>'POST'] as $action=>$method) {
            register_rest_route('sdd/v1','/ai/gateway/'.$action,['methods'=>$method,
                'permission_callback'=>static fn($r)=>API::permission($r,'manage_options'),
                'callback'=>static fn($r)=>self::admin($action,$r)]);
        }
        foreach (['pair','heartbeat','claim','renew','complete','fail'] as $action) {
            register_rest_route('sdd/v1','/ai/gateway/'.$action,['methods'=>'POST',
                'permission_callback'=>static fn($r)=>($action==='pair'?self::secure():self::authorized($r))
                    ?true:API::error('gateway_auth','Gateway ไม่ได้รับอนุญาต',403),
                'callback'=>static fn($r)=>self::remote($action,$r)]);
        }
    }
    private static function noCache(array $value):\WP_REST_Response {
        return new \WP_REST_Response($value,200,['Cache-Control'=>'no-store, private','Pragma'=>'no-cache']);
    }
    public static function admin(string $action,\WP_REST_Request $r):mixed {
        try {
            $in=$r->get_json_params()?:[];
            if ($action==='status') return self::noCache(self::status(true));
            if ($action==='test-result') {
                $row=self::find((string)($in['id']??''));
                if (!$row||$row['job']!==''||(int)$row['actor']!==get_current_user_id()||(int)$row['expires']<=time()) return API::error('gateway_missing','ไม่พบผลการทดสอบ',404);
                return self::noCache(['state'=>$row['state'],'result'=>json_decode($row['result'],true)]);
            }
            return self::noCache(self::locked(static function()use($action,$in){
                if ($action==='code') {
                    if (!self::secure()) throw new \RuntimeException('การเชื่อมต่อ Gateway ต้องใช้ HTTPS หรือ Local localhost');
                    if (self::device()) throw new \RuntimeException('ยกเลิกอุปกรณ์เดิมก่อนเชื่อมต่อเครื่องใหม่');
                    $code=strtoupper(bin2hex(random_bytes(12)));
                    $expires=time()+600;
                    update_option(self::PAIR,['hash'=>hash('sha256',$code),'expires'=>$expires],false);
                    return ['code'=>$code,'expires'=>$expires,'site'=>home_url('/')];
                }
                if ($action==='revoke') {
                    delete_option(self::OPTION);delete_option(self::PAIR);
                    // Old tasks cannot be sent to a replacement device.
                    return self::status(true);
                }
                if (AIClient::settings()['transport']!=='gateway'||!self::ready()) throw new \RuntimeException('เชื่อมต่อและตั้งค่า Gateway ก่อนทดสอบ');
                $test=(string)($in['test']??'');
                $request=AIClient::testRequest($test,(string)($in['text']??''),$in['model']??null);
                $id=hash('sha256',wp_generate_uuid4());
                self::insert($id,'',0,get_current_user_id(),$test,self::destination(),time()+900,$request);
                return ['id'=>$id,'state'=>'queued'];
            }));
        } catch (\RuntimeException $e) {return API::error('gateway_state',$e->getMessage(),409);}
        catch (\Throwable $e) {return API::error('gateway_failed','ไม่สามารถดำเนินการ Gateway ได้',500);}
    }
    private static function pair(array $in):array {
        $code=strtoupper(preg_replace('/[^a-f0-9]/i','',(string)($in['code']??'')));
        $pair=(array)get_option(self::PAIR,[]);
        if (self::device()||strlen($code)!==24||($pair['expires']??0)<=time()||!hash_equals($pair['hash']??'',hash('sha256',$code))) {
            throw new \RuntimeException('รหัสเชื่อมต่อไม่ถูกต้องหรือหมดอายุ');
        }
        if ((int)($in['protocol']??0)!==self::VERSION) throw new \RuntimeException('Gateway คนละรุ่น กรุณาอัปเดต');
        $token=bin2hex(random_bytes(32));
        $device=['id'=>wp_generate_uuid4(),'token_hash'=>hash('sha256',$token),
            'name'=>mb_substr(sanitize_text_field($in['name']??'Mac'),0,80),'version'=>mb_substr(sanitize_text_field($in['version']??''),0,32),'seen'=>time()];
        if (!update_option(self::OPTION,$device,false)) throw new \RuntimeException('บันทึกอุปกรณ์ไม่สำเร็จ');
        delete_option(self::PAIR);
        return ['token'=>$token,'id'=>$device['id'],'protocol'=>self::VERSION];
    }
    private static function rateLimit():void {
        $device=self::device();$key='sdd_gateway_rate_'.md5(($device['id']??'').gmdate('YmdHi'));
        $count=(int)get_transient($key);
        if ($count>=120) throw new \RuntimeException('คำขอ Gateway ถี่เกินไป กรุณารอหนึ่งนาที');
        set_transient($key,$count+1,120);
    }
    private static function heartbeat(array $in):array {
        if ((int)($in['protocol']??0)!==self::VERSION) throw new \RuntimeException('Gateway คนละรุ่น กรุณาอัปเดต');
        $d=self::device();$config=(string)($in['config']??'');
        if ($config!==''&&!preg_match('/^[a-f0-9-]{36}$/D',$config)) throw new \RuntimeException('การตั้งค่า Gateway ไม่ถูกต้อง');
        $d['config']=$config;$d['seen']=time();$d['ai']=($in['ai']??false)===true;$d['paused']=($in['paused']??false)===true;
        $d['phase_reporting']=($in['phase_reporting']??false)===true;
        $issue=(string)($in['worker_issue']??'');
        $d['worker_issue']=preg_match('/^(?:http_[1-5][0-9]{2}|network|timeout|invalid|auth)$/D',$issue)?$issue:'';
        if (!empty($in['version'])) $d['version']=mb_substr(sanitize_text_field($in['version']),0,32);
        update_option(self::OPTION,$d,false);
        return ['ok'=>true,'enabled'=>AIClient::settings()['transport']==='gateway','model'=>AIClient::settings()['model']];
    }
    private static function insert(string $id,string $job,int $revision,int $actor,string $kind,string $dest,int $expires,array $request=[]):void {
        global $wpdb;
        $sql=$wpdb->prepare('INSERT IGNORE INTO '.self::table().' (id,job,revision,actor,kind,destination,state,available,expires,payload,result) VALUES (%s,%s,%d,%d,%s,%s,%s,%d,%d,%s,%s)',
            $id,$job,$revision,$actor,$kind,$dest,'queued',time(),$expires,wp_json_encode($request),wp_json_encode(['queued_at'=>time(),'phase'=>'queued','phase_at'=>time()]));
        if ($wpdb->query($sql)===false) throw new \RuntimeException('บันทึกคิว Gateway ไม่สำเร็จ');
    }
    public static function queue(array $job):void {
        $id=hash('sha256',$job['id'].'|'.$job['revision']);
        self::insert($id,$job['id'],$job['revision'],$job['actor'],'import',$job['destination'],$job['expires']);
    }
    public static function recommend(array $job,int $index,array $facts):array {
        if (!self::ready()) throw new \RuntimeException('Gateway ยังไม่พร้อมให้คำแนะนำ');
        $id=hash('sha256',implode('|',['recommend',$job['id'],$job['revision'],$index,get_current_user_id(),self::destination()]));
        return self::locked(static function()use($id,$facts,$job){
            $existing=self::find($id);
            if ($existing&&(int)$existing['expires']<=time()) {
                global $wpdb;$wpdb->delete(self::table(),['id'=>$id]);$existing=null;
            }
            if (!$existing) self::insert($id,'',$job['revision'],get_current_user_id(),'recommendation',self::destination(),time()+900,AIClient::recommendationRequest($facts)+['price_scope'=>(int)$facts['product_id']]);
            $row=self::find($id);
            return ['state'=>$row['state'],'result'=>in_array($row['state'],['completed','failed'],true)?self::telemetry($row):null];
        });
    }
    private static function taskId(array $job):string {return hash('sha256',$job['id'].'|'.$job['revision']);}
    private static function telemetry(array $row):array {
        $data=json_decode($row['result'],true);
        return is_array($data)?$data:[];
    }
    public static function resume(array $job):void {
        global $wpdb;
        self::queue($job);
        $row=self::find(self::taskId($job));
        if (!$row||$row['destination']!==self::destination()) return;
        if ($row['state']==='queued') {
            // A manual retry may end the backoff, but cannot reset its attempt count.
            if ($wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET available=%d WHERE id=%s AND state='queued' AND available>%d",time(),$row['id'],time()))===false) throw new \RuntimeException('บันทึกคิว Retry ไม่สำเร็จ');
        } elseif (in_array($row['state'],['cancelled','completed','failed'],true)) {
            // The caller verifies the current draft revision and holds its lock.
            self::update($row['id'],['state'=>'queued','available'=>time(),'attempt'=>0,'lease'=>'','lease_until'=>0,
                'result'=>wp_json_encode(['queued_at'=>time(),'phase'=>'queued','phase_at'=>time()])]);
        }
    }
    /** A user sees only their own job; other queue items are represented by a count. */
    public static function progress(array $job):array {
        global $wpdb;
        $now=time();$status=self::status();$s=AIClient::settings();
        $row=self::find(self::taskId($job));$meta=$row?self::telemetry($row):[];
        $state=$row['state']??'missing';
        $leased=$state==='leased'&&(int)$row['lease_until']>$now;
        $retry=$state==='queued'&&(int)$row['available']>$now;
        $changed=$job['destination']!==self::destination()||$s['transport']!=='gateway'||!$s['enabled'];
        $stage=match(true) {
            $changed=>'destination_changed',
            !$status['ready']=>'unpaired',
            !$status['online']=>'offline',
            $state==='missing'=>'missing',
            $leased=>in_array($meta['phase']??'',['analyzing','reporting'],true)?$meta['phase']:'claimed',
            $state==='leased'=>'lease_expired',
            $status['paused']=>'paused',
            !$status['ai_online']=>'ai_offline',
            $retry=>'retry_wait',
            $state==='queued'&&!empty($status['worker_issue'])=>'claim_error',
            $state==='queued'=>'queued',
            default=>'stale'
        };
        $ahead=0;
        if ($state==='queued'&&!$retry) {
            $ahead=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE id<>%s AND expires>%d AND ((state='leased' AND lease_until>%d) OR (state='queued' AND available<=%d AND (available<%d OR (available=%d AND id<%s))))",
                $row['id'],$now,$now,$now,(int)$row['available'],(int)$row['available'],$row['id']));
            if ($stage==='queued'&&$ahead>0) $stage='waiting_turn';
        }
        return array_intersect_key($status,array_flip(['ready','online','ai_online','paused','last_seen','worker_issue']))+[
            'destination_changed'=>$changed,'stage'=>$stage,'state'=>$state,'ahead'=>$ahead,'attempt'=>(int)($row['attempt']??0),
            'max_attempts'=>self::ATTEMPTS,'queued_at'=>(int)($meta['queued_at']??$row['available']??0),
            'claimed_at'=>(int)($meta['claimed_at']??0),'phase_at'=>(int)($meta['phase_at']??0),
            'last_activity'=>(int)($meta['last_activity']??$meta['phase_at']??0),'last_error'=>(string)($meta['last_error']??''),
            'retry_at'=>$retry?(int)$row['available']:0,'lease_until'=>$state==='leased'?(int)$row['lease_until']:0,
            'server_time'=>$now,'timeout'=>(int)$s['timeout'],
            'chunk_total'=>(int)($meta['chunk']['total']??$job['pages'][$job['done']]['chunk_total']??0),
            'chunk_done'=>(int)($job['pages'][$job['done']]['chunk_done']??0),
            'chunk_from'=>(int)($meta['chunk']['start']??0),'chunk_to'=>(int)($meta['chunk']['end']??0)];
    }
    public static function cancel(string $job):void {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='cancelled', lease='', lease_until=0 WHERE job=%s AND state IN ('queued','leased')",$job));
    }
    private static function find(string $id):?array {
        global $wpdb;
        if (!preg_match('/^[a-f0-9]{64}$/D',$id)) return null;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%s',$id),ARRAY_A)?:null;
    }
    private static function update(string $id,array $fields):void {
        global $wpdb;
        if ($wpdb->update(self::table(),$fields,['id'=>$id])===false) throw new \RuntimeException('บันทึกสถานะ Gateway ไม่สำเร็จ');
    }
    private static function request(array $row):?array {
        if ($row['destination']!==self::destination()) return null;
        if ($row['job']==='') {
            $request=json_decode($row['payload'],true);
            if ($row['kind']==='recommendation') {
                $actor=get_current_user_id();wp_set_current_user((int)$row['actor']);
                try { if (!PriceAccess::product((int)($request['price_scope']??0))) return null; }
                finally {wp_set_current_user($actor);}
                unset($request['price_scope']);
            }
            return $request;
        }
        return AIImport::gatewayRequest($row);
    }
    private static function terminal(array $row,?array $request,?array $in,string $message=''):bool {
        global $wpdb;
        $result=[];$items=null;
        if ($request&&$in&&$message==='') {
            try {
                $output=AIClient::response($request,(int)($in['status']??0),$in['data']??null);
                if ($row['job']===''&&$row['kind']==='recommendation') $result=AIClient::recommendationResult($output);
                elseif ($row['job']==='') $result=AIClient::testResult($row['kind'],$request,$output,max(0,min(3600000,(int)($in['ms']??0))));
                else $items=AIClient::items($output);
            } catch (\Throwable $e) {$message=$e instanceof \RuntimeException?$e->getMessage():'รูปแบบผลตอบกลับ AI ไม่ถูกต้อง';}
        }
        if ($row['job']===''&&$message!=='') $result=['ok'=>false,'message'=>$message,'status'=>(int)($in['status']??0),'ms'=>0];
        $commit=static function()use($wpdb,$row,$items,$message,$result):bool {
            if ($wpdb->query('START TRANSACTION')===false) throw new \RuntimeException('เริ่มบันทึกผล Gateway ไม่สำเร็จ');
            try {
                $accepted=$row['job']===''||AIImport::gatewayFinish($row,$items,$message);
                self::update($row['id'],['state'=>!$accepted?'cancelled':($message===''?'completed':'failed'),'lease'=>'','lease_until'=>0,'payload'=>'','result'=>wp_json_encode($result)]);
                if ($wpdb->query('COMMIT')===false) throw new \RuntimeException('บันทึกผล Gateway ไม่สำเร็จ');
                return $accepted;
            } catch (\Throwable $e) {$wpdb->query('ROLLBACK');throw $e;}
        };
        return $row['job']!==''?AIImport::gatewayLock($row['job'],$commit):$commit();
    }
    private static function retry(array $row,string $message):void {
        if ((int)$row['attempt']>=self::ATTEMPTS) {self::terminal($row,null,null,$message);return;}
        global $wpdb;
        $meta=self::telemetry($row);
        $meta['phase']='retry_wait';$meta['phase_at']=time();$meta['last_error']=$message;
        if ($wpdb->update(self::table(),['state'=>'queued','lease'=>'','lease_until'=>0,'available'=>time()+15*(2**max(0,(int)$row['attempt']-1)),
            'result'=>wp_json_encode($meta)],
            ['id'=>$row['id'],'state'=>'leased','lease'=>$row['lease']])===false) throw new \RuntimeException('บันทึกคิว Retry ไม่สำเร็จ');
    }
    private static function claim():array {
        global $wpdb;
        $s=AIClient::settings();$d=self::device();$now=time();$table=self::table();
        if ($s['transport']!=='gateway'||!self::ready()||!empty($d['paused'])) return ['task'=>null];
        $expired=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE state='leased' AND lease_until<=%d AND expires>%d LIMIT 10",$now,$now),ARRAY_A);
        foreach ($expired as $row) self::retry($row,'Gateway ขาดการเชื่อมต่อระหว่างประมวลผล');
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE state='leased' AND lease_until>%d AND expires>%d LIMIT 1",$now,$now))) return ['task'=>null];
        $filter=empty($d['ai'])?" AND job=''":'';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE state='queued' AND available<=%d AND expires>%d $filter ORDER BY available,id LIMIT 10",$now,$now),ARRAY_A);
        foreach ($rows as $row) {
            $request=self::request($row);
            if (!$request) {self::terminal($row,null,null,'งานหรือการตั้งค่า Gateway เปลี่ยน กรุณาสร้างงานใหม่');continue;}
            $lease=bin2hex(random_bytes(32));
            $meta=self::telemetry($row);$meta['claimed_at']=$now;$meta['phase']='claimed';$meta['phase_at']=$now;$meta['last_activity']=$now;
            if (isset($request['chunk'])) $meta['chunk']=$request['chunk'];else unset($meta['chunk']);
            // New clients acknowledge receipt before invoking AI. Legacy clients keep their existing lease window.
            $initialLease=!empty($d['phase_reporting'])?60:max(90,(int)$request['timeout']+30);
            $changed=$wpdb->update($table,['state'=>'leased','lease'=>$lease,'lease_until'=>$now+$initialLease,'attempt'=>(int)$row['attempt']+1,
                'result'=>wp_json_encode($meta)],
                ['id'=>$row['id'],'state'=>'queued']);
            if ($changed===false) throw new \RuntimeException('จองคิว Gateway ไม่สำเร็จ');
            if ($changed!==1) continue;
            return ['task'=>['id'=>$row['id'],'lease'=>$lease,'kind'=>$row['kind'],'request'=>$request,'attempt'=>(int)$row['attempt']+1]];
        }
        return ['task'=>null];
    }
    private static function leased(array $in):?array {
        $row=self::find((string)($in['id']??''));
        if (!$row||$row['state']!=='leased'||(int)$row['expires']<=time()||(int)$row['lease_until']<=time()
            ||!hash_equals($row['lease'],(string)($in['lease']??''))) return null;
        return $row;
    }
    public static function remote(string $action,\WP_REST_Request $r):mixed {
        try {
            if (strlen($r->get_body())>2500000) return API::error('gateway_size','ข้อมูล Gateway มีขนาดเกินกำหนด',413);
            $in=$r->get_json_params()?:[];
            return self::noCache(self::locked(static function()use($action,$r,$in){
                if ($action==='pair') return self::pair($in);
                if (!self::authorized($r)) throw new \RuntimeException('Gateway ถูกยกเลิกการเชื่อมต่อ');
                self::rateLimit();
                if ($action==='heartbeat') return self::heartbeat($in);
                if ($action==='claim') return self::claim();
                $row=self::leased($in);
                // A repeated completion after cancellation, expiry or committed success is harmless.
                if (!$row) return ['accepted'=>false];
                if ($row['destination']!==self::destination()||AIClient::settings()['transport']!=='gateway') {
                    self::terminal($row,null,null,'การตั้งค่า Gateway เปลี่ยน กรุณาสร้างงานใหม่');return ['accepted'=>false];
                }
                if ($action==='renew') {
                    $meta=self::telemetry($row);$phase=(string)($in['phase']??'');
                    if (!in_array($phase,['analyzing','reporting'],true)) $phase=($meta['phase']??'')==='reporting'?'reporting':'analyzing';
                    if (($meta['phase']??'')!==$phase) {$meta['phase']=$phase;$meta['phase_at']=time();}
                    $meta['last_activity']=time();
                    self::update($row['id'],['lease_until'=>time()+90,'result'=>wp_json_encode($meta)]);return ['accepted'=>true];
                }
                if ($action==='fail') {
                    $reason=match($in['reason']??''){
                        'timeout'=>'AI ตอบกลับเกินเวลา','network'=>'Gateway เชื่อมต่อ DGX Spark ไม่สำเร็จ',
                        'auth'=>'ตรวจสอบ API Key บน Gateway','size'=>'ผลตอบกลับ AI มีขนาดเกินกำหนด',
                        default=>'Gateway ประมวลผลไม่สำเร็จ'
                    };
                    if (in_array($in['reason']??'',['timeout','network'],true)) self::retry($row,$reason);
                    else self::terminal($row,null,null,$reason);
                    return ['accepted'=>true];
                }
                $status=(int)($in['status']??0);
                if (in_array($status,[429,502,503,504],true)) self::retry($row,"AI HTTP $status · ลองใหม่ไม่สำเร็จ");
                else {
                    $request=self::request($row);
                    return ['accepted'=>self::terminal($row,$request,$in,$request?'':'งานหรือสิทธิ์เปลี่ยนระหว่างประมวลผล')];
                }
                return ['accepted'=>true];
            }));
        } catch (\RuntimeException $e) {return API::error('gateway_state',$e->getMessage(),409);}
        catch (\Throwable $e) {return API::error('gateway_failed','ไม่สามารถดำเนินการ Gateway ได้',500);}
    }
}
