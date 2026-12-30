<?php
declare(strict_types=1);
namespace SDD;

require_once __DIR__.'/ai-client.php';
require_once __DIR__.'/ai-documents.php';
require_once __DIR__.'/ai-prices.php';
require_once __DIR__.'/ai-gateway.php';

final class AIImport {
    private const WORK='sdd_ai_process_page';
    private static function table():string {global $wpdb;return $wpdb->prefix.'sdd_ai_import';}
    public static function boot():void {
        add_action('rest_api_init',[self::class,'routes']);
        add_action('rest_api_init',[AIGateway::class,'routes']);
        add_action(self::WORK,[self::class,'work']);
        add_action('sdd_ai_cleanup',[self::class,'cleanup']);
        add_action('admin_init',static function(){
            if (current_user_can('manage_options')) self::install();
            elseif (PriceAccess::manage()) PriceUpdates::install();
        });
    }
    public static function install():void {
        global $wpdb;
        if (get_option('sdd_ai_schema')!=='1') {
            $table=self::table();
            $ok=$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
                job char(36) NOT NULL, slot varchar(80) NOT NULL, actor bigint unsigned NOT NULL,
                expires bigint unsigned NOT NULL, payload longtext NOT NULL,
                PRIMARY KEY(job,slot), KEY expiry(expires), KEY owner(actor,slot,expires)
            ) ENGINE=InnoDB ".$wpdb->get_charset_collate());
            if ($ok===false) return;
            update_option('sdd_ai_schema','1',false);
        }
        AIGateway::install();
        PriceUpdates::install();
        if (!wp_next_scheduled('sdd_ai_cleanup')) wp_schedule_event(time()+300,'hourly','sdd_ai_cleanup');
    }
    public static function cleanup():void {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM '.self::table().' WHERE expires<=%d',time()));
        AIGateway::cleanup();
    }
    private static function store(array $job,string $slot,array $data):void {
        global $wpdb;
        $json=wp_json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $expires=str_starts_with($slot,'audit-')?time()+90*DAY_IN_SECONDS:$job['expires'];
        if (!$json||$wpdb->replace(self::table(),['job'=>$job['id'],'slot'=>$slot,'actor'=>$job['actor'],'expires'=>$expires,'payload'=>$json])===false) throw new \RuntimeException('บันทึกร่างไม่สำเร็จ');
    }
    private static function read(string $id,string $slot='draft',bool $worker=false):array {
        global $wpdb;
        $sql=$wpdb->prepare('SELECT payload FROM '.self::table().' WHERE job=%s AND slot=%s AND expires>%d',$id,$slot,time());
        if (!$worker&&$slot!=='draft') $sql.=$wpdb->prepare(' AND actor=%d',get_current_user_id());
        $data=json_decode((string)$wpdb->get_var($sql),true);
        if (!is_array($data)) throw new \RuntimeException('ไม่พบงานหรือหมดอายุแล้ว');
        if (!$worker&&$slot==='draft') {
            $owner=(int)$data['actor']===get_current_user_id();
            $permitted=!empty($data['team'])?PriceAccess::manage()&&($owner||!in_array($data['state'],['upload','running'],true)):$owner;
            if (!$permitted) throw new \RuntimeException('ไม่พบงานหรือหมดอายุแล้ว');
        }
        if (!$worker&&$slot==='draft') foreach($data['rows']??[] as $index=>$row) {
            if (!empty($row['product']['id'])&&!PriceAccess::product((int)$row['product']['id'])) throw new \RuntimeException('ขอบเขตสิทธิ์สินค้าเปลี่ยน กรุณาตรวจสอบงาน');
            if ($data['state']==='review'&&$row['state']==='skip'&&!isset($row['skip_reason'])&&AIPrices::needsConfirmation($row)) {
                $data['rows'][$index]['state']='draft';
            }
        }
        return $data;
    }
    /** PriceUpdates authorizes the approved revision and source owner before invoking this. */
    public static function approvedSource(string $draft,int $page):array { return self::read($draft,'page-'.$page,true); }
    private static function save(array &$job):void {
        $job['revision']++;
        if (!empty($job['team'])) {
            $previous=$job['revision']>1?self::read($job['id'],'draft',true):[];
            foreach ($job['rows'] as $index=>&$row) {
                $row['row_id']??=wp_generate_uuid4();
                if (($previous['rows'][$index]??null)!==$row) $row['row_version']=$job['revision'];
            }
            unset($row);
        }
        self::store($job,'draft',$job);
        $summary=array_intersect_key($job,array_flip(['id','mode','expires','revision','state','name','done','team']));
        self::store($job,'summary',$summary);
        if (!empty($job['team'])) {
            $summary['total']=count($job['rows']);
            $summary['actor']=$job['actor'];
            $summary['pending']=count(array_filter($job['rows'],[self::class,'teamPending']));
            $summary['checked']=count(array_filter($job['rows'],static fn($row)=>in_array($row['state'],['reviewed','saved'],true)));
            self::store($job,'team-summary',$summary);
        }
    }
    private static function locked(string $id,callable $run,int $wait=0):mixed {
        global $wpdb;
        $lock='sdd-ai-'.md5(DB_NAME.$wpdb->prefix.$id);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)',$lock,$wait))!==1) throw new \RuntimeException('มีงานกำลังทำอยู่ กรุณาลองใหม่');
        try {return $run();} finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    private static function teamPending(array $row):bool {
        return $row['state']==='draft'||!empty($row['needs_help'])||($row['skip_reason']??'')==='paused';
    }
    private static function teamPosition(array $job):int {
        $saved=null;
        try { $saved=self::read($job['id'],'team-position-'.get_current_user_id(),true); }
        catch (\RuntimeException $e) { /* First visit to this draft. */ }
        $leases=self::teamLeases($job);
        $start=(int)($saved['index']??0);
        $count=count($job['rows']);
        for ($n=0;$n<$count;$n++) {
            $index=($start+$n)%$count;
            if ($job['rows'][$index]['state']==='draft'&&!isset($leases[$index])) return $index;
        }
        return min($start,max(0,$count-1));
    }
    private static function teamLeases(array $job):array {
        global $wpdb;
        $data=$wpdb->get_var($wpdb->prepare('SELECT payload FROM '.self::table().' WHERE job=%s AND slot=%s AND expires>%d',$job['id'],'team-leases',time()));
        if ($wpdb->last_error) throw new \RuntimeException('ตรวจสอบแถวที่กำลังแก้ไขไม่ได้');
        $leases=json_decode((string)$data,true)?:[];
        return array_filter($leases,static fn($lease)=>$lease['until']>time());
    }
    private static function teamChanges(array $job,int $since):array {
        $changes=['revision'=>$job['revision'],'state'=>$job['state'],'price_job'=>$job['price_job']??null,
            'price_settings'=>$job['price_settings']??null,'total'=>count($job['rows']),'rows'=>[],'locks'=>[]];
        foreach ($job['rows'] as $index=>$row) {
            if (($row['row_version']??0)>$since) $changes['rows'][$index]=$row;
        }
        foreach (self::teamLeases($job) as $index=>$lease) {
            $changes['locks'][$index]=['user'=>$lease['user'],'name'=>$lease['name']];
        }
        return $changes;
    }
    private static function teamLease(array $job,array $in,bool $release):array {
        $index=$in['index']??null;$client=$in['client']??null;
        if ($job['state']!=='review'||!is_int($index)||!isset($job['rows'][$index])||!is_string($client)||!wp_is_uuid($client,4)) {
            throw new \RuntimeException('กรุณาเปิดรายการอีกครั้ง');
        }
        $leases=self::teamLeases($job);
        $user=get_current_user_id();
        $current=$leases[$index]??null;
        $mine=$current&&$current['user']===$user&&$current['client']===$client;
        if ($release) {
            if ($mine&&$current['token']===($in['token']??null)) {
                unset($leases[$index]);
                self::store($job,'team-leases',$leases);
            }
            return ['released'=>true];
        }
        $row=$job['rows'][$index];
        if (($in['row_id']??null)!==$row['row_id']||($in['row_version']??null)!==$row['row_version']||
            !in_array($row['state'],['draft','reviewed','skip'],true)) throw new \RuntimeException('รายการเปลี่ยนแล้ว กรุณาตรวจข้อมูลล่าสุด');
        if ($current&&!$mine) return ['busy'=>true,'name'=>$current['name']];
        foreach ($leases as $key=>$lease) {
            if ($lease['user']===$user&&$lease['client']===$client&&$key!==$index) unset($leases[$key]);
        }
        $token=$mine?$current['token']:wp_generate_uuid4();
        if (!$mine) self::store($job,'team-position-'.$user,['index'=>$index]);
        $leases[$index]=['user'=>$user,'name'=>wp_get_current_user()->display_name,'client'=>$client,'token'=>$token,'until'=>time()+90];
        self::store($job,'team-leases',$leases);
        return ['token'=>$token,'seconds'=>90];
    }
    private static function teamEdit(array &$job,int $index,array $in,string $action):array {
        global $wpdb;
        $request=$in['request_id']??null;
        if (!is_string($request)||!wp_is_uuid($request,4)||!isset($job['rows'][$index])) throw new \RuntimeException('ข้อมูลคำขอไม่ครบ');
        $actor=get_current_user_id();
        $slot='audit-team-'.$request;
        $digest=hash('sha256',wp_json_encode([$actor,$index,$action,$in]));
        $previous=$wpdb->get_var($wpdb->prepare('SELECT payload FROM '.self::table().' WHERE job=%s AND slot=%s',$job['id'],$slot));
        if ($wpdb->last_error) throw new \RuntimeException('ตรวจประวัติรายการไม่สำเร็จ');
        if ($previous!==null) {
            if ($digest!==(json_decode($previous,true)['digest']??null)) throw new \RuntimeException('คำขอนี้ถูกใช้กับข้อมูลอื่นแล้ว');
            return $job;
        }
        $before=$job['rows'][$index];
        $leases=self::teamLeases($job);
        $lease=$leases[$index]??null;
        if (!$lease||$lease['user']!==$actor||$lease['token']!==($in['token']??null)||$lease['client']!==($in['client']??null)||
            $before['row_id']!==($in['row_id']??null)||$before['row_version']!==($in['row_version']??null)) {
            throw new \RuntimeException('แถวนี้เปลี่ยนหรือหมดเวลาแก้ไข กรุณาตรวจข้อมูลล่าสุด');
        }
        $originalRows=$job['rows'];
        if ($action==='discussion') {
            $message=Policy::changeReason($in['message']??'');
            if (is_wp_error($message)||$message==='') throw new \RuntimeException('ระบุข้อความสั้น ๆ สำหรับทีม');
            $job['rows'][$index]['discussion'][]=['actor'=>$actor,'name'=>wp_get_current_user()->display_name,'message'=>$message,'time'=>time()];
            $job['rows'][$index]['needs_help']=true;
            $job['rows'][$index]['state']='draft';
            unset($job['rows'][$index]['skip_reason'],$job['rows'][$index]['reviewer'],$job['rows'][$index]['reviewedAt']);
        } else {
            AIPrices::edit($job,$index,$in);
            if (($in['skip']??false)===true&&($in['skip_reason']??'')==='paused') $job['rows'][$index]['skip_reason']='paused';
            if (in_array($job['rows'][$index]['state'],['reviewed','skip'],true)) unset($job['rows'][$index]['needs_help']);
        }
        $changes=[];
        $job['rows'][$index]['last_editor']=wp_get_current_user()->display_name;
        $job['rows'][$index]['last_actor']=$actor;
        $job['rows'][$index]['last_edit']=time();
        foreach ($job['rows'] as $key=>$row) {
            if ($key===$index) continue;
            if ($row!==$originalRows[$key]) {
                if (isset($leases[$key])) throw new \RuntimeException('มีผู้กำลังตรวจรายการซ้ำ กรุณาตรวจอีกครั้ง');
                if (!empty($row['needs_help'])) throw new \RuntimeException('กรุณาตรวจแถวซ้ำที่ทีมขอให้ช่วยดูก่อน');
                $changes[]=$key;
            }
        }
        if ($wpdb->query('START TRANSACTION')===false) throw new \RuntimeException('เริ่มบันทึกงานทีมไม่ได้');
        try {
            self::save($job);
            $after=$job['rows'][$index];
            self::store($job,$slot,['digest'=>$digest,'actor'=>$actor,'time'=>time(),'index'=>$index,'action'=>$action,
                'before'=>$before,'after'=>$after,'duplicates'=>$changes]);
            unset($leases[$index]);
            self::store($job,'team-leases',$leases);
            if ($wpdb->query('COMMIT')===false) throw new \RuntimeException('บันทึกงานทีมไม่สำเร็จ');
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
        return $job;
    }
    private static function enqueue(string $id,int $delay=0):void {
        if (function_exists('as_schedule_single_action')) {
            if (as_schedule_single_action(time()+$delay,self::WORK,[$id],'sdd-ai')) return;
        }
        wp_schedule_single_event(time()+$delay,self::WORK,[$id]);
    }
    private static function start(array $in):array {
        global $wpdb;
        $settings=AIClient::settings();
        $mode=$in['mode']??'';
        if (!in_array($mode,['regular','temporary','permanent'],true)||($mode==='temporary'&&!PriceAccess::manage())) throw new \RuntimeException('เลือกประเภทการปรับราคา');
        $templateOnly=($in['template_only']??false)===true&&$mode!=='temporary';
        if (!$templateOnly&&(!$settings['enabled']||($settings['transport']==='gateway'?!AIGateway::ready():!$settings['has_key']))) throw new \RuntimeException('เปิดใช้งาน AI และตั้งค่าการเชื่อมต่อก่อน หรือใช้ไฟล์ตัวอย่าง SKU / new_price');
        $hash=$in['hash']??'';
        if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) throw new \RuntimeException('รหัสเอกสารไม่ถูกต้อง');
        $quota='sdd_ai_import_quota_'.get_current_user_id().'_'.gmdate('YmdH');
        $used=(int)get_transient($quota);
        if ($used>=30) throw new \RuntimeException('เกินจำนวนงานนำเข้าต่อชั่วโมง กรุณารอรอบถัดไป');
        if (empty($in['repeat']) && $wpdb->get_var($wpdb->prepare("SELECT job FROM ".self::table()." WHERE actor=%d AND slot=%s AND expires>%d LIMIT 1",get_current_user_id(),'hash-'.$hash,time()))) throw new \RuntimeException('พบไฟล์ชุดเดิมในงานร่าง เลือกเปิดงานเดิมหรือยืนยันอัปโหลดซ้ำ');
        $job=['id'=>wp_generate_uuid4(),'actor'=>get_current_user_id(),'mode'=>$mode,'expires'=>time()+7*DAY_IN_SECONDS,
            'name'=>sanitize_file_name($in['name']??''),'state'=>'upload','done'=>0,'revision'=>0,'pages'=>[],'rows'=>[],'files'=>[],'size'=>0,
            'ocr'=>!$templateOnly&&$settings['ocr'],'pdf_text'=>!$settings['force_ocr_pdf'],'transport'=>$settings['transport'],'destination'=>self::destination(),'hash'=>$hash,'template_only'=>$templateOnly,'workflow_version'=>2];
        if (($in['team']??false)===true) {
            if (!PriceAccess::manage()) throw new \RuntimeException('ไม่มีสิทธิ์เปิดงานทีม');
            $job['team']=true;
        }
        if ($mode!=='temporary'&&isset($in['price_settings'])) {
            if (!is_array($in['price_settings'])) throw new \RuntimeException('ข้อมูลตั้งค่าการปรับราคาไม่ถูกต้อง');
            $preferences=self::priceSettings($in['price_settings']);
            if (is_wp_error($preferences)) throw new \RuntimeException($preferences->get_error_message());
            if ($preferences['execution']==='scheduled') {
                $effective=PriceUpdates::effectiveAt($preferences['date'].'T'.$preferences['time'],time());
                if (is_wp_error($effective)) throw new \RuntimeException($effective->get_error_message());
            }
            $job['price_settings']=$preferences;
        }
        self::save($job);
        set_transient($quota,$used+1,HOUR_IN_SECONDS);
        return $job;
    }
    private static function priceSettings(array $input):array|\WP_Error {
        $execution=$input['execution']??'';$date=$input['date']??'';$time=$input['time']??'00:00';
        $name=Policy::changeReason($input['group_name']??'');$note=Policy::changeReason($input['business_note']??'');
        if (!in_array($execution,['immediate','scheduled'],true)||!is_string($date)||($date!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))||
            !is_string($time)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)||is_wp_error($name)||mb_strlen($name)>120||is_wp_error($note)) return API::error('invalid_price_settings','ข้อมูลตั้งค่าการปรับราคาไม่ถูกต้อง',422);
        return ['execution'=>$execution,'date'=>$date,'time'=>$time,'group_name'=>$name,'business_note'=>$note];
    }
    private static function destination():string {
        $s=AIClient::settings();
        return $s['transport']==='gateway'?AIGateway::destination():hash('sha256',$s['url'].'|'.$s['model']);
    }
    private static function lineBoxes(string $text,mixed $input):array {
        if (!is_string($input)||strlen($input)>120000) return [];
        $boxes=json_decode($input,true,3);
        if (!is_array($boxes)||!array_is_list($boxes)||count($boxes)>2000||count($boxes)!==substr_count($text,"\n")+1) return [];
        foreach ($boxes as $i=>$box) {
            if (!is_array($box)||!array_is_list($box)||count($box)!==4||
                count(array_filter($box,static fn($v)=>is_int($v)||is_float($v)))!==4||
                min($box)<0||$box[2]<=0||$box[3]<=0||$box[0]+$box[2]>1.00001||$box[1]+$box[3]>1.00001) {
                $boxes[$i]=null;
            }
        }
        return $boxes;
    }
    private static function upload(array &$job,array $file,array $form):void {
        $path=$file['tmp_name']??'';
        if ($job['state']!=='upload'||!is_uploaded_file($path)||!empty($file['error'])||filesize($path)>20*MB_IN_BYTES) throw new \RuntimeException('อัปโหลดไม่สำเร็จ โปรดตรวจขนาดไฟล์และข้อจำกัด PHP');
        $index=(int)($form['fileIndex']??0);
        $name=sanitize_file_name($form['original']??$file['name']);
        $job['files'][$index]=$name;
        $job['source_hashes'][]=hash_file('sha256',$path);
        $job['size']+=filesize($path);
        if (count($job['files'])>10||$job['size']>50*MB_IN_BYTES) throw new \RuntimeException('เกิน 10 ไฟล์หรือ 50 MB');
        $count=0;
        foreach(AIDocuments::pages($path,$file['name']) as $page) {
            $n=count($job['pages']);
            if ($n>=50) throw new \RuntimeException('เกิน 50 หน้า กรุณาแบ่งงาน');
            $job['pages'][]=['name'=>$name,'index'=>$index,'number'=>(int)($form['page']??1)+$count++,'state'=>'pending'];
            if (AIDocuments::templateRows($page,$job['mode'])!==null) {
                $job['pages'][$n]['method']='price_template';
            } elseif (!empty($job['template_only'])) {
                if (!isset($page['cells'])) throw new \RuntimeException('กรุณาเลือกไฟล์ CSV หรือ Excel สำหรับการกำหนดคอลัมน์');
                $job['pages'][$n]['method']='manual_mapping';
            }
            if (!empty($job['ocr']) && isset($page['image'])) {
                $text=trim((string)($form['ocr']??''));
                if (strlen($text)>60000||!mb_check_encoding($text,'UTF-8')) throw new \RuntimeException('ข้อความ OCR เกิน 60 KB หรือรูปแบบไม่ถูกต้อง');
                $page['ocr']=$text;
                $boxes=self::lineBoxes($text,$form['line_boxes']??null);
                if ($boxes) $page['line_boxes']=$boxes;
                $source=($form['ocr_source']??'')==='pdf_text'?'pdf_text':'ocr';
                $page['text_source']=$source;
                $job['pages'][$n]['text_source']=$source;
                $table=$source==='pdf_text'?AIDocuments::retailPdfRows($text,$job['mode']):null;
                if ($table!==null) {
                    $job['pages'][$n]['method']='pdf_retail';
                } elseif (($job['transport']??'direct')==='gateway') {
                    $segments=AIDocuments::ocrSegments($text);
                    if ($segments) {
                        $job['pages'][$n]['chunk_total']=count($segments);
                        $job['pages'][$n]['chunk_done']=0;
                    }
                }
            }
            self::store($job,'page-'.$n,$page);
        }
        if (!$count) throw new \RuntimeException('ไม่มีข้อมูลในไฟล์');
    }
    public static function work(string $id):void {
        $actor=get_current_user_id();
        try {
            self::locked('worker',static function()use($id){
                $job=self::read($id,'draft',true);
                if ($job['state']!=='running') return;
                $i=$job['done']; $page=$job['pages'][$i]; $message='';
                $structured=self::structured($page);
                if (!$structured&&($job['transport']??'direct')==='gateway') return;
                wp_set_current_user($job['actor']);
                try {
                    if (!PriceAccess::prepare()||($job['mode']==='temporary'&&!PriceAccess::manage())||(!$structured&&$job['destination']!==self::destination())) throw new \RuntimeException('สิทธิ์หรือปลายทางเปลี่ยน กรุณาสร้างงานใหม่');
                    $started=self::locked($id,static function()use($job,$id,$i,$structured){
                        global $wpdb;
                        $current=self::read($id);
                        if ($current['revision']!==$job['revision']||$current['state']!=='running') return false;
                        self::store($job,'progress',['revision'=>$job['revision'],'page'=>$i,'stage'=>$structured?'structured_table':'direct_analyzing','phase_at'=>time(),'connection'=>(string)$wpdb->get_var('SELECT CONNECTION_ID()')]);
                        return true;
                    });
                    if (!$started) return;
                    [$src,$input,$image]=self::source($job);
                    if ($structured) {
                        $items=self::structuredItems($job,$src,$page);
                    } else $items=($src['ocr']??null)===''?[]:AIClient::extract($input,$image,$job['mode']);
                    $rows=self::rows($job,$src,$items);
                    $page['state']=$items?'ok':'empty';
                    $page['count']=count($rows);
                    $job['rows']=array_merge($job['rows'],$rows);
                } catch (\Throwable $e) {
                    $page['state']='error';
                    $message=$e instanceof \RuntimeException?$e->getMessage():'อ่านหน้านี้ไม่สำเร็จ';
                }
                // A deletion or cancellation may happen while the model is responding.
                // Check and save under the same per-job lock used by those actions.
                self::locked($id,static function()use($id,$job,$i,$page,$message){
                    if (self::read($id)['revision']!==$job['revision']) return;
                    self::advance($job,$page,$message);
                });
            });
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(),'กำลังทำ')) self::enqueue($id,15);
        } finally {wp_set_current_user($actor);}
    }
    private static function source(array $job):array {
        $src=self::read($job['id'],'page-'.$job['done'],true);
        $input=isset($src['image'])?'':wp_json_encode($src,JSON_UNESCAPED_UNICODE);
        $image=$src['image']??null;
        if (isset($src['ocr'])) {
            $image=null;$input="OCR text, lines numbered from 1:\n";
            foreach(explode("\n",$src['ocr']) as $num=>$line) $input.=($num+1).' | '.$line."\n";
        }
        return [$src,$input,$image];
    }
    private static function rows(array $job,array $src,array $items):array {
        if (count($items)+count($job['rows'])>500) throw new \RuntimeException('เกิน 500 รายการ กรุณาแบ่งเอกสาร');
        $rows=[];
        foreach ($items as $item) $rows[]=AIPrices::row($item,$src,$job['done']);
        return $rows;
    }
    /** Remove identical records repeated from reference lines, while retaining uncertain rows for manual review. */
    private static function mergeSegmentRows(array $items,bool $final=true):array {
        $identity=static function(array $item,int $line):string {
            $keys=['sku','model','brand','price','regular','discount','kind','start','end'];
            $values=[$line];
            foreach ($keys as $key) {
                $value=trim((string)($item[$key]??''));
                $values[]=in_array($key,['price','regular'],true)?str_replace(',','',$value):$value;
            }
            return hash('sha256',wp_json_encode($values));
        };
        $known=[];
        foreach ($items as $item) {
            $line=(int)($item['row']??0);
            if ($line>0) $known[$identity($item,$line)]=true;
        }
        $seen=[];$merged=[];
        foreach ($items as $item) {
            $line=(int)($item['row']??0);$reference=(int)($item['_sdd_reference_row']??0);
            if ($reference>0&&isset($known[$identity($item,$reference)])) continue;
            if ($line>0) {
                $key=$identity($item,$line);
                if (isset($seen[$key])) continue;
                $seen[$key]=true;
            }
            if ($final) unset($item['_sdd_reference_row']);
            $merged[]=$item;
        }
        return $merged;
    }
    private static function retailItems(array $job,array $src):array {
        $items=($src['text_source']??'')==='pdf_text'?AIDocuments::retailPdfRows((string)($src['ocr']??''),$job['mode']):null;
        if ($items===null) throw new \RuntimeException('รูปแบบตารางเปลี่ยน กรุณาอัปโหลดใหม่ด้วย OCR');
        return $items;
    }
    private static function structured(array $page):bool {
        return in_array($page['method']??'',['pdf_retail','price_template','manual_mapping'],true);
    }
    private static function structuredItems(array $job,array &$src,array $page):array {
        if ($page['method']==='manual_mapping') throw new \RuntimeException('เลือกคอลัมน์ SKU และราคาใหม่จากตารางด้านล่าง');
        if ($page['method']==='price_template') {
            $items=AIDocuments::templateRows($src,$job['mode']);
            if ($items===null) throw new \RuntimeException('ไม่พบหัวตาราง SKU และ new_price');
            $src['structured_method']='price_template';
            return $items;
        }
        $src['structured_method']='retail_pdf';
        return self::retailItems($job,$src);
    }
    /** Process consecutive verified table pages in a bounded request, then yield to the existing worker. */
    private static function consumeRetailPages(array &$job):void {
        $deadline=microtime(true)+4;
        while ($job['state']==='running'&&self::structured($job['pages'][$job['done']]??[])
            &&($job['pages'][$job['done']]['state']??'')==='pending') {
            $index=$job['done'];$page=$job['pages'][$index];
            try {
                if (!PriceAccess::prepare()||($job['mode']==='temporary'&&!PriceAccess::manage())) throw new \RuntimeException('ไม่มีสิทธิ์อ่านรายการราคา');
                [$src]=self::source($job);
                $items=self::structuredItems($job,$src,$page);
                $rows=self::rows($job,$src,$items);
                $page['state']='ok';$page['count']=count($rows);
                unset($page['error']);
                $job['rows']=array_merge($job['rows'],$rows);
            } catch (\Throwable $e) {
                $page['state']='error';
                $page['error']=$e instanceof \RuntimeException?$e->getMessage():'อ่านตารางไม่สำเร็จ';
            }
            $job['pages'][$index]=$page;$job['done']++;
            while (isset($job['pages'][$job['done']])&&$job['pages'][$job['done']]['state']!=='pending') $job['done']++;
            if ($job['done']>=count($job['pages'])) $job['state']='review';
            if (microtime(true)>=$deadline) break;
        }
    }
    private static function dispatch(array $job):void {
        if (self::structured($job['pages'][$job['done']]??[])) self::enqueue($job['id']);
        elseif (($job['transport']??'direct')==='gateway') AIGateway::queue($job);
        else self::enqueue($job['id']);
    }
    private static function persist(array &$job):void {
        global $wpdb;
        if ($job['state']==='running') self::consumeRetailPages($job);
        if (($job['transport']??'direct')!=='gateway'||$job['state']!=='running'||self::structured($job['pages'][$job['done']]??[])) {
            self::save($job);
            if ($job['state']==='running') self::dispatch($job);
            return;
        }
        if ($wpdb->query('START TRANSACTION')===false) throw new \RuntimeException('เริ่มบันทึกคิว Gateway ไม่สำเร็จ');
        try {
            self::save($job);self::dispatch($job);
            if ($wpdb->query('COMMIT')===false) throw new \RuntimeException('บันทึกคิว Gateway ไม่สำเร็จ');
        } catch (\Throwable $e) {$wpdb->query('ROLLBACK');throw $e;}
    }
    private static function advance(array &$job,array $page,string $message):void {
        unset($page['error']);
        if ($page['state']==='error') $page['error']=$message;
        $job['pages'][$job['done']]=$page;
        $job['done']++;
        while(isset($job['pages'][$job['done']])&&$job['pages'][$job['done']]['state']!=='pending') $job['done']++;
        if ($job['done']>=count($job['pages'])) $job['state']='review';
        self::save($job);
        if ($job['state']==='running') self::dispatch($job);
    }
    public static function gatewayLock(string $id,callable $run):mixed {return self::locked($id,$run);}
    private static function gatewayJob(array $task):?array {
        try {$job=self::read($task['job'],'draft',true);} catch (\RuntimeException $e) {return null;}
        return $job['state']==='running'&&($job['transport']??'direct')==='gateway'&&$job['revision']===(int)$task['revision']?$job:null;
    }
    public static function gatewayRequest(array $task):?array {
        return self::locked($task['job'],static function()use($task){
            $job=self::gatewayJob($task);
            if (!$job||$job['destination']!==self::destination()||!AIClient::settings()['enabled']) return null;
            $actor=get_current_user_id();
            try {
                wp_set_current_user($job['actor']);
                if (!PriceAccess::prepare()||($job['mode']==='temporary'&&!PriceAccess::manage())) return null;
                [$src,$input,$image]=self::source($job);
                $page=$job['pages'][$job['done']];
                $display=['name'=>$page['name'],'page'=>$job['done']+1,'total'=>count($job['pages'])];
                $segments=isset($src['ocr'])?AIDocuments::ocrSegments($src['ocr']):[];
                if ($segments) {
                    $index=(int)($page['chunk_done']??0);$segment=$segments[$index]??null;
                    if (!$segment) throw new \RuntimeException('ช่วงข้อมูล OCR ไม่ถูกต้อง');
                    $display+=['chunk'=>$index+1,'chunks'=>count($segments),'line_from'=>$segment['start'],'line_to'=>$segment['end']];
                    return AIClient::extractionRequest($segment['input'],null,$job['mode'])+['display'=>$display,
                        'chunk'=>['index'=>$index,'total'=>count($segments),'start'=>$segment['start'],'end'=>$segment['end']]];
                }
                return AIClient::extractionRequest($input,$image,$job['mode'])+['display'=>$display];
            } finally {wp_set_current_user($actor);}
        });
    }
    // Caller holds the per-job lock until its transaction has committed.
    public static function gatewayFinish(array $task,?array $items,string $message):bool {
        $job=self::gatewayJob($task);
        if (!$job) return false;
        $actor=get_current_user_id();
        try {
            wp_set_current_user($job['actor']);
            if (!PriceAccess::prepare()||($job['mode']==='temporary'&&!PriceAccess::manage())||$job['destination']!==self::destination()||!AIClient::settings()['enabled']) {
                foreach ($job['pages'] as &$page) if ($page['state']==='pending') {
                    $page['state']='error';$page['error']='สิทธิ์หรือการตั้งค่า AI เปลี่ยน กรุณาสร้างงานใหม่';
                }
                unset($page);
                $job['done']=count($job['pages']);$job['state']='review';self::save($job);return true;
            }
            $page=$job['pages'][$job['done']];$partialNext=false;
            try {
                if ($message!=='') throw new \RuntimeException($message);
                [$src]=self::source($job);
                if (($src['ocr']??null)==='') $items=[];
                $meta=json_decode((string)($task['result']??''),true);
                $chunk=$meta['chunk']??null;
                if (is_array($chunk)) {
                    // Chunk metadata records what was actually delivered, including for jobs started by an older release.
                    $segments=AIDocuments::ocrSegments((string)($src['ocr']??''));
                    $index=(int)($page['chunk_done']??0);$segment=$segments[$index]??null;
                    if (!$segment||(int)$chunk['index']!==$index||(int)$chunk['total']!==count($segments)
                        ||(int)$chunk['start']!==$segment['start']||(int)$chunk['end']!==$segment['end']) throw new \RuntimeException('ช่วงข้อมูล AI เปลี่ยน กรุณาลองอ่านหน้านี้ใหม่');
                    $previous=$index?self::read($job['id'],'partial-'.$job['done'],true)['items']:[];
                    $items=$items??[];
                    foreach ($items as &$item) {
                        unset($item['_sdd_reference_row']);
                        if (is_numeric($item['row']??null)&&((int)$item['row']<$segment['start']||(int)$item['row']>$segment['end'])) {
                            $item['_sdd_reference_row']=(int)$item['row'];
                            $item['row']=null;
                            $item['warning']=mb_substr((string)($item['warning']??'').' · AI อ้างบรรทัดนอกช่วงอ่าน กรุณาตรวจรายการซ้ำกับต้นฉบับ',0,200);
                        }
                    }
                    unset($item);
                    $items=self::mergeSegmentRows(array_merge($previous,$items??[]),false);
                    if (count($items)+count($job['rows'])>500) throw new \RuntimeException('เกิน 500 รายการ กรุณาแบ่งเอกสาร');
                    $page['chunk_total']=count($segments);
                    $partialNext=$index+1<$page['chunk_total'];
                    if ($partialNext) $page['chunk_done']=$index+1;
                }
                if (!$partialNext) {
                    if (is_array($chunk)) $items=self::mergeSegmentRows($items??[]);
                    $rows=self::rows($job,$src,$items??[]);
                    $page['state']=$rows?'ok':'empty';$page['count']=count($rows);
                    if (is_array($chunk)) $page['chunk_done']=$page['chunk_total'];
                    $job['rows']=array_merge($job['rows'],$rows);
                }
            } catch (\Throwable $e) {
                $partialNext=false;
                $meta=json_decode((string)($task['result']??''),true);
                if (isset($meta['chunk']['total'])) {
                    $page['chunk_total']=(int)$meta['chunk']['total'];
                    $page['chunk_done']=(int)($page['chunk_done']??0);
                }
                $page['state']='error';$message=$e instanceof \RuntimeException?$e->getMessage():'อ่านหน้านี้ไม่สำเร็จ';
            }
            if ($partialNext) {
                self::store($job,'partial-'.$job['done'],['items'=>$items]);
                $job['pages'][$job['done']]=$page;
                self::save($job);self::dispatch($job);
                return true;
            }
            self::advance($job,$page,$message);
            return true;
        } finally {wp_set_current_user($actor);}
    }
    private static function decorate(array $job):array {
        if (($job['transport']??'direct')==='gateway'&&$job['state']==='running') {
            if (self::structured($job['pages'][$job['done']]??[])) {
                $job['gateway']=['stage'=>'structured_table','state'=>'local','server_time'=>time()];
            } else $job['gateway']=AIGateway::progress($job);
        } elseif ($job['state']==='running') {
            global $wpdb;
            $job['progress']=['stage'=>'direct_queued','server_time'=>time()];
            try {
                $progress=self::read($job['id'],'progress');
                $worker=(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)','sdd-ai-'.md5(DB_NAME.$wpdb->prefix.'worker')));
                if ($worker!==''&&$worker===$progress['connection']&&$progress['revision']===$job['revision']&&$progress['page']===$job['done']) {
                    $job['progress']=['stage'=>$progress['stage'],'phase_at'=>$progress['phase_at'],'server_time'=>time()];
                }
            } catch (\RuntimeException) {}
        }
        return $job;
    }
    private static function deleteJobs(array $ids):array {
        global $wpdb;
        if (!$ids||count($ids)>100) throw new \RuntimeException('เลือกงานที่ต้องการลบ 1–100 งาน');
        $deleted=[];$failed=[];
        foreach ($ids as $id) {
            if (!is_string($id)||!wp_is_uuid($id,4)) throw new \RuntimeException('รหัสงานไม่ถูกต้อง');
        }
        foreach (array_unique($ids) as $id) {
            try {
                self::locked($id,static function()use($wpdb,$id){
                    $job=self::read($id);
                    if (!empty($job['team'])&&self::teamLeases($job)) throw new \RuntimeException('มีผู้กำลังตรวจงานนี้ กรุณาให้ทีมบันทึกก่อน');
                    if (!empty($job['price_job'])) {
                        $linked=PriceUpdates::detail($job['price_job']);
                        if (is_wp_error($linked)||in_array($linked['state'],['pending_approval','scheduled','processing','sync_pending'],true)) throw new \RuntimeException('งานนี้อยู่ระหว่างอนุมัติหรือดำเนินการ กรุณาเก็บเอกสารไว้ก่อน');
                    }
                    foreach ($job['rows'] as $row) {
                        if (in_array($row['state'],['writing','undoing'],true)) {
                            throw new \RuntimeException('ตรวจผลบันทึกหรือย้อนกลับให้เสร็จก่อนลบงาน');
                        }
                    }
                    // Keep the existing price audit records for their normal retention period.
                    $sql=$wpdb->prepare("DELETE FROM ".self::table()." WHERE job=%s AND actor=%d AND slot NOT LIKE %s",
                        $id,$job['actor'],'audit-%');
                    if ($wpdb->query($sql)===false) throw new \RuntimeException('ลบงานไม่สำเร็จ');
                    if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::WORK,[$id],'sdd-ai');
                    wp_clear_scheduled_hook(self::WORK,[$id]);
                    if (($job['transport']??'direct')==='gateway') AIGateway::cancel($id);
                });
                $deleted[]=$id;
            } catch (\RuntimeException $e) {
                $failed[]=['id'=>$id,'message'=>$e->getMessage()];
            }
        }
        return compact('deleted','failed');
    }
    public static function routes():void {
        $base='ai/imports/(?P<job>[a-f0-9-]{36})';
        foreach(['ai/settings'=>['GET','POST'],'ai/test'=>['POST'],'ai/imports'=>['GET','POST'],'ai/imports/delete'=>['POST'],'ai/find'=>['GET'],
            $base=>['GET'],$base.'/pages/(?P<page>\d+)'=>['GET'],$base.'/rows/(?P<row>\d+)'=>['POST'],
            $base.'/(?P<action>upload|run|retry|cancel|confirm|rollback|resume|dates|price-preview|price-submit|price-revise|price-settings|manual-map|recommend|bulk-review|bulk-exclude|team|claim|release|discussion)'=>['POST']] as $route=>$methods) {
            register_rest_route('sdd/v1','/'.$route,['methods'=>$methods,
                'permission_callback'=>static function($r)use($route){
                    $admin=in_array($route,['ai/settings','ai/test'],true);
                    $p=API::permission($r,$admin?'manage_options':'read');
                    return is_wp_error($p)?$p:($admin||PriceAccess::prepare());
                },'callback'=>[self::class,'handle']]);
        }
    }
    public static function handle(\WP_REST_Request $r):mixed {
        global $wpdb;
        try {
            $path=$r->get_route();$post=$r->get_method()==='POST';$in=$r->get_json_params()?:[];
            $params=$r->get_url_params();
            if ($path==='/sdd/v1/ai/settings') return $post?self::locked('worker',fn()=>AIGateway::saveSettings($in)):AIClient::settings();
            if ($path==='/sdd/v1/ai/test'&&AIClient::settings()['transport']==='gateway') return API::error('gateway_test','ใช้การทดสอบผ่าน Gateway',409);
            if ($path==='/sdd/v1/ai/test') return self::locked('worker',fn()=>AIClient::test($in['test']??'',(string)($in['text']??''),$in['model']??null));
            if ($path==='/sdd/v1/ai/find') return AIPrices::search((string)$r->get_param('q'),(int)$r->get_param('page'));
            if ($path==='/sdd/v1/ai/imports/delete') return self::deleteJobs(is_array($in['ids']??null)?$in['ids']:[]);
            if ($path==='/sdd/v1/ai/imports') {
                if ($post) return self::start($in);
                $list=$wpdb->get_col($wpdb->prepare("SELECT payload FROM ".self::table()." WHERE slot='summary' AND actor=%d AND expires>%d ORDER BY expires DESC LIMIT 100",get_current_user_id(),time()));
                $jobs=array_values(array_filter(array_map(fn($v)=>json_decode($v,true),$list),static fn($job)=>empty($job['team'])));
                $team=[];
                if (PriceAccess::manage()) {
                    $shared=$wpdb->get_col($wpdb->prepare("SELECT payload FROM ".self::table()." WHERE slot='team-summary' AND expires>%d ORDER BY expires DESC LIMIT 100",time()));
                    foreach ($shared as $value) {
                        $summary=json_decode($value,true);
                        try { $draft=self::read($summary['id']); } catch (\RuntimeException) { continue; }
                        if (!empty($draft['team'])) $team[]=$summary;
                    }
                }
                return ['jobs'=>$jobs,'team_jobs'=>$team,'ocr'=>AIClient::settings()['ocr'],'enabled'=>AIClient::settings()['enabled'],'transport'=>AIClient::settings()['transport'],'gateway'=>AIClient::settings()['transport']==='gateway'?array_intersect_key(AIGateway::status(),array_flip(['ready','online','ai_online','paused'])):null];
            }
            $id=$params['job'];
            if (!$post) {
                // Source access follows the current draft's product scope as well as its owner.
                $data=self::read($id);
                if (isset($params['page'])) return self::read($id,'page-'.(int)$params['page'],true);
                if (!empty($data['team'])&&$r->get_param('since')!==null) return self::teamChanges($data,(int)$r->get_param('since'));
                if (!isset($params['page'])&&$r->get_param('suggestions')!==null) {
                    if ($data['state']!=='review'||($data['mode']==='temporary'&&!PriceAccess::manage())) throw new \RuntimeException('กรุณาเปิดแบบร่างสำหรับตรวจสอบ');
                    return AIPrices::suggestions($data,max(0,(int)$r->get_param('suggestions')));
                }
                if (!empty($data['team'])&&$data['state']==='review') $data['resume_index']=self::teamPosition($data);
                return self::decorate($data);
            }
            $wait=isset($params['row'])||in_array($params['action']??'',['claim','release','discussion'],true)?2:0;
            return self::locked($id,static function()use($r,$id,$params,$in){
                $job=self::read($id);$action=$params['action']??'row';
                if ($action==='team') {
                    if (!PriceAccess::manage()||$job['state']!=='review'||(int)$job['actor']!==get_current_user_id()) {
                        throw new \RuntimeException('เปิดงานทีมได้จากแบบร่างที่คุณสร้าง');
                    }
                    if (!empty($job['team'])) return $job;
                    if (($in['revision']??null)!==$job['revision']) throw new \RuntimeException('กรุณาเปิดงานล่าสุด');
                    $job['team']=true;
                    if ($job['mode']!=='temporary') $job['workflow_version']=2;
                    self::save($job);
                    return $job;
                }
                if (!empty($job['team'])) {
                    if (in_array($action,['claim','release'],true)) return self::teamLease($job,$in,$action==='release');
                    if ($job['state']==='review'&&in_array($action,['row','discussion'],true)) {
                        return self::teamEdit($job,(int)($params['row']??$in['index']??-1),$in,$action);
                    }
                    if (in_array($action,['bulk-review','bulk-exclude','dates','retry','manual-map','confirm','rollback','price-preview','price-submit'],true)) {
                        if (self::teamLeases($job)) throw new \RuntimeException('มีแถวที่กำลังแก้ไข กรุณาให้ทีมบันทึกก่อน');
                    }
                    if (in_array($action,['price-preview','price-submit','confirm'],true)) {
                        foreach ($job['rows'] as $row) {
                            if (self::teamPending($row)) {
                                throw new \RuntimeException('ยังมีรายการรอตรวจหรือพักไว้ กรุณาตรวจให้ครบก่อนยืนยัน');
                            }
                        }
                    }
                }
                if (($job['mode']==='temporary'||in_array($action,['confirm','rollback'],true))&&!PriceAccess::manage()) {PriceUpdates::audit('','staff_mutation_denied',['action'=>$action]);return API::error('forbidden','ไม่มีสิทธิ์ดำเนินการปรับราคา',403);}
                if ($action==='upload') {
                    self::upload($job,$r->get_file_params()['file']??[],$r->get_body_params());
                } else {
                    if ($action==='price-submit'&&is_int($in['revision']??null)) {
                        $previous=PriceUpdates::replay($id,$in['revision'],$in['hash']??null);
                        if ($previous!==null) return $previous;
                    }
                    if (($in['revision']??null)!==$job['revision']) throw new \RuntimeException('มีการเปลี่ยนแปลง กรุณาเปิดงานล่าสุด');
                    if ($action==='price-settings'&&$job['state']==='review'&&$job['mode']!=='temporary') {
                        $preferences=self::priceSettings($in);if (is_wp_error($preferences)) return $preferences;
                        $job['price_settings']=$preferences;self::save($job);return $job;
                    }
                    if ($action==='recommend'&&$job['state']==='review'&&$job['mode']!=='temporary') {
                        $index=(int)($in['index']??-1);$row=$job['rows'][$index]??null;$product=(int)($row['product']['id']??0);
                        if (!$row||!PriceAccess::product($product)) return API::error('forbidden','เลือกสินค้าที่เข้าถึงได้ก่อน',403);
                        $current=TemporarySales::snapshot(Writer::fresh($product));$field=$job['mode']==='regular'?'regular_price':'sale_price';
                        $facts=['product_id'=>$product,'price_type'=>$job['mode'],'sku'=>$row['product']['sku'],'current_price'=>$current[$field],'proposed_price'=>$row['price'],'source_warning'=>$row['warning'],'review_error'=>$row['error'],'regular_price'=>$current['regular_price'],'permanent_sale'=>$current['sale_price'],'warning_percent'=>PriceUpdates::rules()['warning_percent']];
                        if (AIClient::settings()['transport']==='gateway') {
                            $job['revision']=$row['row_version']??$job['revision'];
                            return AIGateway::recommend($job,$index,$facts);
                        }
                        $slot='recommend-'.($row['row_version']??$job['revision']).'-'.$index.'-'.substr(hash('sha256',self::destination()),0,12);
                        try {$cached=self::read($id,$slot);} catch (\RuntimeException) {$cached=null;}
                        if ($cached!==null) return $cached;
                        $result=['state'=>'completed','result'=>AIClient::recommend($facts)];self::store($job,$slot,$result);return $result;
                    }
                    if ($action==='price-revise'&&$job['state']==='submitted') {
                        $previous=PriceUpdates::detail($job['price_job']);
                        if (is_wp_error($previous)) return $previous;
                        if (!in_array($previous['state'],['changes_requested','rejected','cancelled','failed','needs_review','partial_success'],true)) return API::error('price_job_state','ยังไม่สามารถแก้ไขรายการนี้ได้',409);
                        $applied=array_column(array_filter($previous['items'],static fn($item)=>$item['state']==='applied'),'product_id');
                        foreach ($job['rows'] as &$row) {
                            if (in_array($row['product']['id']??0,$applied,true)) $row['state']='skip';
                            elseif ($row['state']==='reviewed') { $row['state']='draft';unset($row['base'],$row['revisions'],$row['reviewedAt'],$row['reviewer']); }
                        }
                        unset($row);$job['state']='review';unset($job['price_job']);self::save($job);return $job;
                    }
                    if ($action==='price-preview') return PriceUpdates::protect(static fn()=>PriceUpdates::publicPreview($job,$in));
                    if ($action==='price-submit') {
                        $result=PriceUpdates::protect(static fn()=>PriceUpdates::submit($job,$in));
                        if (is_wp_error($result)) return $result;
                        $job['state']='submitted';$job['price_job']=$result['id'];self::save($job);
                        return $result;
                    }
                    if ($action==='resume'&&$job['state']==='running') {
                        if (self::structured($job['pages'][$job['done']]??[])) self::persist($job);
                        elseif (($job['transport']??'direct')==='gateway') AIGateway::resume($job);
                        else self::dispatch($job);
                        return self::decorate($job);
                    }
                    if ($action==='cancel'&&$job['state']!=='review') {
                        $job['state']='cancelled';
                        self::save($job);
                        if (($job['transport']??'direct')==='gateway') AIGateway::cancel($id);
                        return $job;
                    }
                    elseif ($action==='run'&&$job['pages']&&$job['state']==='upload') {
                        self::store($job,'hash-'.$job['hash'],['id'=>$id]);
                        $job['state']='running';
                    } elseif ($job['state']==='review') {
                        $i=(int)($params['row']??$in['index']??-1);
                        if (in_array($action,['bulk-review','bulk-exclude'],true)) {
                            $indices=$in['indices']??null;
                            if (($in['confirmed']??null)!==true||!is_array($indices)||!array_is_list($indices)||!$indices||count($indices)>50||count(array_filter($indices,'is_int'))!==count($indices)) throw new \RuntimeException('ยืนยันรายการที่เลือก 1–50 แถวก่อนดำเนินการ');
                            foreach (array_unique($indices) as $index) {
                                if (!isset($job['rows'][$index])) throw new \RuntimeException('ไม่พบรายการที่เลือก');
                                $row=&$job['rows'][$index];
                                if (!in_array($row['state'],['draft','reviewed'],true)) {unset($row);continue;}
                                if ($action==='bulk-exclude') {$row['state']='skip';$row['skip_reason']='excluded_by_user';$row['excluded_by']=get_current_user_id();$row['excluded_at']=time();unset($row['needs_help']);unset($row);continue;}
                                if (AIPrices::needsConfirmation($row)) {unset($row);continue;}
                                // Only verified, unambiguous source SKU rows may be reviewed in bulk.
                                if (($row['method']??'')!=='SKU'||($row['product']['sku']??null)!==$row['sku']) {unset($row);continue;}
                                $values=['product'=>$row['product']['id'],'price'=>$row['price'],'start'=>$row['start'],'end'=>$row['end'],'remove_sale'=>$row['remove_sale']??false,'review'=>true,'scheduled_review'=>($in['scheduled_review']??false)===true,'linked_sale_enabled'=>array_key_exists('linked_sale',$row),'linked_sale'=>$row['linked_sale']??''];unset($row);
                                AIPrices::edit($job,$index,$values);
                            }
                        } elseif ($action==='manual-map'&&$job['mode']!=='temporary'&&in_array($job['pages'][$i]['state']??'',['error','empty'],true)) {
                            $src=self::read($id,'page-'.$i,!empty($job['team']));
                            if (!is_int($in['sku_column']??null)||!is_int($in['price_column']??null)||!is_int($in['name_column']??null)) throw new \RuntimeException('กรุณาเลือกคอลัมน์');
                            $mapped=AIDocuments::mappedRows($src,$in['sku_column'],$in['price_column'],$in['name_column']);
                            if (count($mapped)+count($job['rows'])>500) throw new \RuntimeException('เกิน 500 รายการ กรุณาแบ่งเอกสาร');
                            $src['structured_method']='price_template';
                            foreach($mapped as $item) $job['rows'][]=AIPrices::row($item,$src,$i);
                            $job['pages'][$i]['state']=$mapped?'ok':'empty';$job['pages'][$i]['count']=count($mapped);unset($job['pages'][$i]['error']);
                        } elseif ($action==='dates' && $job['mode']==='temporary' && isset($job['rows'][$i])) {
                            $from=$job['rows'][$i];
                            if (!$from['start']||!$from['end']) throw new \RuntimeException('ต้องเลือกวันเริ่มและวันจบก่อน');
                            foreach ($job['rows'] as &$target) {
                                if ($target['state']!=='draft'||$job['pages'][$target['page']]['index']!==$job['pages'][$from['page']]['index']) continue;
                                if (!$target['start']&&!$target['end']) {
                                    $target['start']=$from['start'];$target['end']=$from['end'];
                                    $target['warning'].=' ใช้วันที่ร่วมจากแถว '.($i+1);
                                }
                            }
                            unset($target);
                        } elseif ($action==='retry'&&in_array($job['pages'][$i]['state']??'',['error','empty'],true)) {
                            $job['pages'][$i]['state']='pending';$job['done']=$i;$job['state']='running';
                        } elseif (!isset($job['rows'][$i])) throw new \RuntimeException('ไม่พบรายการ');
                        elseif ($action==='row') AIPrices::edit($job,$i,$in);
                        elseif (in_array($action,['confirm','rollback'],true)&&($in['confirmed']??null)===true) {
                            $undo=$action==='rollback';
                            if (!$undo&&($job['workflow_version']??1)>=2&&$job['mode']!=='temporary'&&$job['rows'][$i]['state']!=='writing') return API::error('price_preview_required','กรุณาตรวจสรุปการปรับราคาและยืนยันเวอร์ชันที่ได้รับอนุมัติ',409);
                            AIPrices::apply($job,$i,$undo,static function()use(&$job){self::save($job);});
                            $row=$job['rows'][$i];
                            self::store($job,'audit-'.$i.'-'.$job['revision'],['product'=>$row['product'],'mode'=>$job['mode'],'actor'=>get_current_user_id(),'time'=>time(),'page'=>$row['page'],'ai'=>$row['ai'],'origin'=>$row['origin']??'ai','price'=>$row['price'],'kind'=>$row['kind'],'originalKind'=>$row['originalKind']??null,'before'=>$row['base']??null,'operation'=>$row['op']??null,'undo'=>$row['undo']??null,'state'=>$row['state']]);
                        } else throw new \RuntimeException('คำสั่งไม่ถูกต้อง');
                    } else throw new \RuntimeException('สถานะงานเปลี่ยนแล้ว');
                }
                self::persist($job);
                return self::decorate($job);
            },$wait);
        } catch (\mysqli_sql_exception) {return API::error('ai_database','ยังยืนยันผลการดำเนินงานไม่ได้ กรุณาตรวจสถานะล่าสุด',503);}
        catch (\RuntimeException $e) {return API::error('ai_import',$e->getMessage(),409);}
        catch (\Throwable $e) {return API::error('ai_failed','ไม่สามารถดำเนินการได้ ตรวจรูปแบบข้อมูลและสถานะงาน',400);}
    }
}
