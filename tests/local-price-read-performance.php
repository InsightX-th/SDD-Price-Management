<?php
use SDD\{PriceUpdates,AIPrices,Policy,Writer};
if(!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL)throw new RuntimeException('Disposable offline sdd_test only');
$directory=getenv('SDD_PRICE_LOAD_COORDINATION')?:'';
if(!$directory||!is_file($directory.'/products.json'))throw new RuntimeException('Supply completed 500-row Local load coordination directory');
$products=json_decode(file_get_contents($directory.'/products.json'),true,512,JSON_THROW_ON_ERROR);
if(count($products)!==500)throw new RuntimeException('Expected 500 real products');
wp_set_current_user(1);Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
function perfValue($result){if(is_wp_error($result))throw new RuntimeException($result->get_error_message());return $result;}
$draft=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Single 500-row acceptance','mode'=>'regular','actor'=>1,'state'=>'review','rows'=>[]];
$current=getenv('SDD_PRICE_LOAD_CURRENT')?:'1200';$target=getenv('SDD_PRICE_LOAD_TARGET')?:'1300';
if(!Policy::integer($current)||!Policy::integer($target)||$current===$target)throw new RuntimeException('Invalid fixture price values');
foreach($products as $id){
    $p=Writer::fresh($id);
    if(!$p||$p->get_regular_price()!==$current)throw new RuntimeException('Load fixture canonical price incorrect');
    $draft['rows'][]=AIPrices::row(['sku'=>$p->get_sku(),'price'=>$target,'kind'=>'fixed'],[],0);
}
foreach($draft['rows'] as $index=>$row){
    AIPrices::edit($draft,$index,['product'=>$row['product']['id'],'price'=>$target,'review'=>true]);
    if($draft['rows'][$index]['state']!=='reviewed')throw new RuntimeException('Maximum reviewed row rejected');
}
$input=['execution'=>'immediate'];
$start=microtime(true);$preview=perfValue(PriceUpdates::preview($draft,$input));
$previewTime=microtime(true)-$start;
$start=microtime(true);$job=perfValue(PriceUpdates::submit($draft,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true]));
$submitTime=microtime(true)-$start;
if(count($job['items'])!==500)throw new RuntimeException('Single batch lost rows');
echo 'PASS single maximum 500-row preview and approved reservation; preview '.round($previewTime,2).'s, submit '.round($submitTime,2).'s'.PHP_EOL;
$list=[];$detail=[];
for($i=0;$i<12;$i++){
    wp_cache_flush_runtime();$r=new WP_REST_Request('GET','/sdd/v1/ai/price-jobs');$r->set_query_params(['page'=>'1']);
    $start=microtime(true);$page=perfValue(PriceUpdates::listing($r));$list[]=(microtime(true)-$start)*1000;
    if(!$page['items'])throw new RuntimeException('List is empty');
    wp_cache_flush_runtime();$start=microtime(true);$loaded=perfValue(PriceUpdates::detail($job['id']));$detail[]=(microtime(true)-$start)*1000;
    if(count($loaded['items'])!==500)throw new RuntimeException('Detail is incomplete');
}
sort($list);sort($detail);
echo 'Local cold runtime reads (12 samples each) p95 paginated list '.round($list[(int)ceil(count($list)*.95)-1],1).'ms; 500-row detail '.round($detail[(int)ceil(count($detail)*.95)-1],1).'ms'.PHP_EOL;
$start=microtime(true);$passes=0;global $wpdb;
do {
    PriceUpdates::work($job['id']);
    // Measure the worker itself rather than repeatedly loading 500 rendered detail rows.
    $state=$wpdb->get_var($wpdb->prepare('SELECT state FROM '.$wpdb->prefix.'sdd_price_jobs WHERE id=%s',$job['id']));
    $passes++;
    if(microtime(true)-$start>180)throw new RuntimeException('Single maximum worker exceeded 180s');
} while(in_array($state,['scheduled','processing'],true));
$elapsed=microtime(true)-$start;
$loaded=perfValue(PriceUpdates::detail($job['id']));
if($loaded['state']!=='completed'||($loaded['counts']['applied']??0)!==500)throw new RuntimeException('Single maximum batch failed');
foreach($products as $id)if(Writer::fresh($id)->get_regular_price()!==$target)throw new RuntimeException('Single maximum batch canonical price mismatch');
echo 'PASS single 500-row batch applied all products; worker cycles '.$passes.', seconds '.round($elapsed,2).PHP_EOL;
