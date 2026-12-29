<?php
namespace SDD { function time():int { return \time()+($GLOBALS['price_load_clock']??0); } }
namespace {
use SDD\{AIImport,AIPrices,Policy,PriceUpdates,Writer};
if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Disposable offline sdd_test only');
wp_set_current_user(1);AIImport::install();Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);
update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
$quantity=(int)(getenv('SDD_PRICE_LOAD_ROWS')?:500);if($quantity<1||$quantity>500)throw new RuntimeException('Test range 1–500');
$coordination=getenv('SDD_PRICE_LOAD_COORDINATION')?:'';
if ($coordination!==''&&!is_dir($coordination)) throw new RuntimeException('Use an existing temporary fixture directory');
$runId=wp_generate_uuid4();$jobs=[];$products=[];$setup=microtime(true);$batchSize=100;$planning=0;
$effective=(new DateTimeImmutable('tomorrow',new DateTimeZone('Asia/Bangkok')))->format('Y-m-d\TH:i');
for($n=0;$n<$quantity;$n+=$batchSize){
    $draft=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Load fixture '.$runId,'mode'=>'regular','actor'=>1,'state'=>'review','rows'=>[]];
    for($i=$n;$i<min($n+$batchSize,$quantity);$i++){
        $product=new WC_Product_Simple();$product->set_name('Price Load '.$runId.' '.$i);$product->set_sku('load-'.$runId.'-'.$i);$product->set_regular_price('1000');$product->set_virtual(true);$product->set_tax_status('none');$product->save();$id=$product->get_id();$products[]=$id;
        $draft['rows'][]=AIPrices::row(['sku'=>$product->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0);
    }
    foreach($draft['rows'] as $i=>$row){AIPrices::edit($draft,$i,['product'=>$row['product']['id'],'price'=>'1200','review'=>true]);if($draft['rows'][$i]['state']!=='reviewed')throw new RuntimeException($draft['rows'][$i]['error']);}
    $begin=microtime(true);$input=['execution'=>'scheduled','datetime'=>$effective];$preview=PriceUpdates::preview($draft,$input);if(is_wp_error($preview))throw new RuntimeException($preview->get_error_message());
    $job=PriceUpdates::submit($draft,$input+['hash'=>$preview['hash'],'confirmed'=>true,'exclude_ack'=>true,'warning_ack'=>true]);if(is_wp_error($job))throw new RuntimeException($job->get_error_message());
    $jobs[]=$job['id'];$planning+=microtime(true)-$begin;
}
foreach($products as $id)if(Writer::fresh($id)->get_regular_price()!=='1000')throw new RuntimeException('Early publish');
echo 'Prepared '.count($products).' actual products across '.count($jobs).' jobs; setup seconds '.round(microtime(true)-$setup,2).'; preview/approve seconds '.round($planning,2).PHP_EOL;
if ($coordination!=='') {
    file_put_contents($coordination.'/products.tmp',wp_json_encode($products));
    rename($coordination.'/products.tmp',$coordination.'/products.json');
    $wait=microtime(true)+20;
    while (!is_file($coordination.'/checkout-ready')&&microtime(true)<$wait) usleep(100000);
    if (!is_file($coordination.'/checkout-ready')) throw new RuntimeException('Concurrent checkout did not start');
}
$GLOBALS['price_load_clock']=strtotime($effective.'+07:00')-time();$start=microtime(true);$passes=0;$left=$jobs;
while($left&&microtime(true)-$start<180){
    $passes++;$remaining=[];
    foreach($left as $id){PriceUpdates::work($id);$job=PriceUpdates::detail($id);if(is_wp_error($job))throw new RuntimeException($job->get_error_message());if($job['state']==='processing'||$job['state']==='scheduled')$remaining[]=$id;elseif(($job['counts']['applied']??0)!==count($job['items']))throw new RuntimeException('Unexpected outcome '.$id.' '.$job['state']);}
    $left=$remaining;
}
$elapsed=microtime(true)-$start;
if($left)throw new RuntimeException('Workload exceeded 180 seconds');
foreach($products as $id)if(Writer::fresh($id)->get_regular_price()!=='1200')throw new RuntimeException('Missing price commit');
echo 'PASS canonical commits '.count($products).' across '.count($jobs).' jobs, direct worker cycles '.$passes.', seconds '.round($elapsed,2).PHP_EOL;
if ($coordination!=='') file_put_contents($coordination.'/price-load-complete',(string)$elapsed);
echo 'Local canonical worker measurement; external propagation and production-like SLA require staging.' . PHP_EOL;
}
