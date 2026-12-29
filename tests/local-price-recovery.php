<?php
declare(strict_types=1);
use SDD\{AIImport,AIPrices,Policy,PriceUpdates,Schema,Writer};
if (wp_get_environment_type()!=='local'||DB_NAME!=='sdd_recovery_qa'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Dedicated disposable recovery fixture only');
wp_set_current_user(1);AIImport::install();Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
function requireResult($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_message());return $value;}
function assertRecovery(bool $value,string $label):void {if(!$value)throw new RuntimeException($label);echo 'PASS '.$label.PHP_EOL;}
foreach(['dml','after_commit'] as $point){
    global $wpdb;
    $p=new WC_Product_Simple();$p->set_name('Price recovery fixture');$p->set_sku('recovery-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->save();$id=$p->get_id();
    $row=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0);$draft=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Recovery QA','state'=>'review','actor'=>1,'mode'=>'regular','rows'=>[$row]];
    AIPrices::edit($draft,0,['product'=>$id,'price'=>'1200','review'=>true]);
    $input=['execution'=>'immediate'];$preview=requireResult(PriceUpdates::preview($draft,$input));$job=requireResult(PriceUpdates::submit($draft,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true]));
    $original=(int)$wpdb->get_var('SELECT CONNECTION_ID()');$killer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$commits=0;$killed=false;
    $interrupt=static function(string $sql)use($point,$original,$killer,&$commits,&$killed):string {
        if($sql==='COMMIT')$commits++;
        $boundary=$point==='after_commit'?($sql==='SELECT CONNECTION_ID()'&&$commits===2):($commits===1&&str_starts_with($sql,'UPDATE `'.$GLOBALS['wpdb']->postmeta.'`')&&str_contains($sql,"'_regular_price'"));
        if(!$killed&&$boundary){$killed=$killer->query('KILL CONNECTION '.$original)!==false;}
        return $sql;
    };
    add_filter('query',$interrupt);
    try {PriceUpdates::work($job['id']);} finally {remove_filter('query',$interrupt);$killer->close();}
    assertRecovery($killed,'injected isolated connection loss '.$point);
    PriceUpdates::work($job['id']);$current=requireResult(PriceUpdates::detail($job['id']));
    if($point==='after_commit'){
        $events=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Schema::table('events').' WHERE operation_id=%s AND field=%s',$current['items'][0]['operation_id'],'regular_price'));
        assertRecovery(Writer::fresh($id)->get_regular_price()==='1200'&&($current['counts']['applied']??0)===1&&$events===1,'committed receipt recovered without duplicate');
    } else {
        assertRecovery(Writer::fresh($id)->get_regular_price()==='1000'&&$current['state']==='needs_review','uncommitted result requires review');
        $fixed=requireResult(PriceUpdates::reconcile($job['id'],['version'=>(int)$current['version'],'confirmed'=>true,'reason'=>'Isolated fixture recovery']));
        assertRecovery($fixed['items'][0]['state']==='blocked'&&Writer::fresh($id)->get_regular_price()==='1000','old unknown operation fenced without price mutation');
    }
}
