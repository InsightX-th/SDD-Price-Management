<?php
declare(strict_types=1);
namespace SDD;

/** Approved price intents. WooCommerce and Writer remain the canonical price domain. */
final class PriceUpdates {
    private const HOOK='sdd_price_update_execute';
    private const SCAN='sdd_price_update_scan';
    private const RETAIN='sdd_price_update_retention';
    private const LEAD=60;
    private const GRACE=900;
    private static array $nativeLocks=[];
    private static function table(string $name):string { global $wpdb; return $wpdb->prefix.'sdd_price_'.$name; }
    private static function json(array $value):string { return wp_json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
    public static function boot():void {
        add_action(self::HOOK,[self::class,'work']);
        add_action(self::SCAN,[self::class,'scan']);
        add_action(self::RETAIN,[self::class,'prune']);
        add_action('init',static function(){
            if (self::ready()&&!wp_next_scheduled(self::SCAN)) wp_schedule_event(time()+60,'sdd_minute',self::SCAN);
            if (self::ready()&&!wp_next_scheduled(self::RETAIN)) wp_schedule_event(time()+300,'daily',self::RETAIN);
        },20);
        add_action('rest_api_init',[self::class,'routes']);
        add_action('woocommerce_before_product_object_save',[self::class,'guardNativeWrite'],0);
        add_action('woocommerce_after_product_object_save',[self::class,'releaseNativeWrite'],PHP_INT_MAX);
    }
    public static function install():void {
        global $wpdb;
        if (self::ready()) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $cc=$wpdb->get_charset_collate();$jobs=self::table('jobs');$items=self::table('items');$audit=self::table('audit');$notifications=self::table('notifications');
        dbDelta("CREATE TABLE $jobs (
 id char(36) NOT NULL,
 draft_id char(36) NOT NULL,
 draft_revision bigint unsigned NOT NULL,
 creator bigint unsigned NOT NULL,
 approver bigint unsigned DEFAULT NULL,
 state varchar(30) NOT NULL,
 effective_at bigint unsigned NOT NULL,
 version bigint unsigned NOT NULL,
 snapshot_hash char(64) NOT NULL,
 snapshot longtext NOT NULL,
 reason varchar(300) NOT NULL DEFAULT '',
 approved_at bigint unsigned DEFAULT NULL,
 created_at bigint unsigned NOT NULL,
 updated_at bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY source_revision (draft_id,draft_revision),
 KEY due (state,effective_at,id),
 KEY creator (creator,created_at)
) ENGINE=InnoDB $cc;");
        dbDelta("CREATE TABLE $items (
 id char(36) NOT NULL,
 job_id char(36) NOT NULL,
 product_id bigint unsigned NOT NULL,
 field varchar(20) NOT NULL,
 effective_at bigint unsigned NOT NULL,
 reserved tinyint unsigned DEFAULT NULL,
 state varchar(20) NOT NULL,
 payload longtext NOT NULL,
 result longtext DEFAULT NULL,
 committed_at bigint unsigned DEFAULT NULL,
 attempts int unsigned NOT NULL DEFAULT 0,
 next_attempt_at bigint unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (id),
 UNIQUE KEY job_target (job_id,product_id,field),
 UNIQUE KEY reservation (product_id,field,effective_at,reserved),
 KEY product_timeline (product_id,reserved,effective_at),
 KEY job_state (job_id,state)
) ENGINE=InnoDB $cc;");
        dbDelta("CREATE TABLE $audit (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 job_id char(36) NOT NULL DEFAULT '',
 actor bigint unsigned NOT NULL,
 action varchar(40) NOT NULL,
 payload longtext NOT NULL,
 created_at bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 KEY job_time (job_id,created_at,id)
) ENGINE=InnoDB $cc;");
        dbDelta("CREATE TABLE $notifications (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 audit_id bigint unsigned NOT NULL,
 recipient bigint unsigned NOT NULL,
 job_id char(36) NOT NULL,
 action varchar(40) NOT NULL,
 status varchar(20) NOT NULL,
 attempts int unsigned NOT NULL DEFAULT 0,
 next_at bigint unsigned NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY event_recipient (audit_id,recipient),
 KEY due (status,next_at,id)
) ENGINE=InnoDB $cc;");
        foreach ([$jobs,$items,$audit,$notifications] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table))!=='InnoDB') return;
        }
        foreach ([$jobs=>['source_revision'=>['draft_id','draft_revision']],$items=>['job_target'=>['job_id','product_id','field'],'reservation'=>['product_id','field','effective_at','reserved']],$notifications=>['event_recipient'=>['audit_id','recipient']]] as $table=>$required) {
            $indexes=[];foreach($wpdb->get_results("SHOW INDEX FROM `$table`",ARRAY_A) as $index) if ((int)$index['Non_unique']===0) $indexes[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];
            foreach ($required as $name=>$columns) {
                $found=$indexes[$name]??[];ksort($found);
                if (array_values($found)!==$columns) return;
            }
        }
        update_option('sdd_price_updates_schema','3',false);
    }
    public static function ready():bool { return get_option('sdd_price_updates_schema')==='3'; }
    public static function rules():array {
        $stored=(array)get_option('sdd_price_update_rules',[]);
        return $stored+['version'=>1,'warning_percent'=>Policy::warningPercent(),'lead_seconds'=>self::LEAD,'grace_seconds'=>self::GRACE,'below_cost'=>'warning','missing_cost'=>'allow','cost_basis_confirmed'=>false,'email_notifications'=>false];
    }
    public static function controls():array {
        $local=in_array(wp_get_environment_type(),['local','development'],true);
        return (array)get_option('sdd_price_update_controls',[])+['version'=>1,'accept_new'=>$local,'execute'=>true];
    }
    public static function saveControls(array $input):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ควบคุมงาน','forbidden',403);
        return self::lock('reservation',static function()use($input){
            $old=self::controls();
            if (($input['version']??null)!==$old['version']||!is_bool($input['accept_new']??null)||!is_bool($input['execute']??null)) return self::failure('สถานะการควบคุมงานเปลี่ยนแล้ว กรุณารีเฟรช');
            $new=['version'=>$old['version']+1,'accept_new'=>$input['accept_new'],'execute'=>$input['execute']];
            self::transaction(static function()use($old,$new){if(!update_option('sdd_price_update_controls',$new,false))throw new \RuntimeException('save controls');self::audit('','execution_controls_changed',['before'=>$old,'after'=>$new]);});
            if (!$old['execute']&&$new['execute']) wp_schedule_single_event(time()+1,self::SCAN);return $new;
        });
    }
    public static function saveRules(array $input):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ตั้งค่าการปรับราคา','forbidden',403);
        return self::lock('reservation',static function()use($input){
            $previous=self::rules();
            if (($input['version']??null)!==$previous['version']||!is_int($input['warning_percent']??null)||$input['warning_percent']<1||$input['warning_percent']>100||!is_int($input['lead_seconds']??null)||$input['lead_seconds']<60||$input['lead_seconds']>3600||!is_int($input['grace_seconds']??null)||$input['grace_seconds']<60||$input['grace_seconds']>86400||!in_array($input['below_cost']??null,['warning','block'],true)||!is_bool($input['cost_basis_confirmed']??null)) return self::failure('ข้อมูลกฎราคาไม่ถูกต้องหรือถูกแก้ไขแล้ว');
            if (!is_bool($input['email_notifications']??null)||!in_array($input['missing_cost']??null,['allow','warning','block'],true)) return self::failure('กรุณาระบุการตั้งค่าต้นทุนและการแจ้งเตือน');
            $updated=array_intersect_key($input,array_flip(['warning_percent','lead_seconds','grace_seconds','below_cost','missing_cost','cost_basis_confirmed','email_notifications']))+['version'=>$previous['version']+1];
            self::transaction(static function()use($updated,$previous){
                if (!update_option('sdd_price_update_rules',$updated,false)) throw new \RuntimeException('บันทึกกฎราคาไม่สำเร็จ');
                self::audit('','rules_updated',['before'=>$previous,'after'=>$updated]);
            });return $updated;
        });
    }
    public static function ruleHistory():array|\WP_Error {
        if (!PriceAccess::manage()||!self::ready()) return self::failure('ไม่มีสิทธิ์ดูประวัติการตั้งค่า','forbidden',403);
        global $wpdb;
        $rows=$wpdb->get_results("SELECT id,actor,action,payload,created_at FROM ".self::table('audit')." WHERE job_id='' AND action IN ('rules_updated','execution_controls_changed') ORDER BY id DESC LIMIT 50",ARRAY_A);
        if ($wpdb->last_error||!is_array($rows)) return self::failure('อ่านประวัติการตั้งค่าไม่สำเร็จ','price_updates_unavailable',503);
        return ['items'=>self::auditDisplay($rows)];
    }
    private static function auditDisplay(array $events):array {
        foreach ($events as &$event) {
            $id=(int)$event['actor'];$actor=$id?get_userdata($id):false;
            $event['actor_name']=$actor?$actor->display_name:($id?'บัญชี #'.$id:'ระบบ');
        }
        unset($event);return $events;
    }
    public static function audit(string $job,string $action,array $payload=[]):void {
        if (!self::ready()) return;
        global $wpdb;
        self::insert(self::table('audit'),['job_id'=>$job,'actor'=>get_current_user_id(),'action'=>$action,'payload'=>self::json($payload),'created_at'=>time()]);
        $event=(int)$wpdb->insert_id;
        if ($job===''||!self::rules()['email_notifications']||!in_array($action,['submitted','confirmed','approved','changes_requested','rejected','cancelled','needs_review','dependency_cancelled','completed','partial_success','failed','sync_failed','superseded'],true)) return;
        $record=self::job($job);if (!$record) return;
        $recipients=[(int)$record['creator'],(int)$record['approver']];
        if ($action==='submitted') $recipients=array_merge($recipients,get_users(['role__in'=>['administrator','shop_manager'],'fields'=>'ID']));
        foreach (array_unique(array_filter(array_map('intval',$recipients))) as $recipient) self::insert(self::table('notifications'),['audit_id'=>$event,'recipient'=>$recipient,'job_id'=>$job,'action'=>$action,'status'=>'pending','next_at'=>time()]);
    }
    public static function deliverNotifications():void {
        if (!self::ready()||!self::rules()['email_notifications']) return;
        self::lock('notifications',static function(){
            global $wpdb;$table=self::table('notifications');$previous=get_current_user_id();
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE status='pending' AND next_at<=%d ORDER BY id LIMIT 20",time()),ARRAY_A);
            try {
                foreach ($rows as $row) {
                    $user=get_userdata((int)$row['recipient']);$job=self::job($row['job_id']);wp_set_current_user((int)$row['recipient']);
                    if (!$user||!is_email($user->user_email)||!$job||!self::visible($job)) {self::update($table,['status'=>'closed'],['id'=>$row['id']]);continue;}
                    // Persist the delivery claim before calling the mail transport. A lost acknowledgement
                    // remains a reviewable sending state rather than sending another copy blindly.
                    self::update($table,['status'=>'sending'],['id'=>$row['id']]);
                    $link=admin_url('admin.php?page=sdd-stock-price&ai=jobs&price_job='.$row['job_id']);
                    $ok=wp_mail($user->user_email,'[SoundDD] อัปเดตรายการปรับราคา','มีการอัปเดตรายการปรับราคาที่คุณมีสิทธิ์ตรวจสอบ: '.$link);
                    $attempt=(int)$row['attempts']+1;
                    self::update($table,['status'=>$ok?'sent':($attempt>=5?'failed':'pending'),'attempts'=>$attempt,'next_at'=>time()+min(3600,60*(2**$attempt))],['id'=>$row['id']]);
                }
            } finally { wp_set_current_user($previous); }
        });
    }
    public static function notifications():array {
        global $wpdb;if (!self::ready()) return ['items'=>[]];
        $user=get_current_user_id();$last=(int)get_user_meta($user,'sdd_price_notice_read',true);$scope=PriceAccess::manage()?'1=1':$wpdb->prepare('j.creator=%d',$user);
        $events=$wpdb->get_results($wpdb->prepare('SELECT a.id,a.job_id,a.action,a.created_at FROM '.self::table('audit').' a JOIN '.self::table('jobs')." j ON j.id=a.job_id WHERE $scope AND a.id>%d AND a.action IN ('submitted','confirmed','approved','changes_requested','rejected','cancelled','needs_review','dependency_cancelled','completed','partial_success','failed','sync_failed','superseded') ORDER BY a.id DESC LIMIT 50",$last),ARRAY_A);
        $items=[];foreach($events as $event){$job=self::job($event['job_id']);if($job&&self::visible($job))$items[]=$event;}
        return ['items'=>$items];
    }
    private static function failure(string $message,string $code='price_update_conflict',int $status=409):\WP_Error {
        if ($status===403&&get_current_user_id()) {try {self::audit('','access_denied',['code'=>$code]);} catch(\Throwable) {API::log('price_update_failure');}}
        return API::error($code,$message,$status);
    }
    public static function protect(callable $callback):mixed {
        try {return $callback();} catch (\Throwable) {API::log('price_update_failure');return self::failure('ไม่สามารถยืนยันผลการดำเนินงาน กรุณาเปิดรายการล่าสุดก่อนลองใหม่','price_update_unavailable',503);}
    }
    private static function lockName(string $identity):string {
        global $wpdb;return 'sdd-price-'.substr(hash('sha256',DB_NAME.$wpdb->prefix.$identity),0,48);
    }
    private static function lock(string $identity, callable $callback):mixed {
        global $wpdb;$lock=self::lockName($identity);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))!==1) return self::failure('ข้อมูลกำลังถูกใช้งาน กรุณาโหลดใหม่');
        try { return $callback(); } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }
    public static function effectiveAt(mixed $value,int $now):int|\WP_Error {
        if (!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value)) return self::failure('กรุณาระบุวันและเวลาในอนาคต','invalid_effective_at',422);
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new \DateTimeZone('Asia/Bangkok'));
        $lead=self::rules()['lead_seconds'];
        if (!$date||$date->format('Y-m-d\TH:i')!==$value||$date->getTimestamp()<$now+$lead) return self::failure('ต้องกำหนดเวลาอย่างน้อย '.$lead.' วินาทีในอนาคต','invalid_effective_at',422);
        return $date->getTimestamp();
    }
    private static function revisions(int $id,array $base):array {
        $out=[];foreach ($base as $field=>$value) $out[$field]=Writer::revision($id,$field);return $out;
    }
    private static function active(int $id):array {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare('SELECT id,job_id,effective_at,field,payload FROM '.self::table('items').' WHERE product_id=%d AND reserved=1 ORDER BY effective_at,id',$id),ARRAY_A);
        if ($wpdb->last_error||!is_array($rows)) throw new \RuntimeException('Cannot verify price reservations');
        return $rows;
    }
    /** The caller already holds Writer's per-product lock. */
    public static function writeGuard(int $id,string $op):true|\WP_Error {
        if (!self::ready()) return get_option('sdd_price_updates_schema')===false?true:self::failure('ระบบรายการตั้งเวลายังไม่พร้อม','price_updates_unavailable',503);
        $active=self::active($id);
        if (!$active||$active[0]['id']===$op) return true;
        return self::failure('สินค้ามีรายการปรับราคาที่ตั้งไว้ กรุณาตรวจสอบรายการตั้งเวลาก่อนแก้ราคา');
    }
    public static function guardNativeWrite(\WC_Product $product):void {
        if (Writer::active()||!$product->get_id()||get_option('sdd_price_updates_schema')===false||!array_intersect(array_keys($product->get_changes()),['regular_price','sale_price','price','date_on_sale_from','date_on_sale_to'])) return;
        global $wpdb;$key=spl_object_id($product);
        if (isset(self::$nativeLocks[$key])) return;
        $ids=[$product->get_id()];if($product->is_type('variation'))$ids[]=$product->get_parent_id();$ids=array_values(array_unique(array_filter($ids)));sort($ids,SORT_NUMERIC);$locks=[];
        try {
            foreach($ids as $id){$lock=Writer::productLock((int)$id);if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))!==1)throw new \WC_Data_Exception('sdd_price_locked','ข้อมูลราคากำลังถูกบันทึก กรุณาลองใหม่');$locks[]=$lock;}
            $result=self::writeGuard($product->get_id(),'');
            if(is_wp_error($result))throw new \WC_Data_Exception($result->get_error_code(),$result->get_error_message());
            self::$nativeLocks[$key]=$locks;
        } catch(\Throwable $e){foreach(array_reverse($locks) as $lock)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));throw $e;}
    }
    public static function releaseNativeWrite(\WC_Product $product):void {
        global $wpdb;$key=spl_object_id($product);
        foreach(array_reverse(self::$nativeLocks[$key]??[]) as $lock)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        unset(self::$nativeLocks[$key]);
    }
    private static function productsLocked(array $ids,callable $callback):mixed {
        global $wpdb;$parents=[];$ids=array_map('intval',$ids);
        foreach ($ids as $id) if (get_post_type($id)==='product_variation') $parents[]=(int)get_post_field('post_parent',$id);
        $ids=array_values(array_unique(array_filter(array_merge($ids,$parents))));sort($ids,SORT_NUMERIC);$locks=[];
        try {
            foreach ($ids as $id) {
                $lock=Writer::productLock($id);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))!==1) return self::failure('รายการสินค้ากำลังถูกแก้ไข กรุณาตรวจสอบใหม่');
                $locks[]=$lock;
            }
            return $callback();
        } finally { foreach (array_reverse($locks) as $lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }
    private static function target(array $base,string $field,string $value):array {
        $base[$field]=$value;
        if ($field==='sale_price') $base['sale_dates']='|';
        return $base;
    }
    private static function selling(array $base):string { return $base['sale_price']!==''?$base['sale_price']:$base['regular_price']; }
    private static function warning(string $before,string $after,string $regular):?array {
        if ($before===$after) return null;
        $before=$before===''?$regular:$before;$after=$after===''?$regular:$after;
        if (!Policy::integer($before)||!Policy::integer($after)||$before===$after) return null;
        $percent=self::rules()['warning_percent'];
        return abs((int)$after-(int)$before)*100>=(int)$before*$percent?compact('before','after','percent'):null;
    }
    private static function minor(string $value):?int {
        if (!preg_match('/^(\d{1,15})(?:\.(\d{1,2}))?$/D',$value,$parts)) return null;
        return (int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
    }
    private static function decimal(int $minor):string { return ($minor<0?'-':'').intdiv(abs($minor),100).'.'.str_pad((string)(abs($minor)%100),2,'0',STR_PAD_LEFT); }
    private static function percentage(int $amount,int $selling):?string {
        if ($selling<=0) return null;
        $value=abs($amount);$whole=intdiv($value,$selling);$remainder=$value%$selling;$digits='';
        for($i=0;$i<4;$i++) { $remainder*=10;$digits.=(string)intdiv($remainder,$selling);$remainder%=$selling; }
        $percent=(string)$whole.substr($digits,0,2);$percent=ltrim($percent,'0')?:'0';
        return ($amount<0?'-':'').$percent.'.'.substr($digits,2,2);
    }
    private static function netMinor(\WC_Product $product,int $gross):?int {
        if (!wc_prices_include_tax()||!wc_tax_enabled()||!$product->is_taxable()) return $gross;
        $rates=\WC_Tax::get_base_tax_rates($product->get_tax_class());
        if (!$rates) return $gross;
        if (count($rates)!==1) return null;
        $rate=reset($rates);
        if (($rate['compound']??'no')==='yes'||!preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/D',(string)($rate['rate']??''),$parts)) return null;
        // Price includes one store-base tax rate. Use integer quotient/remainder to
        // divide by (1 + tax rate) with half-up minor-unit rounding, without overflow.
        $scale=1000000;$tax=(int)$parts[1]*10000+(int)str_pad($parts[2]??'',4,'0');$divisor=$scale+$tax;
        return intdiv($gross,$divisor)*$scale+intdiv(($gross%$divisor)*$scale+intdiv($divisor,2),$divisor);
    }
    private static function margin(\WC_Product $p,array $base,array $target):?array {
        // A bundle's base price alone is not comparable to its component costs.
        if (Policy::supportsBundlePromotion($p)) return null;
        // WooCommerce's public COGS getter uses floats. Read its canonical decimal meta only
        // when enabled, no cost filters override it, and the operator confirms comparable net basis.
        if (!self::rules()['cost_basis_confirmed']||get_option('woocommerce_feature_cost_of_goods_sold_enabled')!=='yes'||has_filter('woocommerce_load_product_cogs_value')||has_filter('woocommerce_get_product_cogs_total_value')) return null;
        $cost=self::minor((string)get_post_meta($p->get_id(),'_cogs_total_value',true));
        if ($p->is_type('variation')) {
            $parent=self::minor((string)get_post_meta($p->get_parent_id(),'_cogs_total_value',true));
            if ($p->get_cogs_value_is_additive()) { if ($parent===null||$cost===null) return null;$cost+=$parent; }
            elseif ($cost===null) $cost=$parent;
        }
        if ($cost===null) return null;
        $before=self::minor(self::selling($base));$after=self::minor(self::selling($target));
        if ($before===null||$after===null) return null;
        $before=self::netMinor($p,$before);$after=self::netMinor($p,$after);
        if ($before===null||$after===null) return null;
        return ['cost'=>self::decimal($cost),'before'=>self::decimal($before-$cost),'after'=>self::decimal($after-$cost),'before_percent'=>self::percentage($before-$cost,$before),'after_percent'=>self::percentage($after-$cost,$after),'below_cost'=>$after<$cost];
    }
    private static function item(array $row,string $field,int $at,string $ignoreJob=''):array|\WP_Error {
        $id=(int)($row['product']['id']??0);$value=$row['price']??null;
        $remove=$field==='sale_price'&&!empty($row['remove_sale'])&&$value==='';
        if (!PriceAccess::product($id)||!($product=Writer::fresh($id))||(!$remove&&(!Policy::integer($value)||$value==='0'))) return self::failure('สินค้าไม่สามารถเข้าถึงได้หรือราคาไม่ถูกต้อง');
        $bundle=Policy::bundlePriceMode($product);
        if ((!$bundle&&!$product->is_type(['simple','variation']))||$bundle!==($row['product']['bundle']??$row['bundle']??null)) {
            return self::failure('ประเภทสินค้าหรือวิธีคิดราคาชุดเปลี่ยน กรุณาตรวจสอบรายการใหม่');
        }
        if (TemporarySales::openPlan($id)||Policy::schedule($product)['state']!=='none') return self::failure('พบแผนโปรเดิมที่ต้องตรวจสอบก่อน');
        global $wpdb;
        $pendingExternal=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('external_observations')." WHERE product_id=%d AND event_id IS NULL AND field IN ('regular_price','sale_price','sale_dates') LIMIT 1",$id));
        if ($wpdb->last_error||$pendingExternal) return self::failure('พบการแก้ราคาภายนอกหรือยังตรวจข้อมูลไม่ได้ กรุณาตรวจสอบรายการใหม่');
        $current=TemporarySales::snapshot($product);$revisions=self::revisions($id,$current);
        if (($row['base']??null)!==$current||($row['revisions']??null)!==$revisions) return self::failure('ข้อมูลราคาเปลี่ยนหลังจากตรวจสอบ กรุณาตรวจสอบใหม่');
        $base=$current;$projected=$revisions;$dependencies=[];$future=[];$partner=null;
        foreach (self::active($id) as $reservation) {
            if ($reservation['job_id']===$ignoreJob) continue;
            $previous=json_decode($reservation['payload'],true);
            if ((int)$reservation['effective_at']===$at) {
                $otherField=$reservation['field'];$otherJob=self::job($reservation['job_id']);
                if ($otherField===$field||$partner||!$otherJob||$otherJob['state']!=='scheduled'||$at<=time()||$previous['base'][$field]!==$previous['target'][$field]) return self::failure('พบรายการปรับราคาที่เวลาเดียวกัน กรุณาตรวจสอบ '.$reservation['job_id']);
                // The reviewer can explicitly replace the existing complementary item with a single atomic pair.
                $partner=['job_id'=>$reservation['job_id'],'id'=>$reservation['id'],'field'=>$otherField,'price'=>$previous['target'][$otherField],'base'=>$previous['base'],'revisions'=>$previous['revisions']];
                continue;
            }
            if ((int)$reservation['effective_at']>$at) { $future[]=$previous;continue; }
            if ($previous['base']!==$base||$previous['revisions']!==$projected) return self::failure('รายการตั้งเวลาก่อนหน้าต้องตรวจสอบ');
            $base=$previous['target'];$projected=$previous['after_revisions'];$dependencies[]=$reservation['id'];
        }
        $clone=clone $product;$clone->set_regular_price($base['regular_price']);$clone->set_sale_price($base['sale_price']);
        $target=self::target($base,$field,$value);
        if ($field==='regular_price'&&array_key_exists('linked_sale',$row)) {
            $sale=$row['linked_sale'];
            if (!Policy::integer($sale,true)||$sale==='0') return self::failure('ราคาโปรถาวรที่เชื่อมโยงไม่ถูกต้อง');
            $clone->set_sale_price($sale);$target['sale_price']=$sale;$target['sale_dates']='|';
        }
        if ($field==='sale_price'&&array_key_exists('linked_regular',$row)) {
            if (!Policy::integer($row['linked_regular'])||$row['linked_regular']==='0') return self::failure('ราคาปกติที่เชื่อมโยงไม่ถูกต้อง');
            $clone->set_regular_price($row['linked_regular']);$target['regular_price']=$row['linked_regular'];
        }
        if ($partner) {
            if ($partner['base']!==$base||$partner['revisions']!==$projected) return self::failure('รายการที่จะรวมต้องตรวจสอบราคาเดิมใหม่');
            if ($target[$partner['field']]!==$base[$partner['field']]&&$target[$partner['field']]!==$partner['price']) return self::failure('ราคาคู่ที่ระบุขัดแย้งกับรายการที่ตั้งไว้');
            $target[$partner['field']]=$partner['price'];
            if ($partner['field']==='sale_price') $clone->set_sale_price($partner['price']);else $clone->set_regular_price($partner['price']);
        }
        $valid=Policy::validate($clone,$field,$value,['price_change','expired_schedule'],$bundle!==null);
        if (is_wp_error($valid)) return $valid;
        if ($target===$base) return ['noop'=>true,'product_id'=>$id];
        $afterRevisions=$projected;
        foreach ($target as $key=>$targetValue) if ($targetValue!==$base[$key]) $afterRevisions[$key]=(string)((int)$projected[$key]+1);
        $futureBase=$target;$futureRevisions=$afterRevisions;
        foreach ($future as $later) {
            if ($later['base']!==$futureBase||$later['revisions']!==$futureRevisions) return self::failure('รายการนี้กระทบราคาเดิมที่ได้รับอนุมัติไว้ในอนาคต กรุณาตรวจสอบรายการตั้งเวลา');
            $futureBase=$later['target'];$futureRevisions=$later['after_revisions'];
        }
        $difference=$base[$field]===''||$value===''?null:(string)((int)$value-(int)$base[$field]);
        $warning=self::warning($base[$field],$value,$base['regular_price']);
        if (!$warning&&$field==='regular_price'&&$target['sale_price']!==$base['sale_price']) $warning=self::warning($base['sale_price'],$target['sale_price'],$base['regular_price']);
        if (!$warning&&$field==='sale_price'&&$target['regular_price']!==$base['regular_price']) $warning=self::warning($base['regular_price'],$target['regular_price'],$base['regular_price']);
        $margin=self::margin($product,$base,$target);
        if ($margin===null) {
            $missing=self::rules()['missing_cost'];
            if ($missing==='block') return self::failure('ไม่มีข้อมูลต้นทุนที่ใช้คำนวณได้ตามกฎของร้าน');
            if ($missing==='warning') $warning=($warning??[])+['missing_cost'=>true];
        }
        if (!empty($margin['below_cost'])) {
            if (self::rules()['below_cost']==='block') return self::failure('ราคาใหม่ต่ำกว่าต้นทุนตามกฎของร้าน');
            $warning=($warning??[])+['below_cost'=>true];
        }
        if ($bundle) {
            $row['bundle']=$bundle;
            $warning=($warning??[])+['bundle'=>$bundle];
        }
        if (!empty($row['warning'])) $warning=($warning??[])+['source'=>mb_substr((string)$row['warning'],0,500)];
        return ['product_id'=>$id,'name'=>$product->get_name(),'sku'=>$product->get_sku(),'field'=>$field,'base'=>$base,'current'=>$current,'current_revisions'=>$revisions,'revisions'=>$projected,'after_revisions'=>$afterRevisions,'target'=>$target,'dependencies'=>$dependencies,'same_time_partner'=>$partner,
            'difference'=>$difference,'selling_before'=>self::selling($base),'selling_after'=>self::selling($target),'warning'=>$warning,'margin'=>$margin,
            'source'=>array_intersect_key($row,array_flip(['page','line','col','sku','model','ai','origin','method','remap_reason','remove_sale','linked_sale','linked_regular','warning','duplicates','bundle']))];
    }
    public static function preview(array $draft,array $input):array|\WP_Error {
        if (!self::ready()||!PriceAccess::prepare()) return self::failure('ระบบจัดการราคายังไม่พร้อม','price_updates_unavailable',503);
        if ($draft['state']!=='review'||!in_array($draft['mode'],['regular','permanent'],true)) return self::failure('เปิดแบบร่างราคาปกติหรือราคาโปรถาวรก่อน');
        $execution=$input['execution']??'';
        if (!in_array($execution,['immediate','scheduled'],true)) return self::failure('เลือกเวลาใช้ราคาใหม่','invalid_mode',422);
        // Immediate uses zero as a stable review token; reservation uses server time on confirmation.
        $effective=$execution==='scheduled'?self::effectiveAt($input['datetime']??null,time()):0;
        if (is_wp_error($effective)) return $effective;
        $at=$effective?:time();$field=$draft['mode']==='regular'?'regular_price':'sale_price';$items=[];$excluded=[];$seen=[];
        foreach ($draft['rows'] as $index=>$row) {
            if ($row['state']!=='reviewed') { $excluded[]=['index'=>$index,'reason'=>($row['skip_reason']??null)??(($row['error']??'')?:$row['state'])];continue; }
            $item=self::item($row,$field,$at,$draft['replace_job']??'');
            if (is_wp_error($item)) {
                $data=(array)$item->get_error_data();
                $data['row_index']=$index;
                $sku=(string)($row['product']['sku']??$row['sku']??'');
                return new \WP_Error($item->get_error_code(),'แถว '.($index+1).($sku!==''?' · '.$sku:'').' : '.$item->get_error_message(),$data);
            }
            if (!empty($item['noop'])) { $excluded[]=['index'=>$index,'reason'=>'no_change'];continue; }
            if (!empty($draft['team'])) $item['source']+=array_intersect_key($row,array_flip(['reviewer','reviewedAt','last_editor']));
            if (isset($seen[$item['product_id']])) return self::failure('พบสินค้าซ้ำในรายการที่เลือก');
            $seen[$item['product_id']]=true;$items[]=$item;
        }
        if (!$items) return self::failure('ไม่มีรายการพร้อมปรับราคา','no_actionable',422);
        $name=Policy::changeReason($input['group_name']??'');$note=Policy::changeReason($input['business_note']??'');
        if (is_wp_error($name)||is_wp_error($note)||mb_strlen($name)>120) return self::failure('ชื่อชุดปรับราคาหรือหมายเหตุไม่ถูกต้อง','invalid_group',422);
        $snapshot=['draft_id'=>$draft['id'],'draft_revision'=>$draft['revision'],'name'=>$name?:$draft['name'],'filename'=>$draft['filename']??$draft['name'],'business_note'=>$note?:($draft['business_note']??''),'creator'=>$draft['actor'],'type'=>$draft['mode'],'execution'=>$execution,'effective_at'=>$effective,'timezone'=>'Asia/Bangkok','currency'=>get_woocommerce_currency(),'rules'=>self::rules(),'items'=>$items,'excluded'=>$excluded,'source_hash'=>!empty($draft['source_hashes'])?hash('sha256',self::json($draft['source_hashes'])):($draft['hash']??'')];
        $impact=['increase'=>0,'decrease'=>0,'same_amount'=>0,'sale_add_remove'=>0,'selling_unchanged'=>0,'warnings'=>0];
        foreach ($items as $item) {
            $delta=$item['difference'];
            $impact[$delta===null?'sale_add_remove':((int)$delta>0?'increase':((int)$delta<0?'decrease':'same_amount'))]++;
            if (empty($item['source']['bundle'])&&$item['selling_before']===$item['selling_after']) $impact['selling_unchanged']++;
            if ($item['warning']!==null) $impact['warnings']++;
        }
        $snapshot['impact']=$impact;
        if (!empty($draft['team'])) $snapshot['team']=true;
        if (isset($draft['source_job'])) $snapshot+=['source_job'=>$draft['source_job'],'action'=>$draft['action'],'reason'=>$draft['reason'],'source_version'=>$draft['source_version']];
        return $snapshot+['hash'=>hash('sha256',self::json($snapshot))];
    }
    public static function publicPreview(array $draft,array $input):array|\WP_Error {
        $snapshot=self::preview($draft,$input);
        if (is_wp_error($snapshot)) return $snapshot;
        $snapshot['accept_new']=self::controls()['accept_new'];
        if (!PriceAccess::manage()) {foreach ($snapshot['items'] as &$item) unset($item['margin']);unset($item);}
        return $snapshot;
    }
    private static function job(string $id):?array {
        global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('jobs').' WHERE id=%s',$id),ARRAY_A);
        if ($wpdb->last_error) throw new \RuntimeException('Cannot read price job');return $row?:null;
    }
    private static function rows(string $id):array {
        global $wpdb;$rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table('items').' WHERE job_id=%s ORDER BY product_id,field',$id),ARRAY_A);
        if ($wpdb->last_error||!is_array($rows)) throw new \RuntimeException('Cannot read price items');return $rows;
    }
    private static function sql(string $sql):void { global $wpdb; if ($wpdb->query($sql)===false) throw new \RuntimeException('price update transaction'); }
    private static function insert(string $table,array $data):void { global $wpdb; if ($wpdb->insert($table,$data)===false) throw new \RuntimeException('price update insert'); }
    private static function update(string $table,array $data,array $where):void { global $wpdb; if ($wpdb->update($table,$data,$where)===false) throw new \RuntimeException('price update update'); }
    private static function transaction(callable $callback):mixed {
        global $wpdb;$driver=new \mysqli_driver();$old=$driver->report_mode;$driver->report_mode=MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT;
        $connection=(string)$wpdb->get_var('SELECT CONNECTION_ID()');$started=false;
        try {
            self::sql('START TRANSACTION');$started=true;$result=$callback();
            if ((string)$wpdb->get_var('SELECT CONNECTION_ID()')!==$connection) throw new \RuntimeException('price update connection changed');
            self::sql('COMMIT');$started=false;return $result;
        } finally {
            try { if ($started&&(string)$wpdb->get_var('SELECT CONNECTION_ID()')===$connection) self::sql('ROLLBACK'); }
            finally { $driver->report_mode=$old; }
        }
    }
    public static function submit(array $draft,array $input):array|\WP_Error {
        if (($input['confirmed']??null)!==true||!is_string($input['hash']??null)) return self::failure('กรุณาตรวจสอบและยืนยันรายการ');
        return self::lock('reservation',static function()use($draft,$input){
            global $wpdb;$jobs=self::table('jobs');$items=self::table('items');
            $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM $jobs WHERE draft_id=%s AND draft_revision=%d",$draft['id'],$draft['revision']),ARRAY_A);
            if ($existing) return hash_equals($existing['snapshot_hash'],$input['hash'])?self::detail($existing['id']):self::failure('เวอร์ชันนี้ได้รับการยืนยันแล้ว');
            if (!self::controls()['accept_new']) return self::failure('ระบบพักรับรายการปรับราคาใหม่ชั่วคราว','price_submissions_paused',503);
            $ids=array_column(array_column(array_filter($draft['rows'],static fn($row)=>$row['state']==='reviewed'),'product'),'id');
            return self::productsLocked($ids,static function()use($draft,$input,$jobs,$items){
            $preview=self::preview($draft,$input);
            if (is_wp_error($preview)) return $preview;
            if (!hash_equals($preview['hash'],$input['hash'])) return self::failure('ผลตรวจสอบเปลี่ยนแปลง กรุณาตรวจสรุปใหม่');
            if ($preview['excluded']&&($input['exclude_ack']??null)!==true) return self::failure('กรุณารับทราบรายการที่จะไม่ถูกปรับ');
            $manage=PriceAccess::manage();$warnings=array_filter($preview['items'],static fn($item)=>$item['warning']!==null);
            if ($manage&&$warnings&&($input['warning_ack']??null)!==true) return self::failure('กรุณายืนยันข้อควรตรวจสอบ');
            if ($manage&&array_filter($preview['items'],static fn($item)=>$item['same_time_partner']!==null)&&($input['merge_ack']??null)!==true) return self::failure('กรุณายืนยันการรวมรายการที่ตั้งไว้เวลาเดียวกัน');
            $id=wp_generate_uuid4();$now=time();$at=$preview['effective_at']?:$now;$state=$manage?'scheduled':'pending_approval';
            self::transaction(static function()use($id,$draft,$preview,$manage,$state,$at,$now,$jobs,$items){
                if (isset($draft['replace_job'])) {
                    $old=self::job($draft['replace_job']);
                    if (!$old||$old['state']!=='scheduled'||(int)$old['version']!==$draft['source_version']) throw new \RuntimeException('รายการเดิมเริ่มดำเนินการแล้ว');
                    self::update($jobs,['state'=>'superseded','version'=>(int)$old['version']+1,'reason'=>$draft['reason'],'updated_at'=>$now],['id'=>$old['id']]);
                    self::update($items,['reserved'=>null,'state'=>'cancelled'],['job_id'=>$old['id'],'state'=>'pending']);
                    self::audit($old['id'],'superseded',['new_job'=>$id,'reason'=>$draft['reason']]);
                }
                if ($manage) self::replacePartners($preview['items'],$id);
                self::insert($jobs,['id'=>$id,'draft_id'=>$draft['id'],'draft_revision'=>$draft['revision'],'creator'=>$draft['actor'],'approver'=>$manage?get_current_user_id():null,'state'=>$state,'effective_at'=>$at,'version'=>1,'snapshot_hash'=>$preview['hash'],'snapshot'=>self::json($preview),'approved_at'=>$manage?$now:null,'created_at'=>$now,'updated_at'=>$now]);
                foreach ($preview['items'] as $item) self::insert($items,['id'=>wp_generate_uuid4(),'job_id'=>$id,'product_id'=>$item['product_id'],'field'=>$item['field'],'effective_at'=>$at,'reserved'=>$manage?1:null,'state'=>'pending','payload'=>self::json($item)]);
                self::audit($id,$manage?'confirmed':'submitted',['hash'=>$preview['hash'],'effective_at'=>$at,'excluded'=>count($preview['excluded']),'warnings_acknowledged'=>$manage]);
            });
            if ($manage) self::enqueue($id,$at);
            return self::detail($id);
            });
        });
    }
    private static function replacePartners(array $items,string $newJob):void {
        global $wpdb;$table=self::table('items');$jobs=self::table('jobs');
        foreach($items as $item) {
            $partner=$item['same_time_partner']??null;if (!$partner) continue;
            $old=self::job($partner['job_id']);
            if (!$old||$old['state']!=='scheduled'||$wpdb->update($table,['state'=>'superseded','reserved'=>null,'result'=>self::json(['replacement_job'=>$newJob])],['id'=>$partner['id'],'job_id'=>$old['id'],'state'=>'pending','reserved'=>1])!==1) throw new \RuntimeException('รายการที่รวมถูกเปลี่ยน กรุณาตรวจสอบใหม่');
            $remaining=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE job_id=%s AND state<>'superseded'",$old['id']));
            self::update($jobs,['state'=>(int)$remaining===0?'superseded':'scheduled','version'=>(int)$old['version']+1,'updated_at'=>time()],['id'=>$old['id']]);
            self::audit($old['id'],'item_superseded',['operation_id'=>$partner['id'],'replacement_job'=>$newJob]);
        }
    }
    public static function replay(string $draft,int $revision,mixed $hash):array|\WP_Error|null {
        if (!self::ready()||!is_string($hash)) return null;
        global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('jobs').' WHERE draft_id=%s AND draft_revision=%d',$draft,$revision),ARRAY_A);
        if (!$row) return null;
        if (!self::visible($row)||!hash_equals($row['snapshot_hash'],$hash)) return self::failure('รหัสรายการนี้ถูกใช้กับข้อมูลอื่น');
        return self::detail($row['id']);
    }
    /** New review and authorization for compensate/retry/reschedule; the previous record remains intact. */
    public static function replacement(string $id,array $input,string $action,bool $confirm):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ดำเนินการ','forbidden',403);
        $job=self::job($id);$reason=Policy::changeReason($input['reason']??'');$operation=$input['operation_id']??null;
        if ($confirm&&is_string($operation)&&wp_is_uuid($operation,4)) {
            $replay=self::replay($operation,1,$input['hash']??null);
            if ($replay!==null) return $replay;
        }
        if (!$job||!self::visible($job)||!is_string($operation)||!wp_is_uuid($operation,4)||is_wp_error($reason)||$reason===''||($input['version']??null)!==(int)$job['version']) return self::failure('กรุณาตรวจสอบรายการและระบุเหตุผล');
        $allowed=match($action){'reschedule','amend'=>['scheduled'],'rollback'=>['completed','partial_success','sync_pending','sync_failed','needs_review'],'retry'=>['partial_success','failed','needs_review'],default=>[]};
        if (!in_array($job['state'],$allowed,true)) return self::failure('สถานะรายการไม่อนุญาตให้ดำเนินการนี้');
        $snapshot=json_decode($job['snapshot'],true);$selected=$input['items']??null;
        if (!is_array($selected)||!array_is_list($selected)||!$selected||count($selected)>500||count(array_filter($selected,'is_string'))!==count($selected)) return self::failure('เลือกรายการสินค้าที่ต้องการ');
        $draft=['id'=>$operation,'revision'=>1,'name'=>$snapshot['name'],'filename'=>$snapshot['filename']??$snapshot['name'],'business_note'=>$snapshot['business_note']??'','mode'=>$snapshot['type'],'actor'=>get_current_user_id(),'state'=>'review','rows'=>[],
            'source_job'=>$id,'source_version'=>(int)$job['version'],'action'=>$action,'reason'=>$reason,'hash'=>$snapshot['source_hash']];
        if (in_array($action,['reschedule','amend'],true)) $draft['replace_job']=$id;
        $changes=$input['changes']??[];
        if ($action==='amend'&&(!is_array($changes)||count($changes)>500)) return self::failure('ข้อมูลราคาที่แก้ไขไม่ถูกต้อง');
        $omitted=[];$originalRows=self::rows($id);
        foreach ($originalRows as $row) {
            if (!in_array($row['id'],$selected,true)) {if ($action==='amend'&&$row['state']==='pending')$omitted[]=['state'=>'skip','skip_reason'=>'excluded_by_revision'];continue;}
            if ($action==='rollback'&&$row['state']!=='applied'||$action==='retry'&&!in_array($row['state'],['blocked','failed','pending'],true)||in_array($action,['reschedule','amend'],true)&&$row['state']!=='pending') return self::failure('มีรายการที่ไม่มีสิทธิ์ดำเนินการ');
            $item=json_decode($row['payload'],true);$productId=(int)$row['product_id'];$field=$row['field'];
            if (!PriceAccess::product($productId)||!($p=Writer::fresh($productId))) return self::failure('สินค้าไม่มีอยู่หรือไม่สามารถเข้าถึงได้');
            if (!ExternalChanges::drain([$productId])) return self::failure('กำลังตรวจการเปลี่ยนราคาภายนอก');
            $p=Writer::fresh($productId);if (!$p) return self::failure('สินค้าไม่มีอยู่หรือไม่สามารถเข้าถึงได้');
            $base=TemporarySales::snapshot($p);$revs=self::revisions($productId,$base);
            if ($action==='rollback'&&($base!==$item['target']||$revs!==$item['after_revisions'])) return self::failure('พบราคาที่ถูกแก้ไขภายหลัง กรุณาตรวจสอบก่อนย้อนราคา');
            $target=$action==='rollback'?$item['base']:$item['target'];
            if ($action==='amend') {
                $changed=$changes[$row['id']]??null;
                if (!is_array($changed)||!is_string($changed['price']??null)||!is_bool($changed['remove_sale']??false)) return self::failure('ระบุราคาใหม่ของสินค้าที่เลือกทุกแถว');
                $remove=$field==='sale_price'&&($changed['remove_sale']??false);
                if (!$remove&&(!Policy::integer($changed['price'])||$changed['price']==='0')) return self::failure('ระบุราคาจำนวนเต็มมากกว่า 0 บาท');
                $target[$field]=$remove?'':$changed['price'];
                $other=$field==='regular_price'?'sale_price':'regular_price';
                if ($item['base'][$other]!==$item['target'][$other]&&isset($changed['linked_price'])) {
                    $linkedRemove=$other==='sale_price'&&($changed['remove_linked_sale']??false)===true;
                    if (!$linkedRemove&&(!Policy::integer($changed['linked_price'])||$changed['linked_price']==='0')) return self::failure('ราคาที่เชื่อมโยงต้องเป็นจำนวนเต็มมากกว่า 0 บาท');
                    $target[$other]=$linkedRemove?'':$changed['linked_price'];
                }
            }
            $prepared=['state'=>'reviewed','product'=>['id'=>$productId],'price'=>$target[$field],'base'=>$base,'revisions'=>$revs]+$item['source'];
            if ($field==='sale_price') $prepared['remove_sale']=$target[$field]==='';
            if ($field==='regular_price'&&$item['base']['sale_price']!==$item['target']['sale_price']) $prepared['linked_sale']=$target['sale_price'];
            if ($field==='sale_price'&&$item['base']['regular_price']!==$item['target']['regular_price']) $prepared['linked_regular']=$target['regular_price'];
            $draft['rows'][]=$prepared;
        }
        if (count($draft['rows'])!==count(array_unique($selected))||($action==='reschedule'&&count($draft['rows'])!==count(array_filter($originalRows,static fn($row)=>$row['state']==='pending')))) return self::failure('ไม่พบรายการที่เลือกครบถ้วน');
        $draft['rows']=array_merge($draft['rows'],$omitted);
        if (in_array($action,['reschedule','amend'],true)&&($input['execution']??'')!=='scheduled') return self::failure('กรุณาระบุวันเวลาใหม่');
        if ($confirm) return self::submit($draft,$input);
        return self::preview($draft,$input);
    }
    public static function decide(string $id,array $input,string $decision):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์อนุมัติรายการ','forbidden',403);
        return self::lock('reservation',static fn()=>self::lock($id,static function()use($id,$input,$decision){
            $job=self::job($id);
            if ($job&&self::visible($job)&&(int)$job['approver']===get_current_user_id()&&is_int($input['version']??null)&&$input['version']+1===(int)$job['version']) {
                if ($decision==='approve'&&$job['approved_at']&&($input['hash']??null)===$job['snapshot_hash']&&($input['confirmed']??null)===true) return self::detail($id);
                if ($job['state']===$decision&&($input['reason']??null)===$job['reason']) return self::detail($id);
            }
            if (!$job||!self::visible($job)||$job['state']!=='pending_approval'||($input['version']??null)!==(int)$job['version']) return self::failure('รายการเปลี่ยนแล้ว กรุณาตรวจสอบใหม่');
            $snapshot=json_decode($job['snapshot'],true);$rows=self::rows($id);
            if ($decision!=='approve') {
                $reason=Policy::changeReason($input['reason']??'');
                if (is_wp_error($reason)||$reason==='') return self::failure('กรุณาระบุเหตุผล');
                self::transaction(static function()use($job,$id,$decision,$reason){
                    self::update(self::table('jobs'),['state'=>$decision,'reason'=>$reason,'approver'=>get_current_user_id(),'version'=>(int)$job['version']+1,'updated_at'=>time()],['id'=>$id]);self::audit($id,$decision,['reason'=>$reason]);
                });
                return self::detail($id);
            }
            if (!self::controls()['accept_new']) return self::failure('ระบบพักรับรายการปรับราคาใหม่ชั่วคราว','price_submissions_paused',503);
            if (($input['confirmed']??null)!==true||($input['hash']??null)!==$snapshot['hash']||($snapshot['rules']??null)!==self::rules()||$snapshot['currency']!==get_woocommerce_currency()) return self::failure('ผลตรวจสอบเปลี่ยน กรุณาตรวจสอบใหม่');
            if (array_filter($snapshot['items'],static fn($item)=>$item['warning']!==null)&&($input['warning_ack']??null)!==true) return self::failure('กรุณายืนยันข้อควรตรวจสอบ');
            if (array_filter($snapshot['items'],static fn($item)=>($item['same_time_partner']??null)!==null)&&($input['merge_ack']??null)!==true) return self::failure('กรุณายืนยันการรวมรายการที่ตั้งไว้เวลาเดียวกัน');
            if ($snapshot['excluded']&&($input['exclude_ack']??null)!==true) return self::failure('กรุณารับทราบรายการที่ไม่รวม');
            $at=$snapshot['effective_at']?:time();
            if ($snapshot['effective_at']&&$at<time()+self::rules()['lead_seconds']) return self::failure('เวลาได้รับอนุมัติไม่ทัน กรุณากำหนดเวลาใหม่');
            return self::productsLocked(array_column($rows,'product_id'),static function()use($id,$job,$snapshot,$rows,$at){
                foreach ($snapshot['items'] as $old) {
                    $row=['product'=>['id'=>$old['product_id']],'price'=>$old['target'][$old['field']],'base'=>$old['current'],'revisions'=>$old['current_revisions']]+$old['source'];
                    $new=self::item($row,$old['field'],$at);
                    if (is_wp_error($new)||$new!==$old) return self::failure('ข้อมูลราคาเปลี่ยนแปลงหลังจากส่งอนุมัติ กรุณาส่งกลับแก้ไข');
                }
                self::transaction(static function()use($id,$job,$at,$snapshot){
                    self::replacePartners($snapshot['items'],$id);
                    self::update(self::table('jobs'),['state'=>'scheduled','approver'=>get_current_user_id(),'approved_at'=>time(),'effective_at'=>$at,'version'=>(int)$job['version']+1,'updated_at'=>time()],['id'=>$id]);
                    self::update(self::table('items'),['reserved'=>1,'effective_at'=>$at],['job_id'=>$id,'state'=>'pending']);
                    self::audit($id,'approved',['hash'=>$job['snapshot_hash'],'effective_at'=>$at,'warnings_acknowledged'=>true]);
                });self::enqueue($id,$at);return self::detail($id);
            });
        }));
    }
    private static function visible(array $job,?array $productIds=null):bool {
        if (!PriceAccess::prepare()||(!PriceAccess::manage()&&(int)$job['creator']!==get_current_user_id())) return false;
        if ($productIds===null) {
            global $wpdb;
            $productIds=$wpdb->get_col($wpdb->prepare('SELECT product_id FROM '.self::table('items').' WHERE job_id=%s',$job['id']));
            if ($wpdb->last_error||!is_array($productIds)) throw new \RuntimeException('Cannot read price item scope');
            _prime_post_caches(array_map('intval',$productIds),false,false);
        }
        foreach ($productIds as $productId) {
            $id=(int)$productId;
            if (!get_post($id)&&((int)$job['creator']===get_current_user_id()||(PriceAccess::manage()&&current_user_can('edit_others_products')))) continue;
            if (!PriceAccess::product($id)) return false;
        }
        return true;
    }
    private static function sync(array $rows):array {
        $ids=array_column(array_filter($rows,static fn($r)=>$r['state']==='applied'),'id');
        if (!$ids) return ['state'=>'not_required','counts'=>[],'jobs'=>[]];
        if (!CacheSchema::ready()) return ['state'=>CachePurge::settings()['capture_enabled']?'unavailable':'not_required','counts'=>[],'jobs'=>[]];
        global $wpdb;$marks=implode(',',array_fill(0,count($ids),'%s'));
        $outbox=$wpdb->get_results($wpdb->prepare('SELECT id,operation_id,status,mode,updated_at FROM '.CacheSchema::table('outbox')." WHERE operation_id IN ($marks)",...$ids),ARRAY_A);
        if ($wpdb->last_error) return ['state'=>'unavailable','counts'=>[],'jobs'=>[]];
        $counts=array_count_values(array_column($outbox,'status'));
        $state=!$outbox?'not_required':(!empty($counts['needs_attention'])?'failed':(!empty($counts['simulated'])||!empty($counts['closed'])?'unverified':(count($outbox)===(int)($counts['accepted']??0)?'accepted':'pending')));
        return ['state'=>$state,'counts'=>$counts,'jobs'=>$outbox];
    }
    public static function detail(string $id):array|\WP_Error {
        if (!self::ready()||!($job=self::job($id))||!self::visible($job)) return self::failure('ไม่พบรายการที่เข้าถึงได้','not_found',404);
        $snapshot=json_decode($job['snapshot'],true);$items=[];
        foreach (self::rows($id) as $row) {
            $result=json_decode($row['result']??'null',true);
            if ($row['state']==='applied'&&$result===null) {
                global $wpdb;$canonical=$wpdb->get_var($wpdb->prepare('SELECT canonical_result_json FROM '.Schema::table('operation_items').' WHERE operation_id=%s',$row['id']));
                $result=json_decode((string)$canonical,true);
            }
            $items[]=json_decode($row['payload'],true)+['operation_id'=>$row['id'],'state'=>$row['state'],'result'=>$result,'committed_at'=>$row['committed_at']];
        }
        unset($job['snapshot']);$job['snapshot']=$snapshot;$job['items']=$items;$job['can_manage']=PriceAccess::manage();$job['accept_new']=self::controls()['accept_new'];
        $job['approval_expired']=$job['state']==='pending_approval'&&$snapshot['execution']==='scheduled'&&(int)$snapshot['effective_at']<time()+self::rules()['lead_seconds'];
        $creator=get_userdata((int)$job['creator']);$approver=$job['approver']?get_userdata((int)$job['approver']):false;
        $job['creator_name']=$creator?$creator->display_name:'—';
        $job['approver_name']=$approver?$approver->display_name:null;
        if (!$job['can_manage']) {
            foreach ($job['snapshot']['items'] as &$item) unset($item['margin']);unset($item);
            foreach ($job['items'] as &$item) unset($item['margin']);unset($item);
        }
        $job['counts']=array_count_values(array_column($items,'state'));
        $job['sync']=self::sync(self::rows($id));$perItem=[];
        foreach ($job['sync']['jobs'] as $syncJob) $perItem[$syncJob['operation_id']][]=$syncJob['status'];
        foreach ($job['items'] as &$item) if ($item['state']==='applied') {
            $statuses=$perItem[$item['operation_id']]??[];
            $item['sync_state']=!$statuses?($job['sync']['state']==='unavailable'?'unavailable':'not_required'):(in_array('needs_attention',$statuses,true)?'failed':(array_diff($statuses,['accepted','simulated','closed'])?'pending':(array_diff($statuses,['accepted'])?'unverified':'accepted')));
        }
        unset($item);if (!PriceAccess::manage()) unset($job['sync']['jobs']);
        $metrics=['projected_increased'=>0,'projected_decreased'=>0,'projected_unchanged'=>0,'projected_difference'=>0,'executed_difference'=>0,'latest_commit_lag'=>null];
        foreach ($items as $item) {
            $difference=$item['difference'];
            if ($difference!==null) {
                $delta=(int)$difference;$metrics[$delta>0?'projected_increased':($delta<0?'projected_decreased':'projected_unchanged')]++;$metrics['projected_difference']+=$delta;
                if ($item['state']==='applied') $metrics['executed_difference']+=$delta;
            }
            if ($item['committed_at']) $metrics['latest_commit_lag']=max((int)$metrics['latest_commit_lag'],(int)$item['committed_at']-(int)$job['effective_at']);
        }
        foreach (['projected_difference','executed_difference'] as $key) $metrics[$key]=(string)$metrics[$key];
        $job['metrics']=$metrics;
        if (PriceAccess::manage()) {
            global $wpdb;
            $audit=$wpdb->get_results($wpdb->prepare('SELECT actor,action,payload,created_at FROM '.self::table('audit').' WHERE job_id=%s ORDER BY id',$id),ARRAY_A);
            $job['audit']=self::auditDisplay(is_array($audit)?$audit:[]);
            $job['downstream']=self::downstream($id);
        }
        return $job;
    }
    public static function report(string $id):array|\WP_Error {
        $job=self::detail($id);if (is_wp_error($job)) return $job;
        $stream=fopen('php://temp','w+');
        $safe=static fn($value)=>preg_match('/^[\x00-\x20]*[=+@-]/u',(string)$value)?"'".$value:(string)$value;
        $columns=['job_id','sku','name','type','approved_baseline','target','projected_difference','actual_previous','executed_difference','state','scheduled_at_utc','committed_at_utc','selling_before','selling_after','sync_state'];
        if ($job['can_manage']) array_push($columns,'comparable_cost','margin_before','margin_after','margin_before_percent','margin_after_percent');
        array_push($columns,'excluded_row','exclusion_reason');
        fputcsv($stream,$columns,',','"','');
        foreach ($job['items'] as $item) {
            $applied=$item['state']==='applied';$values=[$id,$safe($item['sku']),$safe($item['name']),$item['field'],$item['base'][$item['field']],$item['target'][$item['field']],$item['difference'],$applied?$item['base'][$item['field']]:'',$applied?$item['difference']:'',$item['state'],gmdate('c',(int)$job['effective_at']),$item['committed_at']?gmdate('c',(int)$item['committed_at']):'',$item['selling_before'],$item['selling_after'],$item['sync_state']??'not_required'];
            if ($job['can_manage']) foreach (['cost','before','after','before_percent','after_percent'] as $field) $values[]=$item['margin'][$field]??'';
            array_push($values,'','');
            fputcsv($stream,$values,',','"','');
        }
        foreach ($job['snapshot']['excluded'] as $excluded) {
            $values=array_fill_keys($columns,'');
            $values['job_id']=$id;
            $values['state']='excluded';
            $values['excluded_row']=$excluded['index']+1;
            $values['exclusion_reason']=$safe($excluded['reason']);
            fputcsv($stream,array_values($values),',','"','');
        }
        rewind($stream);$csv=stream_get_contents($stream);fclose($stream);return ['csv'=>"\xEF\xBB\xBF".$csv,'filename'=>'price-job-'.$id.'.csv'];
    }
    public static function timeline(int $id):array|\WP_Error {
        if (!PriceAccess::product($id)||!($product=Writer::fresh($id))) return self::failure('ไม่พบสินค้าที่เข้าถึงได้','not_found',404);
        global $wpdb;$future=[];
        foreach (self::active($id) as $row) {
            $item=json_decode($row['payload'],true);$job=self::job($row['job_id']);
            if (!$job||!self::visible($job)) continue;
            $future[]=['job_id'=>$row['job_id'],'effective_at'=>$row['effective_at'],'field'=>$row['field'],'baseline'=>$item['base'],'target'=>$item['target'],'selling_after'=>$item['selling_after']];
        }
        $fields=PriceAccess::manage()?'id,field,old_value,new_value,created_at,source,user_id,operation_id':'id,field,old_value,new_value,created_at';
        $events=$wpdb->get_results($wpdb->prepare('SELECT '.$fields.' FROM '.Schema::table('events')." WHERE product_id=%d AND field IN ('regular_price','sale_price','sale_dates') ORDER BY id DESC LIMIT 50",$id),ARRAY_A);
        return ['current'=>TemporarySales::snapshot($product),'future'=>$future,'events'=>$events];
    }
    public static function sourcePage(string $id,int $page):array|\WP_Error {
        $job=self::job($id);
        if (!$job||!self::visible($job)||((int)$job['creator']!==get_current_user_id()&&!current_user_can('edit_others_products'))) return self::failure('ไม่พบเอกสารที่เข้าถึงได้','not_found',404);
        $snapshot=json_decode($job['snapshot'],true);$visited=[];
        while (!empty($snapshot['source_job'])) {
            if (isset($visited[$job['id']])) return self::failure('ไม่พบเอกสารต้นฉบับ','not_found',404);
            $visited[$job['id']]=true;$job=self::job($snapshot['source_job']);
            if (!$job||!self::visible($job)) return self::failure('ไม่พบเอกสารต้นฉบับ','not_found',404);
            $snapshot=json_decode($job['snapshot'],true);
        }
        if (!in_array($page,array_map(static fn($item)=>(int)($item['source']['page']??-1),$snapshot['items']),true)) return self::failure('ไม่พบหน้าที่เกี่ยวข้อง','not_found',404);
        try {return AIImport::approvedSource($job['draft_id'],$page);} catch (\RuntimeException) {return self::failure('เอกสารต้นฉบับหมดอายุแล้ว ยังสามารถดูข้อมูลอ้างอิงในรายการได้','source_expired',410);}
    }
    public static function prune():void {
        if (!self::ready()) return;
        self::lock('reservation',static function(){
            global $wpdb;$jobs=self::table('jobs');$items=self::table('items');$audit=self::table('audit');$notices=self::table('notifications');$cutoff=time()-90*DAY_IN_SECONDS;
            $ids=$wpdb->get_col($wpdb->prepare("SELECT candidate.id FROM $jobs candidate WHERE candidate.state IN ('completed','cancelled','superseded','rejected','changes_requested') AND candidate.updated_at<%d AND NOT EXISTS (SELECT 1 FROM $jobs linked WHERE linked.state IN ('scheduled','processing','pending_approval','sync_pending','needs_review') AND JSON_UNQUOTE(JSON_EXTRACT(linked.snapshot,'$.source_job'))=candidate.id) ORDER BY candidate.updated_at LIMIT 25",$cutoff));
            self::transaction(static function()use($wpdb,$ids,$jobs,$items,$audit,$notices,$cutoff){
                foreach ($ids as $id) foreach ([$notices,$audit,$items,$jobs] as $table) self::sql($wpdb->prepare("DELETE FROM $table WHERE ".($table===$jobs?'id':'job_id').'=%s',$id));
                self::sql($wpdb->prepare("DELETE FROM $audit WHERE job_id='' AND created_at<%d LIMIT 100",$cutoff));
            });
        });
    }
    public static function retrySync(string $id):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ดำเนินการ','forbidden',403);
        $job=self::job($id);if (!$job||!self::visible($job)) return self::failure('ไม่พบรายการที่เข้าถึงได้','not_found',404);
        $sync=self::sync(self::rows($id));$retried=[];$errors=[];
        foreach ($sync['jobs'] as $row) {
            if (!in_array($row['status'],['needs_attention','retry_wait'],true)) continue;
            $result=CachePurge::retry((int)$row['id']);
            if (is_wp_error($result)) $errors[]=$result->get_error_message();else $retried[]=$row['id'];
        }
        self::audit($id,'sync_retry',['retried'=>count($retried),'errors'=>count($errors)]);
        if ($retried&&in_array($job['state'],['completed','sync_pending','sync_failed'],true)) {
            self::update(self::table('jobs'),['state'=>'sync_pending','updated_at'=>time()],['id'=>$id]);self::enqueue($id,time()+15);
        }
        return ['retried'=>$retried,'errors'=>$errors,'job'=>self::detail($id)];
    }
    public static function reconcile(string $id,array $input):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ตรวจผลคำสั่ง','forbidden',403);
        $reason=Policy::changeReason($input['reason']??'');
        if (($input['confirmed']??null)!==true||is_wp_error($reason)||$reason==='') return self::failure('ยืนยันการตรวจผลพร้อมเหตุผล');
        return self::lock('reservation',static fn()=>self::lock($id,static function()use($id,$input,$reason){
            global $wpdb;$job=self::job($id);$items=self::table('items');
            if (!$job||!self::visible($job)||$job['state']!=='needs_review'||($input['version']??null)!==(int)$job['version']||!Schema::ready()) return self::failure('รายการเปลี่ยนแล้วหรือยังตรวจสอบไม่ได้');
            foreach (self::rows($id) as $row) {
                if ($row['state']!=='unknown') continue;
                $op=$row['id'];$productId=(int)$row['product_id'];$operationLock='sdd:'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix.':operation:'.$op),0,58);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$operationLock))!==1) continue;
                try {
                    self::productsLocked([$productId],static function()use($wpdb,$id,$row,$op,$items,$productId,$reason){
                        $operationTable=Schema::table('operations');$operationItems=Schema::table('operation_items');
                        $operation=$wpdb->get_row($wpdb->prepare("SELECT * FROM $operationTable WHERE operation_id=%s",$op),ARRAY_A);
                        $receipt=$wpdb->get_row($wpdb->prepare("SELECT * FROM $operationItems WHERE operation_id=%s AND product_id=%d",$op,$productId),ARRAY_A);
                        if (!empty($receipt['canonical_result_json'])) {
                            $result=json_decode($receipt['canonical_result_json'],true);$state=($receipt['status']==='succeeded'&&!empty($result['ok']))?'applied':'blocked';
                            self::transaction(static function()use($id,$items,$op,$result,$state,$reason){
                                self::update($items,['state'=>$state,'result'=>self::json($result),'committed_at'=>$state==='applied'?strtotime($result['changed_at']):null],['id'=>$op,'state'=>'unknown']);self::audit($id,'reconciled_receipt',['operation_id'=>$op,'state'=>$state,'reason'=>$reason]);
                            });return;
                        }
                        // Fence the old UUID only if the canonical price/revisions are still the
                        // approved baseline and there are no events or external observations.
                        $payload=json_decode($row['payload'],true);$product=Writer::fresh($productId);
                        if (!$product||TemporarySales::snapshot($product)!==$payload['base']||self::revisions($productId,$payload['base'])!==$payload['revisions']) return;
                        $pending=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('external_observations').' WHERE product_id=%d AND event_id IS NULL LIMIT 1',$productId));
                        $event=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('events').' WHERE operation_id=%s LIMIT 1',$op));
                        if ($pending||$event||$wpdb->last_error) return;
                        $result=['code'=>'abandoned_uncommitted','message'=>'ยืนยันว่าราคาเดิมยังไม่เปลี่ยน สามารถตรวจสอบรายการใหม่ได้','data'=>['status'=>409]];
                        if (!$operation) {
                            $closed=Writer::abandonInline($productId,$op,['confirmed'=>true]);if(is_wp_error($closed))return;
                        } elseif (!$receipt||$operation['kind']!=='price_update'||$operation['status']!=='running'||$receipt['status']!=='processing') return;
                        self::transaction(static function()use($operation,$receipt,$operationTable,$operationItems,$id,$items,$op,$result,$reason){
                            if ($operation) {
                                self::update($operationTable,['status'=>'completed_with_errors','updated_at'=>gmdate('Y-m-d H:i:s')],['operation_id'=>$op,'status'=>'running']);
                                self::update($operationItems,['status'=>'failed','canonical_result_json'=>self::json($result),'error_code'=>'abandoned_uncommitted','updated_at'=>gmdate('Y-m-d H:i:s')],['item_id'=>$receipt['item_id'],'status'=>'processing']);
                            }
                            self::update($items,['state'=>'blocked','result'=>self::json($result)],['id'=>$op,'state'=>'unknown']);self::audit($id,'reconciled_uncommitted',['operation_id'=>$op,'reason'=>$reason]);
                        });
                    });
                } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$operationLock));}
            }
            if (!array_filter(self::rows($id),static fn($row)=>$row['state']==='pending')) self::finalize($job);
            return self::detail($id);
        }));
    }
    private static function downstream(string $id):array {
        $queue=self::rows($id);$seen=[];$jobs=[];
        while ($queue) {
            $previous=array_shift($queue);
            foreach (self::active((int)$previous['product_id']) as $later) {
                if (isset($seen[$later['id']])) continue;
                $data=json_decode($later['payload'],true);
                if (!in_array($previous['id'],$data['dependencies'],true)) continue;
                $seen[$later['id']]=true;$jobs[$later['job_id']]=true;
                foreach(self::rows($later['job_id']) as $item) $queue[]=$item;
            }
        }
        unset($jobs[$id]);return array_keys($jobs);
    }
    private static function enqueue(string $id,int $at):void {
        if (function_exists('as_get_scheduled_actions')&&as_get_scheduled_actions(['hook'=>self::HOOK,'group'=>'sdd-price','args'=>[$id],'status'=>'pending','date'=>max(time(),$at),'date_compare'=>'<=','per_page'=>1],'ids')) return;
        if (function_exists('as_schedule_single_action')&&as_schedule_single_action(max(time(),$at),self::HOOK,[$id],'sdd-price',false)) return;
        if (!wp_next_scheduled(self::HOOK,[$id])) wp_schedule_single_event(max(time(),$at),self::HOOK,[$id]);
    }
    public static function scan():void {
        if (!self::ready()) return;
        global $wpdb;$jobs=self::table('jobs');$now=time();update_option('sdd_price_scan_at',$now,false);
        $executing=self::controls()['execute'];$states=$executing?"('scheduled','processing','sync_pending')":"('sync_pending')";
        $ids=$wpdb->get_col($wpdb->prepare("SELECT id FROM $jobs WHERE state IN $states AND effective_at<=%d ORDER BY effective_at LIMIT 50",$now));
        foreach ($ids as $id) self::enqueue($id,time());
        if (!$executing) {
            $late=$wpdb->get_col($wpdb->prepare("SELECT id FROM $jobs WHERE state IN ('scheduled','processing') AND effective_at<%d LIMIT 20",$now-self::rules()['grace_seconds']));
            foreach ($late as $id) self::lock('reservation',static fn()=>self::lock($id,static function()use($id,$jobs){
                $job=self::job($id);if (!$job||!in_array($job['state'],['scheduled','processing'],true)||self::controls()['execute']) return;
                self::transaction(static function()use($id,$jobs){self::update($jobs,['state'=>'needs_review','reason'=>'ระบบพักงานจนเลยช่วงเวลาที่อนุญาต','updated_at'=>time()],['id'=>$id]);self::update(self::table('items'),['reserved'=>null],['job_id'=>$id,'state'=>'pending']);self::audit($id,'needs_review',['stage'=>'paused_late']);});
            }));
        }
        $future=$wpdb->get_col($wpdb->prepare("SELECT id FROM $jobs WHERE state='scheduled' AND effective_at>%d AND effective_at<=%d ORDER BY effective_at LIMIT 10",$now,$now+3600));
        foreach ($future as $id) self::preflight($id);
        $expired=$wpdb->get_col($wpdb->prepare("SELECT id FROM $jobs WHERE state='pending_approval' AND effective_at<=%d AND JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.execution'))='scheduled' LIMIT 20",$now));
        foreach ($expired as $id) self::lock($id,static function()use($id,$jobs){
            $job=self::job($id);if ($job&&$job['state']==='pending_approval') self::transaction(static function()use($id,$jobs){self::update($jobs,['state'=>'needs_review','reason'=>'กำหนดเวลาผ่านไปก่อนอนุมัติ','updated_at'=>time()],['id'=>$id]);self::audit($id,'needs_review');});
        });
        self::deliverNotifications();
    }
    public static function preflight(string $id):void {
        self::lock('reservation',static fn()=>self::lock($id,static function()use($id){
            $job=self::job($id);if (!$job||$job['state']!=='scheduled') return;
            $snapshot=json_decode($job['snapshot'],true);$actor=get_current_user_id();wp_set_current_user((int)$job['approver']);
            try {
                $valid=PriceAccess::manage()&&($snapshot['rules']??null)===self::rules()&&$snapshot['currency']===get_woocommerce_currency();
                foreach (self::rows($id) as $row) {
                    if (!Writer::holdsLock(self::lockName('reservation'))||!Writer::holdsLock(self::lockName($id))) return;
                    if ($row['state']!=='pending') continue;
                    if (!$valid) break;
                    $productId=(int)$row['product_id'];
                    if (!PriceAccess::product($productId)||TemporarySales::openPlan($productId)||!($p=Writer::fresh($productId))) {$valid=false;break;}
                    $base=TemporarySales::snapshot($p);$revs=self::revisions($productId,$base);
                    foreach (self::active($productId) as $reservation) {
                        $item=json_decode($reservation['payload'],true);
                        if ($item['base']!==$base||$item['revisions']!==$revs) {$valid=false;break;}
                        if ($reservation['job_id']===$id) {
                            if (Policy::bundlePriceMode($p)!==($item['source']['bundle']??null)||self::margin($p,$base,$item['target'])!==($item['margin']??null)) $valid=false;
                            break;
                        }
                        $base=$item['target'];$revs=$item['after_revisions'];
                    }
                }
                if (!$valid) self::transaction(static function()use($id){self::update(self::table('jobs'),['state'=>'needs_review','reason'=>'ราคา กฎ หรือสิทธิ์เปลี่ยนก่อนถึงเวลา','updated_at'=>time()],['id'=>$id]);self::update(self::table('items'),['reserved'=>null],['job_id'=>$id,'state'=>'pending']);self::audit($id,'needs_review',['stage'=>'preflight']);});
            } finally {wp_set_current_user($actor);}
        }));
    }
    public static function work(string $id):void {
        if (!self::ready()) return;
        $outcome=self::lock('reservation',static fn()=>self::lock($id,static function()use($id){
            global $wpdb;$jobs=self::table('jobs');$items=self::table('items');
            $job=self::job($id);$now=time();
            if (!$job||!in_array($job['state'],['scheduled','processing','sync_pending'],true)||(int)$job['effective_at']>$now) return;
            update_option('sdd_price_worker_at',$now,false);
            if (!self::controls()['execute']&&$job['state']!=='sync_pending') return;
            $previous=get_current_user_id();wp_set_current_user((int)$job['approver']);
            try {
                if ($job['state']==='sync_pending') { self::finalize($job);return; }
                $snapshot=json_decode($job['snapshot'],true);
                if (!PriceAccess::manage()||($snapshot['rules']??null)!==self::rules()||$snapshot['currency']!==get_woocommerce_currency()||($job['state']==='scheduled'&&$now-(int)$job['effective_at']>self::rules()['grace_seconds'])) {
                    self::transaction(static function()use($id,$jobs,$items){self::update($jobs,['state'=>'needs_review','updated_at'=>time()],['id'=>$id]);self::update($items,['reserved'=>null],['job_id'=>$id,'state'=>'pending']);self::audit($id,'needs_review');});return;
                }
                self::update($jobs,['state'=>'processing','updated_at'=>$now],['id'=>$id]);
                $deadline=microtime(true)+4;
                foreach (self::rows($id) as $row) {
                    if (!Writer::holdsLock(self::lockName('reservation'))||!Writer::holdsLock(self::lockName($id))) {self::enqueue($id,time()+2);return;}
                    if ($row['state']!=='pending') continue;
                    if ((int)$row['next_attempt_at']>time()) continue;
                    $item=json_decode($row['payload'],true);$field=$row['field'];$productId=(int)$row['product_id'];
                    if (time()-(int)$job['effective_at']>self::rules()['grace_seconds']) {
                        self::update($items,['state'=>'blocked','reserved'=>null,'result'=>self::json(['code'=>'late','message'=>'เลยเวลาที่อนุมัติ ต้องตรวจสอบใหม่'])],['id'=>$row['id']]);continue;
                    }
                    $target=[$field=>$item['target'][$field],'sale_dates'=>$item['target']['sale_dates']];
                    if ($field==='regular_price'&&$item['target']['sale_price']!==$item['base']['sale_price']) $target['sale_price']=$item['target']['sale_price'];
                    if ($field==='sale_price'&&$item['target']['regular_price']!==$item['base']['regular_price']) $target['regular_price']=$item['target']['regular_price'];
                    $result=Writer::transition($productId,['operation_id'=>$row['id'],'field'=>$field,'value'=>$item['target'][$field],'base_value'=>$item['base'][$field],'base_revision'=>$item['revisions'][$field],'acknowledgements'=>['price_change','large_change','expired_schedule'],'reason'=>'Price import '.$id],
                        ['expected'=>$item['base'],'revisions'=>$item['revisions'],'target'=>$target,'promotion'=>'price_update','source'=>'price_update','kind'=>'price_update',
                         'guard'=>static function(\WC_Product $latest)use($productId,$item,$snapshot){
                             return PriceAccess::manage()&&!TemporarySales::openPlan($productId)&&($snapshot['rules']??null)===self::rules()&&
                                 Policy::bundlePriceMode($latest)===($item['source']['bundle']??null)&&
                                 self::margin($latest,$item['base'],$item['target'])===($item['margin']??null)?true:self::failure('สิทธิ์ ต้นทุน กฎราคา วิธีคิดราคาชุด หรือโปรเดิมเปลี่ยน กรุณาตรวจสอบ');
                         },
                         'record'=>static function()use($items,$row,$id){self::update($items,['state'=>'applied','reserved'=>null,'committed_at'=>time()],['id'=>$row['id'],'state'=>'pending']);self::audit($id,'price_committed',['operation_id'=>$row['id'],'product_id'=>(int)$row['product_id'],'executor'=>'price_schedule_worker']);}]);
                    if (!Writer::holdsLock(self::lockName('reservation'))||!Writer::holdsLock(self::lockName($id))) {self::enqueue($id,time()+2);return;}
                    if (is_wp_error($result)) {
                        if (Writer::retryableBeforeWrite($result)) {
                            $attempt=(int)$row['attempts']+1;
                            $next=time()+min(120,15*(2**$attempt))+random_int(0,5);
                            self::update($items,['attempts'=>$attempt,'next_attempt_at'=>$next,'state'=>$attempt>=5?'failed':'pending','reserved'=>$attempt>=5?null:1,'result'=>self::json(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()])],['id'=>$row['id'],'state'=>'pending']);
                            if ($attempt<5) self::enqueue($id,$next);continue;
                        }
                        $state=$result->get_error_code()==='operation_unknown'?'unknown':'blocked';
                        self::update($items,['state'=>$state,'reserved'=>null,'result'=>self::json(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()])],['id'=>$row['id'],'state'=>'pending']);
                    } else self::update($items,['state'=>'applied','reserved'=>null,'result'=>self::json($result)],['id'=>$row['id']]);
                    if (microtime(true)>=$deadline) break;
                }
                self::finalize($job);
            } finally { wp_set_current_user($previous); }
        }));
        if (is_wp_error($outcome)) self::enqueue($id,time()+2);
    }
    private static function finalize(array $job):void {
        $rows=self::rows($job['id']);if (!$rows) throw new \RuntimeException('Price job items missing');
        $counts=array_count_values(array_column($rows,'state'));$pending=$counts['pending']??0;$applied=$counts['applied']??0;$actionable=count($rows)-($counts['superseded']??0);
        if ($pending) {
            $next=min(array_map(static fn($row)=>(int)$row['next_attempt_at'],array_filter($rows,static fn($row)=>$row['state']==='pending')));
            self::enqueue($job['id'],max(time()+1,$next));return;
        }
        $sync=self::sync($rows);
        $state=($counts['unknown']??0)>0?'needs_review':($applied===$actionable?'completed':($applied?'partial_success':'failed'));
        // A committed subset may need both a price retry and storefront reconciliation.
        // Preserve its partial/unknown outcome; item sync details are tracked separately.
        if ($state==='completed'&&$applied&&in_array($sync['state'],['failed','unverified'],true)) $state='sync_failed';
        elseif ($state==='completed'&&$applied&&in_array($sync['state'],['pending','unavailable'],true)) $state='sync_pending';
        if ($state!==$job['state']) self::transaction(static function()use($job,$state,$counts){self::update(self::table('jobs'),['state'=>$state,'updated_at'=>time()],['id'=>$job['id']]);self::audit($job['id'],$state,['counts'=>$counts]);});
        if ($state==='sync_pending') self::enqueue($job['id'],time()+60);
    }
    public static function cancel(string $id,array $input):array|\WP_Error {
        if (!PriceAccess::manage()) return self::failure('ไม่มีสิทธิ์ยกเลิกรายการ','forbidden',403);
        return self::lock('reservation',static fn()=>self::lock($id,static function()use($id,$input){
            $job=self::job($id);$reason=Policy::changeReason($input['reason']??'');
            if ($job&&self::visible($job)&&$job['state']==='cancelled'&&is_int($input['version']??null)&&$input['version']+1===(int)$job['version']&&$reason===$job['reason']&&($input['confirmed']??null)===true) return self::detail($id);
            if (!$job||!self::visible($job)||!in_array($job['state'],['scheduled','pending_approval'],true)||($input['version']??null)!==(int)$job['version']||is_wp_error($reason)||$reason==='') return self::failure('รายการเปลี่ยนแล้ว หรือกรุณาระบุเหตุผล');
            if (($input['confirmed']??null)!==true) return self::failure('กรุณายืนยันการยกเลิกรายการ');
            $downstream=self::downstream($id);
            if ($downstream&&($input['invalidate_ack']??null)!==true) return self::failure('มีรายการตั้งเวลาถัดไปที่ได้รับผลกระทบ กรุณายืนยันส่งรายการเหล่านั้นไปตรวจสอบใหม่');
            self::transaction(static function()use($job,$reason,$id,$downstream){
                self::update(self::table('jobs'),['state'=>'cancelled','version'=>(int)$job['version']+1,'reason'=>$reason,'updated_at'=>time()],['id'=>$id]);
                self::update(self::table('items'),['reserved'=>null,'state'=>'cancelled'],['job_id'=>$id,'state'=>'pending']);
                self::audit($id,'cancelled',['reason'=>$reason,'downstream'=>$downstream]);
                foreach ($downstream as $affected) {
                    self::update(self::table('jobs'),['state'=>'needs_review','reason'=>'รายการก่อนหน้าถูกยกเลิก','updated_at'=>time()],['id'=>$affected,'state'=>'scheduled']);
                    self::update(self::table('items'),['reserved'=>null],['job_id'=>$affected,'state'=>'pending']);
                    self::audit($affected,'dependency_cancelled',['source_job'=>$id]);
                }
            });return self::detail($id);
        }));
    }
    public static function routes():void {
        $permission=static function($r) {
            $check=API::permission($r,'read');
            if (is_wp_error($check)) return $check;
            return PriceAccess::prepare()?true:self::failure('ไม่มีสิทธิ์จัดการราคา','forbidden',403);
        };
        $register=static function(string $path,string $method,callable $callback)use($permission):void {
            register_rest_route('sdd/v1',$path,['methods'=>$method,'permission_callback'=>$permission,'callback'=>static fn($r)=>self::protect(static fn()=>$callback($r))]);
        };
        $register('/ai/price-jobs','GET',[self::class,'listing']);
        $base='/ai/price-jobs/(?P<id>[a-f0-9-]{36})';
        $register($base,'GET',static fn($r)=>self::detail($r['id']));
        $register($base.'/report','GET',static fn($r)=>self::report($r['id']));
        $register($base.'/source/(?P<page>\\d+)','GET',static fn($r)=>self::sourcePage($r['id'],(int)$r['page']));
        $register($base.'/retry-sync','POST',static fn($r)=>self::retrySync($r['id']));
        $register($base.'/reconcile','POST',static fn($r)=>self::reconcile($r['id'],$r->get_json_params()?:[]));
        $register($base.'/cancel','POST',static fn($r)=>self::cancel($r['id'],$r->get_json_params()?:[]));
        $register($base.'/(?P<decision>approve|changes_requested|rejected)','POST',static fn($r)=>self::decide($r['id'],$r->get_json_params()?:[],$r['decision']));
        $register($base.'/(?P<action>reschedule|amend|retry|rollback)/(?P<phase>preview|confirm)','POST',static fn($r)=>self::replacement($r['id'],$r->get_json_params()?:[],$r['action'],$r['phase']==='confirm'));
        $register('/ai/price-rules','GET',static fn()=>PriceAccess::manage()?self::rules():self::failure('ไม่มีสิทธิ์ดูการตั้งค่า','forbidden',403));
        $register('/ai/price-rules','POST',static fn($r)=>self::saveRules($r->get_json_params()?:[]));
        $register('/ai/price-rules/history','GET',static fn()=>self::ruleHistory());
        $register('/ai/price-health','GET',[self::class,'health']);
        $register('/ai/price-controls','GET',static fn()=>PriceAccess::manage()?self::controls():self::failure('ไม่มีสิทธิ์ควบคุมงาน','forbidden',403));
        $register('/ai/price-controls','POST',static fn($r)=>self::saveControls($r->get_json_params()?:[]));
        $register('/ai/products/(?P<id>\\d+)/price-timeline','GET',static fn($r)=>self::timeline((int)$r['id']));
        $register('/ai/price-notifications','GET',static fn()=>self::notifications());
        $register('/ai/price-notifications/read','POST',static function(){
            $items=self::notifications()['items'];
            if ($items) update_user_meta(get_current_user_id(),'sdd_price_notice_read',max(array_map('intval',array_column($items,'id'))));
            return self::notifications();
        });
    }
    public static function listing(\WP_REST_Request $request):array|\WP_Error {
        if (!self::ready()) return self::failure('ระบบจัดการราคายังไม่พร้อม','price_updates_unavailable',503);
        $allowed=['page','status','q','type','creator','from','to','date_field','sort'];
        $queryParams=array_intersect_key($request->get_query_params(),array_flip($allowed));
        if (count(array_filter($queryParams,'is_scalar'))!==count($queryParams)) return self::failure('ตัวกรองรายการไม่ถูกต้อง','invalid_filters',422);
        $status=(string)($queryParams['status']??'');$type=(string)($queryParams['type']??'');
        $creator=(string)($queryParams['creator']??'');$page=(string)($queryParams['page']??'1');
        if (!in_array($status,['','pending_approval','scheduled','processing','needs_review','completed','partial_success','failed','cancelled','changes_requested','rejected','superseded','sync_pending','sync_failed'],true)||
            !in_array($type,['','regular','permanent'],true)||!in_array($queryParams['date_field']??'effective',['effective','processed'],true)||
            !in_array($queryParams['sort']??'created_desc',['created_desc','created_asc','effective_desc','effective_asc'],true)||
            !preg_match('/^[1-9][0-9]{0,4}$/D',$page)||($creator!==''&&!preg_match('/^[1-9][0-9]{0,17}$/D',$creator))) return self::failure('ตัวกรองรายการไม่ถูกต้อง','invalid_filters',422);
        global $wpdb;$conditions=['1=1'];$args=[];
        if (!PriceAccess::manage()) {$conditions[]='creator=%d';$args[]=get_current_user_id();}
        $query=trim(mb_substr((string)($queryParams['q']??''),0,100));$page=min(10000,(int)$page);$creator=(int)$creator;
        if ($status!=='') {$conditions[]='state=%s';$args[]=$status;}
        if ($type!=='') {$conditions[]="JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.type'))=%s";$args[]=$type;}
        if ($creator>0) {$conditions[]='creator=%d';$args[]=$creator;}
        if ($query!=='') {
            $like='%'.$wpdb->esc_like($query).'%';
            $conditions[]="(id LIKE %s OR JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.name')) LIKE %s OR JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.filename')) LIKE %s OR CAST(creator AS CHAR)=%s OR creator IN (SELECT ID FROM {$wpdb->users} WHERE display_name LIKE %s OR user_login LIKE %s))";
            array_push($args,$like,$like,$like,$query,$like,$like);
        }
        $dateField=($queryParams['date_field']??'effective')==='processed'?'(SELECT MAX(committed_at) FROM '.self::table('items').' WHERE job_id='.self::table('jobs').'.id)':'effective_at';
        foreach (['from','to'] as $bound) {
            $value=(string)($queryParams[$bound]??'');if ($value==='') continue;
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,new \DateTimeZone('Asia/Bangkok'));
            if (!$date||$date->format('Y-m-d')!==$value) return self::failure('ช่วงวันที่ไม่ถูกต้อง','invalid_date_range',422);
            $conditions[]=$dateField.($bound==='from'?'>=':'<').'%d';$args[]=$bound==='from'?$date->getTimestamp():$date->modify('+1 day')->getTimestamp();
        }
        if (!empty($queryParams['from'])&&!empty($queryParams['to'])&&$queryParams['from']>$queryParams['to']) return self::failure('วันที่เริ่มต้นต้องไม่อยู่หลังวันที่สิ้นสุด','invalid_date_range',422);
        $args[]=($page-1)*25;$where=implode(' AND ',$conditions);
        $sort=match($queryParams['sort']??'created_desc') {'created_asc'=>'created_at ASC','effective_desc'=>'effective_at DESC','effective_asc'=>'effective_at ASC',default=>'created_at DESC'};
        $jobs=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table('jobs')." WHERE $where ORDER BY $sort,id LIMIT 26 OFFSET %d",...$args),ARRAY_A);
        if ($wpdb->last_error) return self::failure('อ่านรายการไม่สำเร็จ','price_updates_unavailable',503);
        $items=[];$scope=[];$pageJobs=array_slice($jobs,0,25);
        if ($pageJobs) {
            $ids=array_column($pageJobs,'id');$placeholders=implode(',',array_fill(0,count($ids),'%s'));
            $targets=$wpdb->get_results($wpdb->prepare('SELECT job_id,product_id FROM '.self::table('items')." WHERE job_id IN ($placeholders)",...$ids),ARRAY_A);
            if ($wpdb->last_error||!is_array($targets)) return self::failure('อ่านสิทธิ์รายการไม่สำเร็จ','price_updates_unavailable',503);
            foreach ($targets as $target) $scope[$target['job_id']][]=(int)$target['product_id'];
            // Prime only standard post objects in bulk; still check every product capability.
            _prime_post_caches(array_values(array_unique(array_map('intval',array_column($targets,'product_id')))),false,false);
        }
        foreach ($pageJobs as $job) if (self::visible($job,$scope[$job['id']]??[])) {
            $data=json_decode($job['snapshot'],true);unset($job['snapshot']);
            $creatorUser=get_userdata((int)$job['creator']);
            $items[]=$job+['name'=>$data['name'],'type'=>$data['type'],'execution'=>$data['execution'],'count'=>count($data['items']),'creator_name'=>$creatorUser?$creatorUser->display_name:'—'];
        }
        return ['items'=>$items,'more'=>count($jobs)>25,'page'=>$page];
    }
    public static function health():array|\WP_Error {
        if (!PriceAccess::manage()||!current_user_can('edit_others_products')||!self::ready()) return self::failure('ไม่สามารถดูสถานะระบบได้','forbidden',403);
        global $wpdb;$jobs=self::table('jobs');$notifications=self::table('notifications');$now=time();
        $counts=$wpdb->get_results("SELECT state,COUNT(*) AS count FROM $jobs GROUP BY state",ARRAY_A);
        $due=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $jobs WHERE state IN ('scheduled','processing') AND effective_at<=%d",$now));
        $oldest=$wpdb->get_var($wpdb->prepare("SELECT MIN(effective_at) FROM $jobs WHERE state IN ('scheduled','processing') AND effective_at<=%d",$now));
        return ['counts'=>array_column($counts,'count','state'),'due'=>$due,'oldest_due_lag'=>$oldest?$now-(int)$oldest:0,'last_scan'=>(int)get_option('sdd_price_scan_at',0),'last_worker'=>(int)get_option('sdd_price_worker_at',0),'mail_attention'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM $notifications WHERE status IN ('failed','sending')"),'server_time'=>$now];
    }
}
