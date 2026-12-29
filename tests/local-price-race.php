<?php
use SDD\{AIImport,AIPrices,Policy,PriceUpdates,Writer};
if(!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_recovery_qa'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL)throw new RuntimeException('Dedicated recovery fixture only');
function approved($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_message());return $value;}
$phase=getenv('SDD_RACE_PHASE');wp_set_current_user(1);AIImport::install();
if($phase==='prepare'){
    Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
    $manager=wp_insert_user(['user_login'=>'race-manager-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(),'role'=>'shop_manager']);
    $make=static function(){$p=new WC_Product_Simple();$p->set_name('Race fixture');$p->set_sku('race-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->save();return $p;};
    $draft=static function($p,$price){$data=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>get_current_user_id(),'mode'=>'regular','state'=>'review','name'=>'Race','rows'=>[AIPrices::row(['sku'=>$p->get_sku(),'price'=>$price,'kind'=>'fixed'],[],0)]];AIPrices::edit($data,0,['product'=>$p->get_id(),'price'=>$price,'review'=>true]);return $data;};
    $p=$make();$date=(new DateTimeImmutable('@'.(time()+300)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i');$schedule=['execution'=>'scheduled','datetime'=>$date];$cases=[];
    foreach(['a'=>1,'b'=>$manager] as $name=>$actor){wp_set_current_user($actor);$d=$draft($p,$name==='a'?'1150':'1250');$preview=approved(PriceUpdates::preview($d,$schedule));$cases[$name]=['draft'=>$d,'input'=>$schedule+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true]];}
    wp_set_current_user(1);$q=$make();$d=$draft($q,'1200');$immediate=['execution'=>'immediate'];$preview=approved(PriceUpdates::preview($d,$immediate));$raceJob=approved(PriceUpdates::submit($d,$immediate+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true]));
    update_option('sdd_price_race_fixture',['cases'=>$cases,'product'=>$p->get_id(),'worker_product'=>$q->get_id(),'worker_job'=>$raceJob['id']],false);echo 'Race fixture prepared'.PHP_EOL;
} elseif(in_array($phase,['a','b'],true)){
    $fixture=get_option('sdd_price_race_fixture');$case=$fixture['cases'][$phase];wp_set_current_user($case['draft']['actor']);
    $result=PriceUpdates::submit($case['draft'],$case['input']);update_option('sdd_price_race_result_'.$phase,is_wp_error($result)?['error'=>$result->get_error_code()]:['job'=>$result['id']],false);
    if($phase==='a')PriceUpdates::work($fixture['worker_job']);else {$cancel=PriceUpdates::cancel($fixture['worker_job'],['version'=>1,'confirmed'=>true,'reason'=>'Cancel versus claim fixture']);echo is_wp_error($cancel)?'Cancel lost':'Cancel won';}
} elseif($phase==='verify'){
    global $wpdb;$fixture=get_option('sdd_price_race_fixture');$a=get_option('sdd_price_race_result_a');$b=get_option('sdd_price_race_result_b');
    if((int)isset($a['job'])+(int)isset($b['job'])!==1)throw new RuntimeException('Competing confirmations did not yield exactly one winner');
    $count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$wpdb->prefix.'sdd_price_items WHERE product_id=%d AND reserved=1',$fixture['product']));
    if($count!==1)throw new RuntimeException('Active reservation uniqueness violated');echo 'PASS competing managers create one active reservation'.PHP_EOL;
    $job=approved(PriceUpdates::detail($fixture['worker_job']));if(in_array($job['state'],['scheduled','processing'],true)){PriceUpdates::work($job['id']);$job=approved(PriceUpdates::detail($job['id']));}
    $price=Writer::fresh($fixture['worker_product'])->get_regular_price();if(!($job['state']==='cancelled'&&$price==='1000'||$job['state']==='completed'&&$price==='1200'))throw new RuntimeException('Cancel/claim state inconsistent');
    echo 'PASS cancel versus worker produces one consistent terminal outcome: '.$job['state'].PHP_EOL;
    $winner=$a['job']??$b['job'];$scheduled=approved(PriceUpdates::detail($winner));approved(PriceUpdates::cancel($winner,['version'=>(int)$scheduled['version'],'confirmed'=>true,'reason'=>'Test cleanup']));
} else throw new RuntimeException('Use prepare, a, b, or verify');
