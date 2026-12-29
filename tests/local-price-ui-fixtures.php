<?php
namespace SDD {function time():int {return \time()+($GLOBALS['ui_price_clock']??0);}}
namespace {
use SDD\{AIImport,AIPrices,CacheSchema,Policy,PriceAccess,PriceUpdates};
if(!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL)throw new RuntimeException('Disposable offline sdd_test only');
wp_set_current_user(1);AIImport::install();Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);
$cache=get_option('sdd_cache_settings');update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
$ok=static function($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_message());return $value;};
$make=static function(?int $owner=null){$p=new WC_Product_Simple();$p->set_name('ผลิตภัณฑ์ทดสอบ UI ทดสอบชื่อยาวสำหรับการจัดการราคา '.wp_generate_uuid4());$p->set_sku('ui-fixture-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->save();if($owner)wp_update_post(['ID'=>$p->get_id(),'post_author'=>$owner]);return $p;};
$draft=static function(array $products) {
    $d=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>get_current_user_id(),'mode'=>'regular','state'=>'review','name'=>'UI acceptance fixture','rows'=>[]];
    foreach($products as $p)$d['rows'][]=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0);
    foreach($d['rows'] as $i=>$row){AIPrices::edit($d,$i,['product'=>$row['product']['id'],'price'=>'1200','review'=>true]);if($d['rows'][$i]['state']!=='reviewed')throw new RuntimeException('Review failed');}
    return $d;
};
$submit=static function(array $products,array $input)use($ok,$draft) {
    $d=$draft($products);$preview=$ok(PriceUpdates::preview($d,$input));
    return $ok(PriceUpdates::submit($d,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true]));
};
$now=time();$schedule=['execution'=>'scheduled','datetime'=>(new DateTimeImmutable('@'.($now+600)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i')];$immediate=['execution'=>'immediate'];$ids=[];
try {
    $job=$submit([$make()],$schedule);$ids['scheduled']=$job['id'];
    $job=$submit([$make()],$schedule);$ok(PriceUpdates::cancel($job['id'],['version'=>1,'confirmed'=>true,'reason'=>'UI fixture']));$ids['cancelled']=$job['id'];
    $job=$submit([$make()],$immediate);PriceUpdates::work($job['id']);$ids['completed']=$job['id'];
    $p=$make();$q=$make();$job=$submit([$p,$q],$immediate);update_post_meta($q->get_id(),'_regular_price','950');update_post_meta($q->get_id(),'_price','950');PriceUpdates::work($job['id']);$ids['partial_success']=$job['id'];
    $p=$make();$job=$submit([$p],$immediate);update_post_meta($p->get_id(),'_regular_price','950');update_post_meta($p->get_id(),'_price','950');PriceUpdates::work($job['id']);$ids['failed']=$job['id'];
    $p=$make();$job=$submit([$p],$schedule);$GLOBALS['ui_price_clock']=2400;PriceUpdates::work($job['id']);$GLOBALS['ui_price_clock']=0;$ids['needs_review']=$job['id'];
    $p=$make();$job=$submit([$p],$schedule);$operations=['version'=>1,'operation_id'=>wp_generate_uuid4(),'items'=>[$job['items'][0]['operation_id']],'reason'=>'Revision fixture','execution'=>'scheduled','datetime'=>(new DateTimeImmutable('@'.($now+1200)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i')];
    $preview=$ok(PriceUpdates::replacement($job['id'],$operations,'reschedule',false));$ok(PriceUpdates::replacement($job['id'],$operations+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true],'reschedule',true));$ids['superseded']=$job['id'];
    $job=$submit([$make()],$immediate);$operation=$job['items'][0]['operation_id'];global $wpdb;$lock='sdd:'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix.':operation:'.$operation),0,58);$connection=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    try {if((string)$connection->get_var($connection->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1')throw new RuntimeException('Fixture lock failed');PriceUpdates::work($job['id']);}
    finally {$connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)',$lock));$connection->close();}
    $ids['processing']=$job['id'];
    $staff=$ok(wp_insert_user(['user_login'=>'ui-staff-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(),'role'=>'subscriber']));(new WP_User($staff))->add_cap(PriceAccess::PREPARE);
    foreach(['pending_approval','changes_requested','rejected'] as $state) {
        $p=$make($staff);wp_set_current_user($staff);$job=$submit([$p],$immediate);wp_set_current_user(1);
        if($state!=='pending_approval')$ok(PriceUpdates::decide($job['id'],['version'=>1,'reason'=>'UI fixture'],$state));
        $ids[$state]=$job['id'];
    }
    if(!CacheSchema::migrate())throw new RuntimeException('Cache fixture schema');
    update_option('sdd_cache_settings',['capture_enabled'=>true,'dispatch_enabled'=>false,'dry_run'=>true]);
    foreach(['sync_pending','sync_failed'] as $state) {
        $job=$submit([$make()],$immediate);PriceUpdates::work($job['id']);
        if($state==='sync_failed'){$detail=$ok(PriceUpdates::detail($job['id']));$wpdb->update(CacheSchema::table('outbox'),['status'=>'needs_attention','error_code'=>'fixture_delivery_failure'],['id'=>$detail['sync']['jobs'][0]['id']]);PriceUpdates::work($job['id']);}
        $ids[$state]=$job['id'];
    }
    foreach($ids as $state=>$id)if($ok(PriceUpdates::detail($id))['state']!==$state)throw new RuntimeException('Fixture failed to produce '.$state);
    echo wp_json_encode($ids).PHP_EOL;
} finally {
    wp_set_current_user(1);$GLOBALS['ui_price_clock']=0;
    if($cache===false)delete_option('sdd_cache_settings');else update_option('sdd_cache_settings',$cache);
}
}
