<?php
/** WP-CLI on a fresh disposable database only. Creates persistent test data. Discard the database afterwards. */
use SDD\{Policy,Schema,TemporarySales as Sales,Writer,Bulk};
if (wp_get_environment_type()!=='local' || DB_NAME!=='sdd_test' || !defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
    throw new RuntimeException('Use an isolated sdd_test database with cron disabled');
}
global $wpdb;
$admin=(int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
wp_set_current_user($admin);
$table=Schema::table('temporary_sales');
$check=static function($ok,$label){
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS $label\n";
};
$require=static function($r){
    if(is_wp_error($r)) throw new RuntimeException($r->get_error_code().' '.$r->get_error_message());
    return $r;
};
$make=static function(){
    $p=new WC_Product_Simple();
    $p->set_name('P1-'.wp_generate_uuid4());
    $p->set_regular_price('10000');
    return $p->save();
};
$plan=static function($pid,$price='7500'){
    return ['operation_id'=>wp_generate_uuid4(),'price'=>$price,'confirmed'=>true,
        'baseline'=>Sales::snapshot(Writer::fresh($pid)),
        'start'=>wp_date('Y-m-d\TH:i',time()-3600),'end'=>wp_date('Y-m-d\TH:i',time()+3600)];
};
Policy::updateSettings(['warning_percent'=>50,'confirmation_mode'=>'always','write_stop'=>false,'local_ack'=>true]);
$check(!Policy::priceWarning('10000','5001') && Policy::priceWarning('10000','5000')
    && Policy::priceWarning('10000','4999') && Policy::priceWarning('10000','15000')
    && Policy::priceWarning('','4000','10000') && !Policy::priceWarning('10000','0'),'threshold and zero policy');
$pid=$make();
$input=['field'=>'regular_price','base_value'=>'10000','value'=>'2000','base_revision'=>Writer::revision($pid,'regular_price'),'acknowledgements'=>['price_change']];
$r=Writer::execute($pid,$input+['operation_id'=>wp_generate_uuid4()]);
$check(is_wp_error($r)&&$r->get_error_code()==='confirmation_required'&&Writer::fresh($pid)->get_price('edit')==='10000','inline blocked');
$input['acknowledgements'][]='large_change';
$write=$require(Writer::execute($pid,$input+['operation_id'=>wp_generate_uuid4()]));
$batch=$require(Bulk::rollbackPreview((string)$write['event_id'],[]));
$execute=['confirmation_hash'=>$batch['payload_hash'],'acknowledgements'=>['price_change']];
$check(!empty($batch['items'][0]['price_warning'])&&is_wp_error(Bulk::execute($batch['operation_id'],$execute)),'rollback requires extra confirmation');
$execute['acknowledgements'][]='large_change';
$require(Bulk::execute($batch['operation_id'],$execute));
$check(Writer::fresh($pid)->get_price('edit')==='10000','confirmed rollback');
$batch=$require(Bulk::preview(['action'=>'set_prices','rows'=>[
    ['id'=>(string)$pid,'field'=>'regular_price','value'=>'5000']
]]));
$execute=['confirmation_hash'=>$batch['payload_hash'],'acknowledgements'=>['price_change']];
$check(is_wp_error(Bulk::execute($batch['operation_id'],$execute))&&Writer::fresh($pid)->get_price('edit')==='10000','bulk blocked before first write');
$execute['acknowledgements'][]='large_change';
$require(Bulk::execute($batch['operation_id'],$execute));
$check(Writer::fresh($pid)->get_price('edit')==='5000','confirmed bulk price at threshold');
$retired=Sales::importPreview(new WP_REST_Request('POST','/sdd/v1/promotion-import'));
$check(is_wp_error($retired)&&$retired->get_error_code()==='csv_import_retired'&&$retired->get_error_data()['status']===410,
    'new legacy CSV upload is retired');
$csv=new ReflectionMethod(Sales::class,'previewCsv');
foreach(['temporary','permanent'] as $mode){
    $id=$make();
    $dates=$mode==='temporary'?',starts_at,ends_at':'';
    $range=$dates?','.wp_date('Y-m-d H:i',time()+3600).','.wp_date('Y-m-d H:i',time()+7200):'';
    $draft=$require($csv->invoke(null,"product_name,sale_price$dates\n".get_the_title($id).",1000$range\n",$mode));
    $blocked=Sales::importConfirm($draft['batch'],$draft['revision']);
    $check(!empty($draft['rows'][0]['price_warning'])&&is_wp_error($blocked)&&$blocked->get_error_code()==='confirmation_required',"$mode CSV blocked");
    $require(Sales::importConfirm($draft['batch'],$draft['revision'],true));
}
$bulkId=$make();
$preview=$require(Sales::bulkCreatePreview(['start'=>'now','end'=>wp_date('Y-m-d\\TH:i',time()+3600),
    'rows'=>[['id'=>(string)$bulkId,'price'=>'1000']]]));
$check(!empty($preview['rows'][0]['price_warning'])&&is_wp_error(Sales::importConfirm($preview['batch'],$preview['revision'])),'new bulk promotion blocked');
$completed=$require(Sales::importConfirm($preview['batch'],$preview['revision'],true));
$bulkPlan=$require(Sales::listing($bulkId))['items'][0];
$check($completed['status']==='completed'&&$completed['count']===1&&$bulkPlan['status']==='pending',
    'bulk temporary promotion confirmation remains available');
Sales::tick($bulkPlan['id']);
$check(Writer::fresh($bulkId)->get_price('edit')==='1000','bulk promotion starts through existing scheduler');
$require(Sales::cancel($bulkId,$bulkPlan['id'],['confirmed'=>true,'expected_status'=>'active']));
$check(Writer::fresh($bulkId)->get_price('edit')==='10000','bulk promotion restores original price');
$manager=wp_insert_user(['user_login'=>'manager-'.wp_generate_uuid4(),'role'=>'shop_manager','user_pass'=>wp_generate_password()]);
wp_set_current_user($manager);
$pid=$make();
$in=$plan($pid,'3000');
$r=Sales::create($pid,$in);
$check(is_wp_error($r)&&$r->get_error_code()==='confirmation_required','new promotion blocked');
$promo=$require(Sales::create($pid,$in+['large_change'=>true]))['promotion'];
$id=$promo['id'];
$check($promo['status']==='active','promotion started');
foreach([[],['expected_status'=>'pending'],['expected_status'=>'needs_review']] as $status){
    $check(is_wp_error(Sales::cancel($pid,$id,['confirmed'=>true]+$status))&&Writer::fresh($pid)->get_price('edit')==='3000','missing or stale cancellation rejected');
}
$reprice=$require(Bulk::preview(['action'=>'set_temporary_prices','rows'=>[
    ['id'=>(string)$pid,'promotion_id'=>$id,'value'=>'1000']
]]));
$check(!empty($reprice['items'][0]['price_warning'])&&is_wp_error(Bulk::execute($reprice['operation_id'],[
    'confirmation_hash'=>$reprice['payload_hash'],'acknowledgements'=>['price_change']
])),'temporary repricing requires confirmation');
$other=$make();
$otherPlan=$require(Sales::create($other,$plan($other)))['promotion']['id'];
$pending=$make();
$later=$plan($pending);
$later['start']=wp_date('Y-m-d\\TH:i',time()+1800);
$pendingPlan=$require(Sales::create($pending,$later))['promotion']['id'];
$wpdb->update($table,['starts_at'=>time()-1],['id'=>$pendingPlan]);
foreach([$id,$otherPlan] as $due)$wpdb->update($table,['ends_at'=>time()-1],['id'=>$due]);
wp_set_current_user($admin);
(new WP_User($manager))->set_role('subscriber');
Sales::tick($id);
$ack=['confirmed'=>true,'expected_status'=>'needs_review'];
$check(Sales::listing($pid)['items'][0]['access_lost'],'lost permission detected');
Sales::tick($pendingPlan);
$check(is_wp_error(Sales::restore($pending,$pendingPlan,$ack))&&Writer::fresh($pending)->get_price('edit')==='10000','never-started plan cannot be restored');
Sales::tick($otherPlan);
$changed=Writer::fresh($other);
$changed->set_regular_price('11000');
$changed->save();
$check(is_wp_error(Sales::restore($other,$otherPlan,$ack))&&Writer::fresh($other)->get_regular_price('edit')==='11000','manual price change not overwritten');
wp_set_current_user($manager);
$check(is_wp_error(Sales::restore($pid,$id,$ack)),'non-admin denied');
wp_set_current_user($admin);
$require(Sales::restore($pid,$id,$ack));
$check(Writer::fresh($pid)->get_price('edit')==='10000'&&is_wp_error(Sales::restore($pid,$id,$ack)),'administrator restored once');
$stored=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%s",$id),ARRAY_A);
$check((int)$stored['actor_id']===$manager&&json_decode($stored['expected_json'],true)['_restored_by']===$admin,'creator and restoring admin retained');
$pid=$make();
$cancelId=$require(Sales::create($pid,$plan($pid)))['promotion']['id'];
$close=['confirmed'=>true,'expected_status'=>'active'];
$require(Sales::cancel($pid,$cancelId,$close));
$check(is_wp_error(Sales::cancel($pid,$cancelId,$close))&&Writer::fresh($pid)->get_price('edit')==='10000','second cancellation rejected');
$ids=[];
for($i=0;$i<100;$i++){
    $pid=$make();
    $promo=$require(Sales::create($pid,$plan($pid)))['promotion'];
    if($promo['status']!=='active')throw new RuntimeException($promo['message']);
    $ids[$pid]=$promo['id'];
}
foreach($ids as $id)$wpdb->update($table,['ends_at'=>time()-1800],['id'=>$id]);
$late=$make();
$delayed=$plan($late);
$delayed['start']=wp_date('Y-m-d\\TH:i',time()+60);
$lateId=$require(Sales::create($late,$delayed))['promotion']['id'];
$wpdb->update($table,['starts_at'=>time()-3600],['id'=>$lateId]);
for($round=0;$round<12;$round++){
    $result=$require(Sales::scan());
    if(!$round)$check($result['more']&&Writer::fresh($late)->get_price('edit')==='10000','restoration first and continuation queued');
    if(!$result['more'])break;
}
$check(Writer::fresh($late)->get_price('edit')==='7500','delayed start processed after returns');
foreach($ids as $pid=>$id){
    if(Writer::fresh($pid)->get_price('edit')!=='10000'||Sales::listing($pid)['items'][0]['status']!=='restored')throw new RuntimeException("not restored $id");
}
$check($require(Sales::scan())['checked']===0,'100 overdue promotions restored without replay');
