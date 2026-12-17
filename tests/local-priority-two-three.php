<?php
/** WP-CLI against an isolated test DB. Discard the test database afterwards. */
use SDD\{Bulk,Inspection,Policy,Retention,Schema,Storefront,TemporarySales as Sales,Writer};
if (wp_get_environment_type()!=='local' || DB_NAME!=='sdd_test' || !defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
    throw new RuntimeException('Use an isolated sdd_test database with cron disabled');
}
global $wpdb;
if(!defined('SAVEQUERIES'))define('SAVEQUERIES',true);
wp_set_current_user(1);
Policy::updateSettings(['confirmation_mode'=>'always','write_stop'=>false,'local_ack'=>true,'warning_percent'=>50]);
$ok=static function($condition,$message){if(!$condition)throw new RuntimeException($message);echo "PASS $message\n";};
$require=static function($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_code().': '.$value->get_error_message());return $value;};
$make=static function($sku=''){
    $p=new WC_Product_Simple();
    $p->set_name('P23-'.wp_generate_uuid4());$p->set_regular_price('10000');
    if($sku!=='')$p->set_sku($sku);
    return $p->save();
};
$one=$make();$two=$make();
$payload=['action'=>'set_prices','rows'=>array_map(static fn($id)=>['id'=>(string)$id,'field'=>'regular_price','value'=>'8000'],[$one,$two])];
$batch=$require(Bulk::preview($payload));
$execute=static function($batch,$reason='')use($require){return $require(Bulk::execute($batch['operation_id'],['confirmation_hash'=>$batch['payload_hash'],'acknowledgements'=>['price_change','large_change'],'reason'=>$reason]));};
$beforeQueries=count($wpdb->queries);
$require(Bulk::status($batch['operation_id']));
$reads=array_filter(array_slice($wpdb->queries,$beforeQueries),static fn($q)=>str_contains($q[0],'SELECT * FROM '.Schema::table('operation_items').' WHERE operation_id='));
$ok(count($reads)===1,'bulk status reads item set once');
$done=$execute($batch,'ปรับราคาโปรโมชั่น');
$ok($done['progress']['succeeded']===2,'two regular prices saved');
$audit=$require(Inspection::audit(['product_id'=>(string)$one]));
$event=$audit['items'][0];
$ok($event['reason']==='ปรับราคาโปรโมชั่น'&&$event['batch_id']===$batch['operation_id'],'audit shows reason and source batch');
$require(Writer::execute($two,['operation_id'=>wp_generate_uuid4(),'field'=>'regular_price','value'=>'9000','base_value'=>'8000','base_revision'=>Writer::revision($two,'regular_price'),'acknowledgements'=>['price_change'],'reason'=>'แก้ราคาใหม่']));
$reverse=$require(Bulk::rollbackBatch($batch['operation_id'],[]));
$ok($reverse['progress']['pending']===1&&$reverse['progress']['skipped']===1,'rollback skips a newer price');
$execute($reverse,'ย้อนแคมเปญ');
$ok(Writer::fresh($one)->get_price('edit')==='10000'&&Writer::fresh($two)->get_price('edit')==='9000','only unchanged price restored');
$different=$make();
$group=$require(Bulk::preview(['action'=>'set_prices','rows'=>[['id'=>(string)$different,'field'=>'regular_price','value'=>'8000']]]));
$execute($group);
$require(Writer::execute($different,['operation_id'=>wp_generate_uuid4(),'field'=>'sale_price','value'=>'7000','base_value'=>'','base_revision'=>Writer::revision($different,'sale_price'),'acknowledgements'=>['price_change']]));
$ok($require(Bulk::rollbackBatch($group['operation_id'],[]))['pending']===0,'rollback also skips another price field changed later');
$again=$require(Bulk::rollbackBatch($batch['operation_id'],[]));
$ok($again['pending']===0,'second rollback has no writable rows');
$sku='SKU-'.wp_generate_uuid4();$id=$make($sku);$other=$make();
$parse=new ReflectionMethod(Sales::class,'previewCsv');
$date=wp_date('Y-m-d H:i',time()+3600).','.wp_date('Y-m-d H:i',time()+7200);
foreach(['sku'=>$sku,'product_id'=>(string)$other] as $header=>$value){
    $draft=$require($parse->invoke(null,"$header,sale_price,starts_at,ends_at\n$value,7500,$date\n",'temporary'));
    $ok(count($draft['rows'])===1&&$draft['rows'][0]['id']===($header==='sku'?$id:$other),"explicit $header mapped");
    $done=$require(Sales::importConfirm($draft['batch'],$draft['revision'],false,'ทดสอบไฟล์'));
}
$bad=$require($parse->invoke(null,"sku,sale_price,starts_at,ends_at\n$sku,0,$date\n",'temporary'));
$fixed=$require(Sales::importSelect($bad['batch'],['row'=>2,'action'=>'edit','revision'=>$bad['revision'],'values'=>['price'=>'7000']]));
$ok(count($fixed['errors'])===1,'corrected explicit SKU cannot create overlapping plan');
$skuOther='SKU-'.wp_generate_uuid4();$idOther=$make($skuOther);
$old=$require($parse->invoke(null,"sku,sale_price\n$skuOther,7500\n",'permanent'));
$p=Writer::fresh($idOther);$p->set_sku($skuOther.'-new');$p->save();
$ok(is_wp_error(Sales::importConfirm($old['batch'],$old['revision'])),'explicit SKU rechecked before commit');
$oldBatch=$require(Bulk::preview(['action'=>'set_prices','rows'=>[['id'=>(string)$one,'field'=>'regular_price','value'=>'9500']]]));
$uncertain=$require(Bulk::preview(['action'=>'set_prices','rows'=>[['id'=>(string)$one,'field'=>'regular_price','value'=>'9400']]]));
$cut=gmdate('Y-m-d H:i:s',time()-100*DAY_IN_SECONDS);
foreach([$oldBatch,$uncertain] as $draft){$wpdb->update(Schema::table('operations'),['expires_at'=>$cut,'updated_at'=>$cut],['operation_id'=>$draft['operation_id']]);}
$wpdb->update(Schema::table('operation_items'),['status'=>'unknown'],['operation_id'=>$uncertain['operation_id']]);
Retention::prune();
$ok(is_wp_error(Bulk::status($oldBatch['operation_id']))&&!is_wp_error(Bulk::status($uncertain['operation_id'])),'retention deletes expired drafts and preserves unknown results');
$pid=$make();
$plan=$require(Sales::create($pid,['operation_id'=>wp_generate_uuid4(),'price'=>'7500','confirmed'=>true,'baseline'=>Sales::snapshot(Writer::fresh($pid)),'start'=>wp_date('Y-m-d\TH:i',time()-600),'end'=>wp_date('Y-m-d\TH:i',time()+600),'reason'=>'ทดสอบแผน']));
$posts=[get_post($pid),get_post($make()),get_post($make())];
$beforeQueries=count($wpdb->queries);
Storefront::primePosts($posts);
foreach($posts as $post){Storefront::reset();Storefront::active(wc_get_product($post->ID));}
$reads=array_filter(array_slice($wpdb->queries,$beforeQueries),static fn($q)=>str_contains($q[0],'SELECT * FROM '.Schema::table('temporary_sales'))&&str_contains($q[0],"status='active'"));
$ok(count($reads)===1,'storefront reads active plans once for the product list');
$ok(Storefront::active(Writer::fresh($pid))!==null,'storefront active plan available');
$wpdb->update(Schema::table('temporary_sales'),['ends_at'=>time()-600],['id'=>$plan['operation_id']]);
Policy::updateSettings(['promotion_email_alerts'=>true]);
delete_transient('sdd_promotion_alert_pause');
$sent=0;
add_filter('pre_wp_mail',static function($return,$args)use(&$sent){$sent++;return true;},10,2);
Sales::notifyLateSales();Sales::notifyLateSales();
$ok($sent===1,'overdue reminder sent once using intercepted mail');
Policy::updateSettings(['promotion_email_alerts'=>false]);
