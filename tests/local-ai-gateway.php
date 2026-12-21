<?php
use SDD\{AIGateway,AIImport,AIClient,Policy,Writer};
if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!defined('DISABLE_WP_CRON')||!DISABLE_WP_CRON||!defined('WP_HTTP_BLOCK_EXTERNAL')||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Disposable offline sdd_test only');
global $wpdb;
wp_set_current_user(1);
Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);
AIImport::install();
$ok=static function($v,$name){if(!$v)throw new RuntimeException($name);echo "PASS $name\n";};
$admin=static function(string $action,array $data=[]){
    wp_set_current_user(1);
    $r=new WP_REST_Request('POST','/sdd/v1/ai/gateway/'.$action);
    $r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($data));
    $out=AIGateway::admin($action,$r);
    if(is_wp_error($out))throw new RuntimeException($out->get_error_message());
    return $out->get_data();
};
$remote=static function(string $action,array $data=[],string $token='',bool $denied=false){
    wp_set_current_user(0);
    $r=new WP_REST_Request('POST','/sdd/v1/ai/gateway/'.$action);
    $r->set_header('Content-Type','application/json');
    if($token!=='')$r->set_header('X-SDD-Gateway-Token',$token);
    $r->set_body(wp_json_encode($data));
    $response=rest_do_request($r);
    if($denied)return $response->get_status()>=400;
    if($response->get_status()!==200)throw new RuntimeException($action.' failed: '.wp_json_encode($response->get_data()));
    return $response->get_data();
};
$admin('revoke');
$settings=AIClient::save(['transport'=>'gateway','enabled'=>true,'model'=>'fixture','ocr'=>true,'temperature'=>0.1,'timeout'=>120]);
$ok($settings['transport']==='gateway','Gateway mode selectable without direct API key');
$ok($remote('claim',[],'',true),'unauthenticated claim denied');
$code=$admin('code')['code'];
$ok($remote('pair',['code'=>'wrong','protocol'=>1],'',true),'invalid pairing code denied');
$pair=$remote('pair',['code'=>$code,'protocol'=>1,'name'=>'Fixture Mac','version'=>'0.8.1-rc.1']);
$token=$pair['token'];
$ok($remote('pair',['code'=>$code,'protocol'=>1],'',true),'pairing code single use');
$device=get_option('sdd_ai_gateway_device');
$ok(!str_contains(wp_json_encode($device),$token),'device stores token hash only');
$config=wp_generate_uuid4();
$heartbeat=['protocol'=>1,'config'=>$config,'ai'=>true,'paused'=>false];
$remote('heartbeat',$heartbeat,$token);
$ok(AIGateway::status()['online']&&AIGateway::status()['ready'],'heartbeat establishes ready state');

$test=$admin('test',['test'=>'connection']);
$task=$remote('claim',[],$token)['task'];
$ok($task['id']===$test['id']&&$task['request']['operation']==='models','asynchronous model discovery');
$ok($remote('claim',[],$token)['task']===null,'maximum one active lease');
$identity=['id'=>$task['id'],'lease'=>$task['lease']];
$ok(!$remote('complete',['id'=>$identity['id'],'lease'=>str_repeat('a',64),'status'=>200],$token)['accepted'],'wrong lease denied');
$ok($remote('renew',$identity,$token)['accepted'],'lease renewed');
$reply=['status'=>200,'data'=>['data'=>[['id'=>'fixture']]],'ms'=>20]+$identity;
$ok($remote('complete',$reply,$token)['accepted'],'test response accepted');
$ok(!$remote('complete',$reply,$token)['accepted'],'duplicate response rejected');
$ok($admin('test-result',['id'=>$test['id']])['result']['ok'],'model test passed');

wp_set_current_user(1);
$p=new WC_Product_Simple();
$p->set_name('Gateway Test '.wp_generate_uuid4());$p->set_sku('gateway-'.wp_generate_uuid4());$p->set_regular_price('4990');$p->save();
$pid=$p->get_id();
$store=new ReflectionMethod(AIImport::class,'store');
$make=static function(int $pages=2)use($store){
    wp_set_current_user(1);
    $job=['id'=>wp_generate_uuid4(),'actor'=>1,'mode'=>'regular','name'=>'fixture.csv','state'=>'running','done'=>0,'revision'=>1,
        'expires'=>time()+3600,'ocr'=>true,'transport'=>'gateway','destination'=>AIGateway::destination(),'pages'=>[],'rows'=>[],'files'=>['fixture.csv']];
    for($i=0;$i<$pages;$i++){
        $job['pages'][]=['name'=>'fixture.csv','index'=>0,'number'=>$i+1,'state'=>'pending'];
        $store->invoke(null,$job,'page-'.$i,['rows'=>[['model','website price'],['Fixture','4242']]]);
    }
    $store->invoke(null,$job,'draft',$job);$store->invoke(null,$job,'summary',['id'=>$job['id'],'state'=>'running']);
    AIGateway::queue($job);return $job;
};
$read=static function($job){wp_set_current_user(1);$r=new WP_REST_Request('GET','/sdd/v1/ai/imports/'.$job['id']);$r->set_url_params(['job'=>$job['id']]);return AIImport::handle($r);};
$send=static function($job,$action,array $body=[]) {
    wp_set_current_user(1);
    $r=new WP_REST_Request('POST','/sdd/v1/ai/imports/'.$job['id'].'/'.$action);
    $r->set_url_params(['job'=>$job['id']]+(str_starts_with($action,'rows/')?['row'=>(int)substr($action,5)]:['action'=>$action]));
    $r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body+['revision'=>$job['revision']]));
    return AIImport::handle($r);
};
$job=$make();
$remote('heartbeat',array_replace($heartbeat,['paused'=>true]),$token);
$ok($remote('claim',[],$token)['task']===null,'paused Gateway does not claim');
$remote('heartbeat',array_replace($heartbeat,['ai'=>false]),$token);
$ok($remote('claim',[],$token)['task']===null,'Local AI offline keeps import queued');
$remote('heartbeat',$heartbeat,$token);
$task=$remote('claim',[],$token)['task'];
$ok($task['kind']==='import'&&str_contains(wp_json_encode($task['request']),'4242'),'request generated from stored source');
$item=['sku'=>$p->get_sku(),'model'=>'','price'=>4242,'kind'=>'fixed','regular'=>4242];
$result=['choices'=>[['message'=>['content'=>wp_json_encode(['items'=>[$item]])]]]];
$identity=['id'=>$task['id'],'lease'=>$task['lease']];
$remote('complete',['status'=>200,'data'=>$result,'ms'=>20]+$identity,$token);
$after=$read($job);
$ok($after['done']===1&&$after['state']==='running'&&count($after['rows'])===1,'first page advances once');
$ok(Writer::fresh($pid)->get_regular_price()==='4990','AI extraction cannot change price');
$task=$remote('claim',[],$token)['task'];
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$result,'ms'=>20],$token);
$after=$read($job);
$ok($after['done']===2&&$after['state']==='review'&&count($after['rows'])===2,'multiple pages enter review');
$ok($after['rows'][0]['product']['id']===$pid,'server-side product matching preserved');
$after=$send($after,'rows/0',['product'=>$pid,'price'=>'4242','review'=>true]);
$ok(!is_wp_error($after)&&$after['rows'][0]['state']==='draft','duplicate product review blocked');
$after=$send($after,'rows/1',['product'=>$pid,'price'=>'4242','skip'=>true]);
$after=$send($after,'rows/0',['product'=>$pid,'price'=>'4242','review'=>true]);
$ok(!is_wp_error($after)&&$after['rows'][0]['state']==='reviewed','manual price review preserved');
$after=$send($after,'confirm',['index'=>0,'confirmed'=>true]);
$ok(!is_wp_error($after)&&Writer::fresh($pid)->get_regular_price()==='4242','reviewed row updates test product');
$after=$send($after,'rollback',['index'=>0,'confirmed'=>true]);
$ok(!is_wp_error($after)&&Writer::fresh($pid)->get_regular_price()==='4990','rollback restores test price');

$retry=$make(1);
$task=$remote('claim',[],$token)['task'];$old=['id'=>$task['id'],'lease'=>$task['lease']];
$remote('fail',$old+['reason'=>'timeout'],$token);
$ok($remote('claim',[],$token)['task']===null,'retry backoff');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['available'=>time()-1],['id'=>$task['id']]);
$task=$remote('claim',[],$token)['task'];
$ok($task['attempt']===2&&$task['lease']!==$old['lease'],'retry issues a new lease');
$ok(!$remote('complete',$old+['status'=>200,'data'=>$result],$token)['accepted'],'late response cannot overwrite retry');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['lease_until'=>time()-1,'attempt'=>4],['id'=>$task['id']]);
$remote('claim',[],$token);
$after=$read($retry);
$ok($after['state']==='review'&&$after['pages'][0]['state']==='error','expired final lease returns actionable error');

$cancel=$make(1);$task=$remote('claim',[],$token)['task'];
$after=$send($cancel,'cancel');
$ok($after['state']==='cancelled','cancel during processing');
$ok(!$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$result],$token)['accepted'],'cancel rejects late result');
$ok($read($cancel)['rows']===[],'cancelled job has no late rows');

$changed=$make(1);$task=$remote('claim',[],$token)['task'];
$remote('heartbeat',array_replace($heartbeat,['config'=>wp_generate_uuid4()]),$token);
$ok(!$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$result],$token)['accepted'],'changed destination rejects result');
$ok($read($changed)['state']==='review','changed configuration leaves actionable job');
$admin('revoke');
$ok($remote('heartbeat',$heartbeat,$token,true),'revoked token cannot contact Gateway');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['expires'=>time()-1],['id'=>$test['id']]);
AIGateway::cleanup();
$ok(!$wpdb->get_var($wpdb->prepare('SELECT id FROM '.$wpdb->prefix.'sdd_ai_gateway_queue WHERE id=%s',$test['id'])),'expired task deleted');
