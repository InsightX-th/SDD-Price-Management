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
$pair=$remote('pair',['code'=>$code,'protocol'=>1,'name'=>'Fixture Mac','version'=>SDD_VERSION]);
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
$preview=$admin('test',['test'=>'json','model'=>'candidate']);
$task=$remote('claim',[],$token)['task'];
$ok($task['request']['body']['model']==='candidate'&&AIClient::settings()['model']==='fixture','Gateway preview model stays temporary');
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>400,'data'=>['error'=>['param'=>'response_format']]],$token);
$failed=$admin('test-result',['id'=>$preview['id']])['result'];
$ok($failed['status']===400&&str_contains($failed['message'],'response_format'),'Gateway reports structured request failure');
$plain=$admin('test',['test'=>'json_plain','model'=>'candidate']);
$task=$remote('claim',[],$token)['task'];
$ok(!isset($task['request']['body']['response_format']),'Gateway plain JSON diagnostic');
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>['choices'=>[['message'=>['content'=>'{"ok":true}']]]]],$token);
$ok($admin('test-result',['id'=>$plain['id']])['result']['ok'],'Gateway validates plain JSON');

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
$ok($read($job)['gateway']['stage']==='queued','new job displays queued state');
$remote('heartbeat',array_replace($heartbeat,['paused'=>true]),$token);
$ok($remote('claim',[],$token)['task']===null,'paused Gateway does not claim');
$ok($read($job)['gateway']['stage']==='paused','draft displays pause state');
$remote('heartbeat',array_replace($heartbeat,['ai'=>false]),$token);
$ok($remote('claim',[],$token)['task']===null,'Local AI offline keeps import queued');
$ok($read($job)['gateway']['stage']==='ai_offline','draft displays unavailable AI');
$remote('heartbeat',array_replace($heartbeat,['worker_issue'=>'http_403']),$token);
$ok($read($job)['gateway']['stage']==='claim_error','transient HTTP 403 visible in queued job');
$remote('heartbeat',array_replace($heartbeat,['phase_reporting'=>true]),$token);
$task=$remote('claim',[],$token)['task'];
$ok($task['kind']==='import'&&str_contains(wp_json_encode($task['request']),'4242'),'request generated from stored source');
$item=['sku'=>$p->get_sku(),'model'=>'','price'=>4242,'kind'=>'fixed','regular'=>4242];
$result=['choices'=>[['message'=>['content'=>wp_json_encode(['items'=>[$item]])]]]];
$identity=['id'=>$task['id'],'lease'=>$task['lease']];
$progress=$read($job)['gateway'];
$ok($progress['stage']==='claimed'&&$progress['claimed_at']>0&&$progress['lease_until']-$progress['server_time']<=60,'short claim lease and timestamp visible');
$remote('renew',$identity+['phase'=>'analyzing'],$token);
$ok($read($job)['gateway']['stage']==='analyzing','acknowledgement identifies current inference');
$remote('renew',$identity+['phase'=>'reporting'],$token);
$ok($read($job)['gateway']['stage']==='reporting','result submission phase visible');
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
$ok(!is_wp_error($after)&&$after['rows'][0]['state']==='reviewed'&&$after['rows'][1]['state']==='skip'&&$after['rows'][1]['skip_reason']==='duplicate'&&count($after['rows'][0]['duplicates'])===1,'identical duplicate consolidated with source reference');
$after=$send($after,'confirm',['index'=>0,'confirmed'=>true]);
$ok(!is_wp_error($after)&&Writer::fresh($pid)->get_regular_price()==='4242','reviewed row updates test product');
$after=$send($after,'rollback',['index'=>0,'confirmed'=>true]);
$ok(!is_wp_error($after)&&Writer::fresh($pid)->get_regular_price()==='4990','rollback restores test price');

$retry=$make(1);
$task=$remote('claim',[],$token)['task'];$old=['id'=>$task['id'],'lease'=>$task['lease']];
$remote('fail',$old+['reason'=>'timeout'],$token);
$ok($remote('claim',[],$token)['task']===null,'retry backoff');
$pending=$read($retry);
$ok($pending['gateway']['stage']==='retry_wait'&&$pending['gateway']['attempt']===1&&str_contains($pending['gateway']['last_error'],'เกินเวลา'),'retry reason and attempt visible');
$pending=$send($pending,'resume');
$ok($pending['gateway']['stage']==='queued'&&$pending['gateway']['attempt']===1,'manual resume expedites backoff without resetting attempts');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['available'=>time()-1],['id'=>$task['id']]);
$task=$remote('claim',[],$token)['task'];
$ok($task['attempt']===2&&$task['lease']!==$old['lease'],'retry issues a new lease');
$ok(!$remote('complete',$old+['status'=>200,'data'=>$result],$token)['accepted'],'late response cannot overwrite retry');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['lease_until'=>time()-1,'attempt'=>4],['id'=>$task['id']]);
$remote('claim',[],$token);
$after=$read($retry);
$ok($after['state']==='review'&&$after['pages'][0]['state']==='error','expired final lease returns actionable error');

// A dense OCR page is split into independently leased target ranges; saved
// sub-results survive a failed chunk so the whole page is not sent again.
$dense=$make(1);
$sourceText=implode("\n",array_map(static fn($i)=>"Model-".$i." Website Price ".(4000+$i),range(1,25)));
$segments=SDD\AIDocuments::ocrSegments($sourceText);
$ok(count($segments)===3&&$segments[0]['start']===1&&$segments[0]['end']===10&&$segments[2]['end']===25&&str_contains($segments[0]['input'],'TARGET lines 1-10'),'dense page splits into disjoint original line ranges');
$store->invoke(null,$dense,'page-0',['ocr'=>$sourceText,'image'=>'data:image/jpeg;base64,fixture','text_source'=>'pdf_text']);
$task=$remote('claim',[],$token)['task'];
$ok($task['request']['chunk']['index']===0&&$task['request']['chunk']['total']===3,'Gateway receives first bounded chunk');
$chunkReply=static function(int $line):array {return ['choices'=>[['message'=>['content'=>wp_json_encode(['items'=>[['sku'=>'','model'=>'Model-'.$line,'price'=>4000+$line,'kind'=>'fixed','row'=>$line]]])]]]];};
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$chunkReply(1)],$token);
$after=$read($dense);
$ok($after['done']===0&&$after['pages'][0]['chunk_done']===1&&$after['rows']===[],'first chunk persists without exposing incomplete page');
$task=$remote('claim',[],$token)['task'];
$ok($task['request']['chunk']['index']===1,'next lease reads only second segment');
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['attempt'=>4],['id'=>$task['id']]);
$remote('fail',['id'=>$task['id'],'lease'=>$task['lease'],'reason'=>'timeout'],$token);
$after=$read($dense);
$ok($after['state']==='review'&&$after['pages'][0]['state']==='error'&&$after['pages'][0]['chunk_done']===1,'failed chunk retains earlier result in the draft');
$after=$send($after,'retry',['index'=>0]);
$task=$remote('claim',[],$token)['task'];
$ok($task['request']['chunk']['index']===1,'retry resumes failed chunk instead of rereading first chunk');
$response=$chunkReply(11);
$decoded=json_decode($response['choices'][0]['message']['content'],true);
$decoded['items'][]=json_decode($chunkReply(1)['choices'][0]['message']['content'],true)['items'][0];
$response['choices'][0]['message']['content']=wp_json_encode($decoded);
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$response],$token);
$task=$remote('claim',[],$token)['task'];
$ok($task['request']['chunk']['index']===2,'third original range processed');
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$chunkReply(21)],$token);
$after=$read($dense);
$ok($after['state']==='review'&&$after['pages'][0]['chunk_done']===3&&count($after['rows'])===3,'all chunks merge exactly once and reference duplicates are removed');
$ok(array_column($after['rows'],'line')===[1,11,21],'original OCR/PDF line coordinates preserved after merging');
$ok(SDD\AIDocuments::ocrSegments("Model ABC\nPrice 4242")===[],'small page keeps single inference request');

$legacy=$make(1);
$store->invoke(null,$legacy,'page-0',['ocr'=>$sourceText,'image'=>'data:image/jpeg;base64,fixture']);
$task=$remote('claim',[],$token)['task'];
$wpdb->update($wpdb->prefix.'sdd_ai_gateway_queue',['result'=>''],['id'=>$task['id']]);
$remote('complete',['id'=>$task['id'],'lease'=>$task['lease'],'status'=>200,'data'=>$chunkReply(1)],$token);
$after=$read($legacy);
$ok($after['state']==='review'&&$after['done']===1&&count($after['rows'])===1,'legacy in-flight full-page result still completes after upgrade');

// Selectable PDF tables with a single unambiguous Retail column require no AI request.
$retailText=implode("\n",[
    'Synthetic price list',
    'RATES VALID FROM 01-JANUARY-2027  RATE INCL. VAT',
    'RETAIL',
    'SKU  PRODUCT NAME  UOM',
    '01 JAN 2027',
    'SPEAKER PRODUCTS',
    '123456-7890  TEST SPEAKER  EA  4,242',
    '123456-7891  TEST PAIR  PR  5,555',
    'Valid as of 01-JAN-2027',
    'Page 1 of 1'
]);
$retailRows=SDD\AIDocuments::retailPdfRows($retailText,'regular');
$ok(count($retailRows??[])===2&&$retailRows[0]['price']==='4242'&&$retailRows[0]['row']===7,'structured retail PDF parser preserves exact source price and line');
$ok(str_contains($retailRows[1]['warning'],'01/01/2027')&&str_contains($retailRows[1]['warning'],'PR'),'effective date and unit of sale retained for review');
$ok(SDD\AIDocuments::retailPdfRows($retailText,'temporary')===null,'retail table cannot be used as promotional price');
$ok(SDD\AIDocuments::retailPdfRows(str_replace('  5,555','',$retailText),'regular')===null,'incomplete row falls back to AI rather than disappearing');
$ok(SDD\AIDocuments::retailPdfRows(str_replace('RETAIL','DEALER',$retailText),'regular')===null,'ambiguous price channel falls back to AI');
wp_set_current_user(1);
$rp=new WC_Product_Simple();$rp->set_name('TEST SPEAKER');$rp->set_sku('123456-7890');$rp->set_regular_price('5990');$rp->save();
$retailJob=['id'=>wp_generate_uuid4(),'actor'=>1,'mode'=>'regular','name'=>'fixture-retail.pdf','state'=>'upload','done'=>0,'revision'=>1,
    'expires'=>time()+3600,'ocr'=>true,'transport'=>'gateway','destination'=>AIGateway::destination(),'hash'=>hash('sha256',wp_generate_uuid4()),
    'pages'=>[['name'=>'fixture-retail.pdf','index'=>0,'number'=>1,'state'=>'pending','method'=>'pdf_retail','text_source'=>'pdf_text']],'rows'=>[],'files'=>['fixture-retail.pdf']];
$store->invoke(null,$retailJob,'page-0',['ocr'=>$retailText,'image'=>'data:image/jpeg;base64,fixture','text_source'=>'pdf_text']);
$store->invoke(null,$retailJob,'draft',$retailJob);
$retailAfter=$send($retailJob,'run');
$ok(!is_wp_error($retailAfter)&&$retailAfter['state']==='review'&&count($retailAfter['rows'])===2,'structured job enters review without waiting for Gateway');
$ok($retailAfter['rows'][0]['origin']==='pdf_table'&&$retailAfter['rows'][0]['product']['id']===$rp->get_id(),'source attribution and existing SKU match retained');
$ok(!(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sdd_ai_gateway_queue WHERE job=%s",$retailJob['id'])),'structured PDF creates zero AI queue tasks');
$ok(Writer::fresh($rp->get_id())->get_regular_price()==='5990','direct table extraction does not write prices');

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
