<?php
namespace SDD { function time():int {return \time()+($GLOBALS['price_test_time_offset']??0);} }
namespace {
use SDD\{AIImport,AIPrices,Policy,PriceAccess,PriceUpdates,Writer};
if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Disposable offline sdd_test only');
function check($condition,$scenario){if(!$condition) throw new RuntimeException($scenario);echo "PASS $scenario\n";}
function result($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_code().': '.$value->get_error_message());return $value;}
wp_set_current_user(1);Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);AIImport::install();
check(PriceUpdates::ready(),'durable price schema installed');
$make=static function(){ $p=new WC_Product_Simple();$p->set_name('price fixture '.wp_generate_uuid4());$p->set_sku('price-fixture-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->save();return $p;};
$draft=static function($product,$type,$price){$row=AIPrices::row(['sku'=>$product->get_sku(),'price'=>$price,'kind'=>'fixed'],[],0);$d=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Price test','mode'=>$type,'actor'=>get_current_user_id(),'state'=>'review','rows'=>[$row]];AIPrices::edit($d,0,['product'=>$product->get_id(),'price'=>$price,'review'=>true]);check($d['rows'][0]['state']==='reviewed','reviewed '.$type);return $d;};
$submit=static function($d,$input){$preview=result(PriceUpdates::preview($d,$input));return result(PriceUpdates::submit($d,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true]));};
$now=\time();$date=(new DateTimeImmutable('@'.($now+180)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i');
$scheduled=['execution'=>'scheduled','datetime'=>$date];
if (class_exists(WC_Product_Bundle::class)) {
    $component=$make();
    $bundle=new WC_Product_Bundle();
    $bundle->set_name('Bundle fixture '.wp_generate_uuid4());
    $bundle->set_sku('bundle-'.wp_generate_uuid4());
    $bundle->set_regular_price('1500');
    $bundle->set_bundled_data_items([['product_id'=>$component->get_id(),'meta_data'=>['priced_individually'=>'yes','quantity_min'=>1,'quantity_max'=>1]]]);
    $id=$bundle->save();
    $row=AIPrices::row(['sku'=>$bundle->get_sku(),'price'=>'1600','kind'=>'fixed'],[],0);
    check($row['product']['bundle']==='individual'&&AIPrices::search('#'.$id)['items'][0]['id']===$id,'bundle available by SKU and ID');
    $job=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>1,'mode'=>'regular','name'=>'Bundle test','state'=>'review','rows'=>[$row]];
    $input=['product'=>$id,'price'=>'1600','review'=>true];
    $rejected=false;
    try { AIPrices::edit($job,0,$input); } catch (RuntimeException $e) { $rejected=true; }
    check($rejected&&$job['rows'][0]['state']==='draft','bundle requires explicit base price confirmation');
    AIPrices::edit($job,0,$input+['confirm_match'=>true,'expected_product'=>$row['product']]);
    $preview=result(PriceUpdates::preview($job,['execution'=>'immediate']));
    check($preview['items'][0]['warning']['bundle']==='individual'&&$preview['items'][0]['margin']===null,'bundle warning and no component margin');
    $saved=$submit($job,['execution'=>'immediate']);
    PriceUpdates::work($saved['id']);
    check(Writer::fresh($id)->get_regular_price('edit')==='1600'&&Writer::fresh($component->get_id())->get_price('edit')==='1000','only the bundle base price changes');
}
check(PriceUpdates::effectiveAt('2026-12-30T00:00',strtotime('2026-12-22 UTC'))===strtotime('2026-12-29T17:00:00Z'),'Bangkok midnight exact UTC');
check(is_wp_error(PriceUpdates::effectiveAt('2026-02-30T00:00',$now)),'invalid date rejected');
$p=$make();$job=$submit($draft($p,'regular','1200'),$scheduled);check($job['state']==='scheduled','scheduled durable');
PriceUpdates::work($job['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1000','no early activation');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($job['id']);
check(Writer::fresh($p->get_id())->get_regular_price()==='1200','due regular activation');
$done=result(PriceUpdates::detail($job['id']));check(($done['counts']['applied']??0)===1,'durable item outcome');
PriceUpdates::work($job['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1200','duplicate delivery idempotent');
$GLOBALS['price_test_time_offset']=0;
$p=$make();$job=$submit($draft($p,'permanent','800'),['execution'=>'immediate']);PriceUpdates::work($job['id']);$fresh=Writer::fresh($p->get_id());
check($fresh->get_sale_price()==='800'&&$fresh->is_on_sale()&&!$fresh->get_date_on_sale_to(),'permanent sale immediate without expiry');
$p=$make();$job=$submit($draft($p,'regular','1100'),$scheduled);
$cancel=result(PriceUpdates::cancel($job['id'],['version'=>1,'reason'=>'test cancellation','confirmed'=>true]));check($cancel['state']==='cancelled','cancel scheduled before execution');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($job['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1000','cancel leaves price unchanged');
$GLOBALS['price_test_time_offset']=0;
$p=$make();$first=$submit($draft($p,'regular','1100'),$scheduled);
$nextDate=(new DateTimeImmutable('@'.($now+420)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i');
$secondDraft=$draft($p,'regular','1250');$nextInput=['execution'=>'scheduled','datetime'=>$nextDate];
$preview=result(PriceUpdates::preview($secondDraft,$nextInput));check($preview['items'][0]['base']['regular_price']==='1100'&&$preview['items'][0]['difference']==='150','timeline projected baseline and exact baht difference');
check(is_wp_error(PriceUpdates::preview($secondDraft,$scheduled)),'same effective time conflicts');
$second=$submit($secondDraft,$nextInput);
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($first['id']);$GLOBALS['price_test_time_offset']=480;PriceUpdates::work($second['id']);
check(Writer::fresh($p->get_id())->get_regular_price()==='1250','chronological execution follows approved baseline');$GLOBALS['price_test_time_offset']=0;
$p=$make();$p->set_sale_price('800');$p->save();$row=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'700','kind'=>'fixed'],[],0);
$linked=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>1,'mode'=>'regular','name'=>'Linked','state'=>'review','rows'=>[$row]];
AIPrices::edit($linked,0,['product'=>$p->get_id(),'price'=>'700','review'=>true]);check($linked['rows'][0]['state']==='draft','invalid relation blocked');
AIPrices::edit($linked,0,['product'=>$p->get_id(),'price'=>'700','review'=>true,'linked_sale_enabled'=>true,'linked_sale'=>'600']);check($linked['rows'][0]['state']==='reviewed','linked final price relationship validated');
$paired=$submit($linked,['execution'=>'immediate']);PriceUpdates::work($paired['id']);$fresh=Writer::fresh($p->get_id());check($fresh->get_regular_price()==='700'&&$fresh->get_sale_price()==='600','linked regular and sale commit together');
$paired=result(PriceUpdates::detail($paired['id']));
$rollbackInput=['version'=>(int)$paired['version'],'operation_id'=>wp_generate_uuid4(),'items'=>[$paired['items'][0]['operation_id']],'execution'=>'immediate','reason'=>'test rollback'];
$preview=result(PriceUpdates::replacement($paired['id'],$rollbackInput,'rollback',false));$rollback=result(PriceUpdates::replacement($paired['id'],$rollbackInput+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'rollback',true));PriceUpdates::work($rollback['id']);
$fresh=Writer::fresh($p->get_id());check($fresh->get_regular_price()==='1000'&&$fresh->get_sale_price()==='800','linked rollback creates compensation');
$p=$make();$p->set_sale_price('800');$p->save();$row=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'800','kind'=>'fixed'],[],0);
$remove=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>1,'mode'=>'permanent','name'=>'Remove','state'=>'review','rows'=>[$row]];
AIPrices::edit($remove,0,['product'=>$p->get_id(),'price'=>'','remove_sale'=>true,'review'=>true]);$removal=$submit($remove,['execution'=>'immediate']);PriceUpdates::work($removal['id']);check(Writer::fresh($p->get_id())->get_sale_price()==='','explicit sale removal preserves null semantics');
$p=$make();$late=$submit($draft($p,'regular','1150'),$scheduled);$GLOBALS['price_test_time_offset']=2000;PriceUpdates::work($late['id']);$GLOBALS['price_test_time_offset']=0;
check(Writer::fresh($p->get_id())->get_regular_price()==='1000'&&result(PriceUpdates::detail($late['id']))['state']==='needs_review','late execution beyond grace blocked');
$staffId=wp_insert_user(['user_login'=>'price-staff-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(),'role'=>'subscriber']);$staff=get_userdata($staffId);$staff->add_cap(PriceAccess::PREPARE);
$p=$make();wp_update_post(['ID'=>$p->get_id(),'post_author'=>$staffId]);wp_set_current_user($staffId);
check(PriceAccess::prepare()&&!PriceAccess::manage(),'staff capability cannot manage prices');
$staffDraft=$draft($p,'regular','1300');$staffJob=$submit($staffDraft,['execution'=>'immediate']);check($staffJob['state']==='pending_approval'&&Writer::fresh($p->get_id())->get_regular_price()==='1000','staff submission reserves no mutation');
check(is_wp_error(PriceUpdates::cancel($staffJob['id'],['version'=>1,'reason'=>'denied'])),'staff cancel denied');
check(is_wp_error(PriceUpdates::decide($staffJob['id'],['version'=>1,'confirmed'=>true],'approve')),'staff approve denied');
check(is_wp_error(PriceUpdates::saveRules(PriceUpdates::rules())),'staff rule mutation denied');
check(is_wp_error(PriceUpdates::retrySync($staffJob['id']))&&is_wp_error(PriceUpdates::replacement($staffJob['id'],[],'rollback',false)),'staff sync retry and rollback denied');
wp_set_current_user(1);$approval=result(PriceUpdates::decide($staffJob['id'],['version'=>1,'hash'=>$staffJob['snapshot_hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'approve'));
PriceUpdates::work($approval['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1300','admin approval executes staff revision');
$managerId=wp_insert_user(['user_login'=>'price-manager-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(),'role'=>'shop_manager']);wp_set_current_user($managerId);check(PriceAccess::manage(),'manager and administrator share module management');wp_set_current_user(1);
$p=$make();$order=wc_create_order();$order->add_product($p,2);$order->calculate_totals();$orderId=$order->get_id();$originalTotal=$order->get_total();
$saleDraft=$draft($p,'permanent','750');$sale=$submit($saleDraft,$scheduled);check((bool)as_next_scheduled_action('sdd_price_update_execute',[$sale['id']],'sdd-price'),'durable Action Scheduler request registered');
try{$p->set_regular_price('900');$p->save();throw new RuntimeException('native price guard did not reject');}catch(WC_Data_Exception $e){check($e->getErrorCode()==='price_update_conflict','native WooCommerce price write blocked during active reservation');}
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($sale['id']);$GLOBALS['price_test_time_offset']=0;
check(Writer::fresh($p->get_id())->get_sale_price()==='750'&&!Writer::fresh($p->get_id())->get_date_on_sale_to(),'permanent scheduled activates with no expiration');
check(wc_get_order($orderId)->get_total()===$originalTotal,'historical order amount remains unchanged');
$p=$make();$first=$submit($draft($p,'regular','1150'),$scheduled);$second=$submit($draft($p,'regular','1400'),$nextInput);
check(is_wp_error(PriceUpdates::cancel($first['id'],['version'=>1,'reason'=>'test dependencies','confirmed'=>true])),'cancel with downstream requires explicit acknowledgement');
result(PriceUpdates::cancel($first['id'],['version'=>1,'reason'=>'test dependencies','confirmed'=>true,'invalidate_ack'=>true]));
check(result(PriceUpdates::detail($second['id']))['state']==='needs_review','downstream approval invalidated on cancellation');
$p=$make();$original=$submit($draft($p,'regular','1150'),$scheduled);$replan=['version'=>1,'operation_id'=>wp_generate_uuid4(),'items'=>[$original['items'][0]['operation_id']],'reason'=>'test reschedule']+$nextInput;
$prev=result(PriceUpdates::replacement($original['id'],$replan,'reschedule',false));$changed=result(PriceUpdates::replacement($original['id'],$replan+['hash'=>$prev['hash'],'confirmed'=>true,'warning_ack'=>true],'reschedule',true));
check(result(PriceUpdates::detail($original['id']))['state']==='superseded'&&$changed['state']==='scheduled','reschedule atomically supersedes reviewed predecessor');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($original['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1000','superseded schedule does not apply');
$GLOBALS['price_test_time_offset']=480;PriceUpdates::work($changed['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1150','new schedule applies');$GLOBALS['price_test_time_offset']=0;
$p=$make();$stale=$submit($draft($p,'regular','1300'),$scheduled);update_post_meta($p->get_id(),'_regular_price','950');update_post_meta($p->get_id(),'_price','950');
PriceUpdates::preflight($stale['id']);check(result(PriceUpdates::detail($stale['id']))['state']==='needs_review'&&Writer::fresh($p->get_id())->get_regular_price()==='950','external price change detected in preflight, no overwrite');
$report=result(PriceUpdates::report($changed['id']));check(str_contains($report['csv'],'1150')&&str_ends_with($report['filename'],'.csv'),'authorized real report');
check(is_wp_error(PriceUpdates::cancel($changed['id'],['version'=>1,'confirmed'=>true,'reason'=>'already applied'])),'cannot cancel committed job');
$p=$make();$earlier=$submit($draft($p,'regular','1500'),$scheduled);
$row=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1100','kind'=>'fixed'],[],0);
$combined=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Merged timestamp','mode'=>'permanent','actor'=>1,'state'=>'review','rows'=>[$row]];
AIPrices::edit($combined,0,['product'=>$p->get_id(),'price'=>'1100','review'=>true,'scheduled_review'=>true]);check($combined['rows'][0]['state']==='reviewed','deferred validation of schedule-specific relationship');
$combinedPreview=result(PriceUpdates::preview($combined,$scheduled));check($combinedPreview['items'][0]['same_time_partner']['job_id']===$earlier['id']&&$combinedPreview['items'][0]['target']['regular_price']==='1500','opposite price types at same time propose one atomic pair');
$combinedInput=$scheduled+['hash'=>$combinedPreview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true];
check(is_wp_error(PriceUpdates::submit($combined,$combinedInput)),'explicit merge acknowledgement required');
$combinedJob=result(PriceUpdates::submit($combined,$combinedInput+['merge_ack'=>true]));check(result(PriceUpdates::detail($earlier['id']))['state']==='superseded','prior approval preserved and superseded atomically');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($earlier['id']);PriceUpdates::work($combinedJob['id']);$GLOBALS['price_test_time_offset']=0;
$fresh=Writer::fresh($p->get_id());check($fresh->get_regular_price()==='1500'&&$fresh->get_sale_price()==='1100','same instant regular and permanent price publish together');
$oldRules=get_option('sdd_price_update_rules');$oldTax=get_option('woocommerce_prices_include_tax');$oldCogs=get_option('woocommerce_feature_cost_of_goods_sold_enabled');$oldCalcTax=get_option('woocommerce_calc_taxes');$fixtureRate=0;$fixtureTaxClass='';
try {
    update_option('woocommerce_feature_cost_of_goods_sold_enabled','yes');update_option('woocommerce_prices_include_tax','no');
    $rules=PriceUpdates::rules();$rules=result(PriceUpdates::saveRules(array_replace($rules,['cost_basis_confirmed'=>true,'missing_cost'=>'allow','below_cost'=>'warning','warning_percent'=>30])));
    $p=$make();update_post_meta($p->get_id(),'_cogs_total_value','850.50');
    $costDraft=$draft($p,'permanent','800');$costPreview=result(PriceUpdates::preview($costDraft,['execution'=>'immediate']));
    check($costPreview['items'][0]['margin']['cost']==='850.50'&&$costPreview['items'][0]['margin']['after']==='-50.50'&&!empty($costPreview['items'][0]['warning']['below_cost']),'real cost precision, negative margin and warning');
    $input=['execution'=>'immediate','hash'=>$costPreview['hash'],'confirmed'=>true];check(is_wp_error(PriceUpdates::submit($costDraft,$input)),'warning requires manager acknowledgement');
    $fixtureTaxClass='sdd-qa-'.substr(wp_generate_uuid4(),0,8);result(WC_Tax::create_tax_class($fixtureTaxClass,$fixtureTaxClass));
    $fixtureRate=WC_Tax::_insert_tax_rate(['tax_rate_country'=>WC()->countries->get_base_country(),'tax_rate_state'=>'','tax_rate'=>'7.0000','tax_rate_name'=>'Fixture VAT','tax_rate_priority'=>1,'tax_rate_compound'=>0,'tax_rate_shipping'=>0,'tax_rate_order'=>1,'tax_rate_class'=>$fixtureTaxClass]);
    update_option('woocommerce_calc_taxes','yes');update_option('woocommerce_prices_include_tax','yes');
    $taxProduct=$make();$taxProduct->set_regular_price('1070');$taxProduct->set_tax_status('taxable');$taxProduct->set_tax_class($fixtureTaxClass);$taxProduct->save();update_post_meta($taxProduct->get_id(),'_cogs_total_value','850.50');
    $taxDraft=$draft($taxProduct,'regular','1177');$taxPreview=result(PriceUpdates::preview($taxDraft,['execution'=>'immediate']));check($taxPreview['items'][0]['margin']['before']==='149.50'&&$taxPreview['items'][0]['margin']['after']==='249.50','single real WooCommerce VAT rate converted to exact net margin');
    update_option('woocommerce_prices_include_tax','no');
    $missing=$make();$missingDraft=$draft($missing,'regular','1200');$missingPreview=result(PriceUpdates::preview($missingDraft,['execution'=>'immediate']));check($missingPreview['items'][0]['margin']===null,'missing cost does not become zero');
    wp_update_post(['ID'=>$p->get_id(),'post_author'=>$staffId]);wp_set_current_user($staffId);$staffCost=$draft($p,'permanent','800');$staffPreview=result(PriceUpdates::publicPreview($staffCost,['execution'=>'immediate']));check(!array_key_exists('margin',$staffPreview['items'][0]),'staff margin data withheld despite underlying cost');wp_set_current_user(1);
    $p=$make();$ruleBound=$submit($draft($p,'regular','1200'),$scheduled);$rules=result(PriceUpdates::saveRules(array_replace($rules,['warning_percent'=>31])));
    $GLOBALS['price_test_time_offset']=240;PriceUpdates::work($ruleBound['id']);$GLOBALS['price_test_time_offset']=0;
    check(result(PriceUpdates::detail($ruleBound['id']))['state']==='needs_review'&&Writer::fresh($p->get_id())->get_regular_price()==='1000','policy version change invalidates prior approval');
} finally {
    wp_set_current_user(1);if($fixtureRate)WC_Tax::_delete_tax_rate($fixtureRate);if($fixtureTaxClass)WC_Tax::delete_tax_class_by('slug',$fixtureTaxClass);
    foreach(['sdd_price_update_rules'=>$oldRules,'woocommerce_prices_include_tax'=>$oldTax,'woocommerce_feature_cost_of_goods_sold_enabled'=>$oldCogs,'woocommerce_calc_taxes'=>$oldCalcTax] as $key=>$value) {if($value===false)delete_option($key);else update_option($key,$value);}
}
$oldControls=get_option('sdd_price_update_controls');
try {
    $p=$make();$paused=$submit($draft($p,'regular','1190'),$scheduled);
    $controls=PriceUpdates::controls();$controls=result(PriceUpdates::saveControls(array_replace($controls,['accept_new'=>false,'execute'=>false])));
    $GLOBALS['price_test_time_offset']=240;PriceUpdates::work($paused['id']);
    check(Writer::fresh($p->get_id())->get_regular_price()==='1000'&&result(PriceUpdates::detail($paused['id']))['state']==='scheduled','pause preserves approved price intent without activation');
    result(PriceUpdates::saveControls(array_replace($controls,['accept_new'=>true,'execute'=>true])));PriceUpdates::work($paused['id']);
    check(Writer::fresh($p->get_id())->get_regular_price()==='1190','resume executes still-valid approved intent');$GLOBALS['price_test_time_offset']=0;
} finally { $GLOBALS['price_test_time_offset']=0;if($oldControls===false)delete_option('sdd_price_update_controls');else update_option('sdd_price_update_controls',$oldControls); }
wp_set_current_user($managerId);
$p=$make();$managerRegular=$submit($draft($p,'regular','1120'),['execution'=>'immediate']);PriceUpdates::work($managerRegular['id']);check(Writer::fresh($p->get_id())->get_regular_price()==='1120','Manager regular immediate');
$p=$make();$managerSale=$submit($draft($p,'permanent','820'),['execution'=>'immediate']);PriceUpdates::work($managerSale['id']);check(Writer::fresh($p->get_id())->get_sale_price()==='820','Manager permanent immediate');
$p=$make();$revoke=$submit($draft($p,'regular','1170'),$scheduled);wp_set_current_user(1);(new WP_User($managerId))->set_role('subscriber');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($revoke['id']);$GLOBALS['price_test_time_offset']=0;
check(Writer::fresh($p->get_id())->get_regular_price()==='1000'&&result(PriceUpdates::detail($revoke['id']))['state']==='needs_review','approval authority revoked before execution blocks price');(new WP_User($managerId))->set_role('shop_manager');
$p=$make();wp_update_post(['ID'=>$p->get_id(),'post_author'=>$staffId]);wp_set_current_user($staffId);$staffSale=$submit($draft($p,'permanent','810'),$scheduled);check($staffSale['state']==='pending_approval','Staff permanent scheduled submission pending');
wp_set_current_user($managerId);$managerApproval=result(PriceUpdates::decide($staffSale['id'],['version'=>1,'hash'=>$staffSale['snapshot_hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'approve'));PriceUpdates::work($managerApproval['id']);check(Writer::fresh($p->get_id())->get_sale_price()==='','approved sale unchanged before due');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($managerApproval['id']);$GLOBALS['price_test_time_offset']=0;check(Writer::fresh($p->get_id())->get_sale_price()==='810','Manager approves Staff permanent scheduled intent');wp_set_current_user(1);
$p=$make();$q=$make();$mixed=$draft($p,'regular','1150');$other=$draft($q,'regular','1150');$mixed['rows'][]=$other['rows'][0];$mixedJob=$submit($mixed,$scheduled);wp_delete_post($p->get_id(),true);
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($mixedJob['id']);$GLOBALS['price_test_time_offset']=0;
$mixedResult=result(PriceUpdates::detail($mixedJob['id']));check($mixedResult['state']==='partial_success'&&($mixedResult['counts']['blocked']??0)===1&&($mixedResult['counts']['applied']??0)===1&&Writer::fresh($q->get_id())->get_regular_price()==='1150','deleted product blocked while independent item succeeds');
$p=$make();$aba=$submit($draft($p,'regular','1200'),['execution'=>'immediate']);PriceUpdates::work($aba['id']);$aba=result(PriceUpdates::detail($aba['id']));
$changed=Writer::fresh($p->get_id());$changed->set_regular_price('1300');$changed->save();$changed=Writer::fresh($p->get_id());$changed->set_regular_price('1200');$changed->save();
$rollbackInput=['version'=>(int)$aba['version'],'operation_id'=>wp_generate_uuid4(),'items'=>[$aba['items'][0]['operation_id']],'execution'=>'immediate','reason'=>'later version'];
check(is_wp_error(PriceUpdates::replacement($aba['id'],$rollbackInput,'rollback',false)),'ABA price change invalidates rollback despite same amount');
$p=$make();$original=$submit($draft($p,'regular','1140'),$scheduled);
$amendInput=['version'=>1,'operation_id'=>wp_generate_uuid4(),'items'=>[$original['items'][0]['operation_id']],'changes'=>[$original['items'][0]['operation_id']=>['price'=>'1270','remove_sale'=>false]],'reason'=>'Correct approved price']+$scheduled;
$amendPreview=result(PriceUpdates::replacement($original['id'],$amendInput,'amend',false));check(result(PriceUpdates::detail($original['id']))['state']==='scheduled'&&$amendPreview['items'][0]['target']['regular_price']==='1270','approved amendment preview leaves original schedule active');
$amended=result(PriceUpdates::replacement($original['id'],$amendInput+['hash'=>$amendPreview['hash'],'confirmed'=>true,'warning_ack'=>true],'amend',true));check(result(PriceUpdates::detail($original['id']))['state']==='superseded','approved price amendment creates new authorized version');
$GLOBALS['price_test_time_offset']=240;PriceUpdates::work($amended['id']);$GLOBALS['price_test_time_offset']=0;check(Writer::fresh($p->get_id())->get_regular_price()==='1270','amended approved intent executes');
foreach ([['regular','scheduled','1180'],['permanent','immediate','790']] as [$type,$mode,$price]) {
    $p=$make();wp_update_post(['ID'=>$p->get_id(),'post_author'=>$staffId]);wp_set_current_user($staffId);
    $staffDraft=$draft($p,$type,$price);$input=$mode==='scheduled'?$scheduled:['execution'=>'immediate'];$pending=$submit($staffDraft,$input);
    check($pending['state']==='pending_approval'&&Writer::fresh($p->get_id())->get_price()==='1000','Staff '.$type.' '.$mode.' no mutation before approval');
    wp_set_current_user(1);$approved=result(PriceUpdates::decide($pending['id'],['version'=>1,'hash'=>$pending['snapshot_hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'approve'));
    if($mode==='scheduled')$GLOBALS['price_test_time_offset']=240;
    PriceUpdates::work($approved['id']);$GLOBALS['price_test_time_offset']=0;
    check(Writer::fresh($p->get_id())->get_price()===$price,'Staff '.$type.' '.$mode.' approval executes');
}
$notificationRules=get_option('sdd_price_update_rules');
try {
    result(PriceUpdates::saveRules(array_replace(PriceUpdates::rules(),['email_notifications'=>true])));
    $p=$make();$mailJob=$submit($draft($p,'regular','1210'),['execution'=>'immediate']);PriceUpdates::work($mailJob['id']);
    $mailCalls=0;$mailSuccess=static function($pre,$attributes)use(&$mailCalls,$mailJob){
        if (str_contains($attributes['message']??'',$mailJob['id'])) $mailCalls++;
        return true;
    };add_filter('pre_wp_mail',$mailSuccess,10,2);
    try {PriceUpdates::deliverNotifications();$sent=$mailCalls;PriceUpdates::deliverNotifications();} finally {remove_filter('pre_wp_mail',$mailSuccess);}
    check($sent===2&&$mailCalls===$sent,'email lifecycle deliveries deduplicated per audit event and recipient');
    check(in_array($mailJob['id'],array_column(PriceUpdates::notifications()['items'],'job_id'),true),'in-app lifecycle notice visible in authorized scope');
    $p=$make();$failureJob=$submit($draft($p,'regular','1210'),['execution'=>'immediate']);PriceUpdates::work($failureJob['id']);
    $mailFailure=static fn()=>false;add_filter('pre_wp_mail',$mailFailure);
    try {PriceUpdates::deliverNotifications();} finally {remove_filter('pre_wp_mail',$mailFailure);}
    global $wpdb;$queued=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$wpdb->prefix."sdd_price_notifications WHERE job_id=%s AND status='pending' AND attempts=1",$failureJob['id']));
    check($queued===2&&Writer::fresh($p->get_id())->get_regular_price()==='1210','failed notification retained for retry without reversing committed price');
} finally {if($notificationRules===false)delete_option('sdd_price_update_rules');else update_option('sdd_price_update_rules',$notificationRules);}
}
