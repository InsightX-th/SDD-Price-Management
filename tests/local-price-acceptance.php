<?php
namespace SDD { function time():int {return \time()+($GLOBALS['price_acceptance_offset']??0);} }
namespace {
use SDD\{AIClient,AIImport,AIPrices,CachePurge,CacheSchema,Feed,Policy,PriceAccess,PriceUpdates,Schema,Writer};

if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Disposable offline sdd_test only');

function qaVerify($condition,string $scenario):void {
    if (!$condition) throw new RuntimeException($scenario);
    echo "PASS $scenario\n";
}
function qaChecked($value) {
    if (is_wp_error($value)) throw new RuntimeException($value->get_error_code().': '.$value->get_error_message());
    return $value;
}
function qaProduct(string $price='1000',string $name='Acceptance fixture',?int $owner=null):WC_Product_Simple {
    $p=new WC_Product_Simple();
    $p->set_name($name);$p->set_sku('acceptance-'.wp_generate_uuid4());$p->set_regular_price($price);$p->save();
    if ($owner!==null) wp_update_post(['ID'=>$p->get_id(),'post_author'=>$owner]);
    return $p;
}
function qaDraft(array $products,string $type='regular'):array {
    $d=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Acceptance test','filename'=>'acceptance.csv','mode'=>$type,'actor'=>get_current_user_id(),'state'=>'review','workflow_version'=>2,'expires'=>time()+3600,'rows'=>[]];
    foreach ($products as [$p,$price]) $d['rows'][]=AIPrices::row(['sku'=>$p->get_sku(),'price'=>$price,'kind'=>'fixed'],[],0);
    return $d;
}
function qaReview(array &$draft,int $index,$price):void {
    AIPrices::edit($draft,$index,['product'=>$draft['rows'][$index]['product']['id'],'price'=>$price,'review'=>true]);
}
function qaIntent(array $draft,array $input):array {
    $preview=qaChecked(PriceUpdates::preview($draft,$input));
    return $input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true];
}
function qaRequest(array $draft,string $action,array $input=[],string $method='POST') {
    $route='/sdd/v1/ai/imports/'.$draft['id'].'/'.$action;
    $r=new WP_REST_Request($method,$route);
    $params=['job'=>$draft['id']];
    if (str_starts_with($action,'pages/')) $params['page']=(int)substr($action,6);
    else $params['action']=$action;
    $r->set_url_params($params);
    $r->set_header('Content-Type','application/json');
    if ($method==='POST') $r->set_body(wp_json_encode($input+['revision'=>$draft['revision']]));
    return AIImport::handle($r);
}
function qaEventCount(string $operation):int {
    global $wpdb;
    return (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Schema::table('events').' WHERE operation_id=%s AND field=%s',$operation,'regular_price'));
}
function qaStaff():int {
    $user=qaChecked(wp_insert_user(['user_login'=>'acceptance-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(),'role'=>'subscriber']));
    (new WP_User($user))->add_cap(PriceAccess::PREPARE);
    return $user;
}
function qaListJobs(array $filters):array {
    $r=new WP_REST_Request('GET','/sdd/v1/ai/price-jobs');$r->set_query_params($filters);
    return qaChecked(PriceUpdates::listing($r));
}
wp_set_current_user(1);Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);AIImport::install();
$immediate=['execution'=>'immediate'];
$dt=static fn(int $offset)=>(new DateTimeImmutable('@'.(time()+$offset)))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d\TH:i');
$schedule=['execution'=>'scheduled','datetime'=>$dt(240)];
$oldRules=get_option('sdd_price_update_rules');$oldControls=get_option('sdd_price_update_controls');$oldCache=get_option('sdd_cache_settings');
try {
    qaChecked(PriceUpdates::saveRules(array_replace(PriceUpdates::rules(),['warning_percent'=>30,'below_cost'=>'warning','missing_cost'=>'allow','cost_basis_confirmed'=>false,'lead_seconds'=>60,'grace_seconds'=>900,'email_notifications'=>false])));
    qaChecked(PriceUpdates::saveControls(array_replace(PriceUpdates::controls(),['accept_new'=>true,'execute'=>true])));
    $history=qaChecked(PriceUpdates::ruleHistory())['items'];
    qaVerify(count($history)>=2&&$history[0]['actor_name']!==''&&$history[0]['action']==='execution_controls_changed'&&json_decode($history[1]['payload'],true)['after']['warning_percent']===30,'S8 rules history exposes actor and exact changed values to authorized manager');
    update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
    qaVerify(is_wp_error(PriceUpdates::effectiveAt($dt(-120),time()))&&is_wp_error(PriceUpdates::effectiveAt($dt(30),time()))&&is_wp_error(PriceUpdates::effectiveAt('2026-12-30T24:00',time())),'T10 past, below lead, invalid time rejected');
    $p=qaProduct();
    $badValues=[null,'0','-1','1.01','1000000000000000','1e3','1,00',''];
    foreach ($badValues as $value) {
        $d=qaDraft([[$p,'1200']]);qaReview($d,0,$value);
        qaVerify($d['rows'][0]['state']!=='reviewed'&&Writer::fresh($p->get_id())->get_price()==='1000','T17 invalid price blocked '.var_export($value,true));
    }
    $d=qaDraft([[$p,'999999999999999']]);qaReview($d,0,'999999999999999');
    qaVerify($d['rows'][0]['state']==='reviewed'&&qaChecked(PriceUpdates::preview($d,$immediate))['items'][0]['target']['regular_price']==='999999999999999','T17 exact 15-digit boundary');
    $d=qaDraft([[$p,'1200'],[$p,'1300']]);qaReview($d,0,'1200');qaReview($d,1,'1300');
    qaVerify($d['rows'][0]['state']==='draft'&&$d['rows'][1]['state']==='draft'&&is_wp_error(PriceUpdates::preview($d,$immediate)),'T16 conflicting duplicate does not choose last row');
    $d=qaDraft([[$p,'1200'],[$p,'1200']]);qaReview($d,0,'1200');
    qaVerify($d['rows'][1]['state']==='skip'&&$d['rows'][1]['skip_reason']==='duplicate','T15 duplicate source preserved and excluded');
    $dup=qaChecked(PriceUpdates::submit($d,qaIntent($d,$immediate)));PriceUpdates::work($dup['id']);
    qaVerify(qaEventCount($dup['items'][0]['operation_id'])===1,'T15 duplicate creates one canonical event');
    $p=qaProduct();$d=qaDraft([[$p,'1000']]);qaReview($d,0,'1000');
    qaVerify($d['rows'][0]['skip_reason']==='no_change'&&PriceUpdates::preview($d,$immediate)->get_error_code()==='no_actionable','T18/T27 no change skipped and zero actionable rejected');
    AIPrices::edit($d,0,['product'=>$p->get_id(),'price'=>'1200','skip'=>true]);
    qaVerify($d['rows'][0]['skip_reason']==='excluded_by_user','S2 explicit exclusion replaces stale no-change reason');
    qaReview($d,0,'1200');
    qaVerify($d['rows'][0]['state']==='reviewed'&&!isset($d['rows'][0]['skip_reason']),'S2 re-reviewed row clears previous exclusion reason');
    $q=qaProduct('1000','=HYPERLINK("https://fixture.invalid","Test")');$r=qaProduct();
    $d=qaDraft([[$p,'1000'],[$q,'1200'],[$r,'0']]);qaReview($d,0,'1000');qaReview($d,1,'1200');qaReview($d,2,'0');$in=qaIntent($d,$immediate);
    qaVerify(is_wp_error(PriceUpdates::submit($d,array_replace($in,['exclude_ack'=>false]))),'T26 exclusion requires acknowledgement');
    $before=qaChecked(PriceUpdates::preview($d,$immediate));qaVerify(count($before['excluded'])===2&&count($before['items'])===1,'T26 mixed selected and excluded counts');
    $mixed=qaChecked(PriceUpdates::submit($d,$in));PriceUpdates::work($mixed['id']);$mixed=qaChecked(PriceUpdates::detail($mixed['id']));
    qaVerify($mixed['state']==='completed'&&$mixed['counts']===['applied'=>1]&&Writer::fresh($p->get_id())->get_price()==='1000'&&Writer::fresh($r->get_id())->get_price()==='1000','T18/T26/T65 excluded rows never mutate or count as failed');
    $csv=qaChecked(PriceUpdates::report($mixed['id']))['csv'];
    qaVerify(str_contains($csv,"'=HYPERLINK")&&str_contains($csv,'excluded_row,exclusion_reason')&&substr_count($csv,',excluded,')===2&&str_contains($csv,'no_change'),'T56 formula-safe report includes excluded rows and reasons');
    $p=qaProduct();$p->set_sale_price('800');$p->save();$d=qaDraft([[$p,'1300']]);qaReview($d,0,'1300');
    $preview=qaChecked(PriceUpdates::preview($d,$immediate));$timeline=qaChecked(PriceUpdates::timeline($p->get_id()));
    qaVerify($preview['items'][0]['selling_before']==='800'&&$preview['items'][0]['selling_after']==='800'&&$preview['impact']['selling_unchanged']===1&&$preview['items'][0]['difference']==='300'&&$timeline['future']===[]&&Writer::fresh($p->get_id())->get_regular_price()==='1000','T21/T24/T67 active sale simulation, exact threshold, preview no reservation or mutation');
    qaVerify($preview['items'][0]['warning']!==null&&is_wp_error(PriceUpdates::submit($d,['execution'=>'immediate','hash'=>$preview['hash'],'confirmed'=>true])),'T24 exact 30 percent warning requires acknowledgement');
    $d2=qaDraft([[$p,'1299']]);qaReview($d2,0,'1299');qaVerify(qaChecked(PriceUpdates::preview($d2,$immediate))['items'][0]['warning']===null,'T24 below warning threshold');
    $p=qaProduct();$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');$in=qaIntent($d,$schedule+['group_name'=>'Acceptance-'.wp_generate_uuid4(),'business_note'=>'Fixture note']);
    $job=qaChecked(PriceUpdates::submit($d,$in));$replay=qaChecked(PriceUpdates::submit($d,$in));
    $ownerName=wp_get_current_user()->user_login;
    $creatorJobs=qaListJobs(['q'=>$ownerName,'sort'=>'effective_asc'])['items'];
    $effectiveTimes=array_map('intval',array_column($creatorJobs,'effective_at'));$ordered=$effectiveTimes;sort($ordered);
    qaVerify($creatorJobs!==[]&&$effectiveTimes===$ordered&&array_unique(array_map('intval',array_column($creatorJobs,'creator'))) === [0=>get_current_user_id()],'S5 searches by creator name and supports effective-time ordering');
    qaVerify($job['id']===$replay['id']&&count(qaChecked(PriceUpdates::timeline($p->get_id()))['future'])===1,'T54 confirm replay recovers same durable job');
    $filters=['q'=>$in['group_name'],'type'=>'regular','status'=>'scheduled','creator'=>1,'date_field'=>'effective','from'=>substr($schedule['datetime'],0,10),'to'=>substr($schedule['datetime'],0,10)];
    qaVerify(array_column(qaListJobs($filters)['items'],'id')===[$job['id']]&&$job['metrics']['projected_difference']==='200'&&$job['metrics']['executed_difference']==='0','T70 named group, filters and projected metrics');
    $GLOBALS['price_acceptance_offset']=360;PriceUpdates::work($job['id']);$GLOBALS['price_acceptance_offset']=0;
    $done=qaChecked(PriceUpdates::detail($job['id']));qaVerify($done['state']==='completed'&&$done['items'][0]['committed_at']>$done['effective_at']&&$done['metrics']['executed_difference']==='200'&&$done['metrics']['latest_commit_lag']>0,'T43 late within grace commits and records actual lag');
    $filters['status']='completed';$filters['date_field']='processed';
    qaVerify(array_column(qaListJobs($filters)['items'],'id')===[$job['id']],'T70 processed date filter and executed report');
    $p=qaProduct();$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');$in=qaIntent($d,$immediate);
    $p->set_regular_price('1050');$p->save();
    $stale=PriceUpdates::submit($d,$in);
    qaVerify(is_wp_error($stale)&&$stale->get_error_data()['status']===409&&Writer::fresh($p->get_id())->get_price()==='1050','T61 stale approved preview returns conflict without write');
    $staff=qaStaff();$other=qaStaff();$p=qaProduct('1000','Private scope fixture',$staff);
    wp_set_current_user($staff);$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');$store=new ReflectionMethod(AIImport::class,'store');
    $store->invoke(null,$d,'draft',$d);$store->invoke(null,$d,'page-0',['cells'=>[1=>['SKU','new_price'],2=>[$p->get_sku(),'1200']]]);
    qaVerify(!is_wp_error(qaRequest($d,'pages/0',[],'GET'))&&AIPrices::search('#'.$p->get_id())['items'][0]['id']===$p->get_id(),'T64 authorized raw source and catalog');
    $pending=qaChecked(PriceUpdates::submit($d,qaIntent($d,$schedule)));
    wp_set_current_user($other);
    qaVerify(is_wp_error(PriceUpdates::ruleHistory()),'S8 Staff cannot access management rule change history');
    qaVerify(is_wp_error(qaRequest($d,'pages/0',[],'GET'))&&is_wp_error(PriceUpdates::detail($pending['id']))&&is_wp_error(PriceUpdates::report($pending['id']))&&is_wp_error(PriceUpdates::timeline($p->get_id()))&&!AIPrices::search('#'.$p->get_id())['items'],'T08/T56/T64 cross-account raw source, job, report, product timeline and search denied');
    wp_set_current_user($staff);
    qaVerify(!str_contains(qaChecked(PriceUpdates::report($pending['id']))['csv'],'comparable_cost'),'T56 Staff report redacts restricted margin');
    wp_set_current_user(1);wp_update_post(['ID'=>$p->get_id(),'post_author'=>$other]);wp_set_current_user($staff);
    qaVerify(is_wp_error(qaRequest($d,'pages/0',[],'GET'))&&is_wp_error(PriceUpdates::report($pending['id'])),'T64 owner loses raw-source and report access when product scope is revoked');
    wp_set_current_user(1);wp_update_post(['ID'=>$p->get_id(),'post_author'=>$staff]);
    wp_set_current_user(1);
    qaVerify(!is_wp_error(PriceUpdates::sourcePage($pending['id'],0))&&is_wp_error(PriceUpdates::sourcePage($pending['id'],1)),'T64 approved source only related page');
    $GLOBALS['price_acceptance_offset']=360;
    qaVerify(qaChecked(PriceUpdates::detail($pending['id']))['approval_expired']===true,'S7 expired scheduled proposal exposes approval guard to the reviewer');
    $expired=PriceUpdates::decide($pending['id'],['version'=>1,'hash'=>$pending['snapshot_hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'approve');
    $GLOBALS['price_acceptance_offset']=0;
    qaVerify(is_wp_error($expired)&&Writer::fresh($p->get_id())->get_price()==='1000'&&qaChecked(PriceUpdates::detail($pending['id']))['state']==='pending_approval','T38 late approval refuses implicit immediate activation');
    qaChecked(PriceUpdates::decide($pending['id'],['version'=>1,'reason'=>'Reschedule required'],'changes_requested'));
    $p=qaProduct();$q=qaProduct();$d=qaDraft([[$p,'1200'],[$q,'1250']]);qaReview($d,0,'1200');qaReview($d,1,'1250');
    $job=qaChecked(PriceUpdates::submit($d,qaIntent($d,$schedule)));
    update_post_meta($q->get_id(),'_regular_price','1050');update_post_meta($q->get_id(),'_price','1050');
    $GLOBALS['price_acceptance_offset']=360;PriceUpdates::work($job['id']);$GLOBALS['price_acceptance_offset']=0;
    $job=qaChecked(PriceUpdates::detail($job['id']));$blocked=array_values(array_filter($job['items'],static fn($i)=>$i['state']==='blocked'))[0];$applied=array_values(array_filter($job['items'],static fn($i)=>$i['state']==='applied'))[0];
    qaVerify($job['state']==='partial_success'&&$job['counts']['applied']===1&&$job['counts']['blocked']===1,'T45/T65 partial execution reports applied and blocked');
    $input=['version'=>(int)$job['version'],'operation_id'=>wp_generate_uuid4(),'items'=>[$blocked['operation_id']],'reason'=>'Retry reviewed blocked item']+$immediate;
    qaVerify(is_wp_error(PriceUpdates::replacement($job['id'],array_replace($input,['items'=>[$applied['operation_id']]]),'retry',false)),'T53 committed item cannot be retried');
    $retryPreview=qaChecked(PriceUpdates::replacement($job['id'],$input,'retry',false));
    $scheduledRetry=qaChecked(PriceUpdates::replacement($job['id'],array_replace($input,['execution'=>'scheduled','datetime'=>$dt(240)]),'retry',false));
    qaVerify($scheduledRetry['execution']==='scheduled'&&$scheduledRetry['effective_at']>time(),'S9 blocked item can be reviewed with a new future effective date');
    $retry=qaChecked(PriceUpdates::replacement($job['id'],$input+['hash'=>$retryPreview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true],'retry',true));
    PriceUpdates::work($retry['id']);
    qaVerify($retry['id']!==$job['id']&&Writer::fresh($q->get_id())->get_price()==='1250'&&qaEventCount($applied['operation_id'])===1&&qaChecked(PriceUpdates::detail($job['id']))['state']==='partial_success','T53 eligible retry is a new reviewed operation preserving original history');
    // A second real DB connection holds a writer operation lock until the retry budget is exhausted.
    $p=qaProduct();$q=qaProduct();$d=qaDraft([[$p,'1200'],[$q,'1250']]);qaReview($d,0,'1200');qaReview($d,1,'1250');
    $job=qaChecked(PriceUpdates::submit($d,qaIntent($d,$immediate)));
    $operation=$job['items'][0]['operation_id'];$lock='sdd:'.substr(hash('sha256',DB_NAME.':'.$GLOBALS['wpdb']->prefix.':operation:'.$operation),0,58);
    $connection=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    try {
        qaVerify((string)$connection->get_var($connection->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1','T45 acquired fault-injection lock from separate database session');
        for ($attempt=0;$attempt<5;$attempt++) {
            $GLOBALS['price_acceptance_offset']=$attempt*150;PriceUpdates::work($job['id']);
        }
    } finally {
        $connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)',$lock));$connection->close();$GLOBALS['price_acceptance_offset']=0;
    }
    $job=qaChecked(PriceUpdates::detail($job['id']));
    qaVerify($job['state']==='partial_success'&&$job['counts']['failed']===1&&$job['counts']['applied']===1&&qaEventCount($operation)===0&&Writer::fresh($p->get_id())->get_price()==='1000','T45 bounded real technical lock retries do not affect independent product');
    $input=['version'=>(int)$job['version'],'operation_id'=>wp_generate_uuid4(),'items'=>[$operation],'reason'=>'Database lock cleared']+$immediate;
    $retryPreview=qaChecked(PriceUpdates::replacement($job['id'],$input,'retry',false));
    $retry=qaChecked(PriceUpdates::replacement($job['id'],$input+['hash'=>$retryPreview['hash'],'confirmed'=>true,'warning_ack'=>true],'retry',true));PriceUpdates::work($retry['id']);
    qaVerify(Writer::fresh($p->get_id())->get_price()==='1200'&&qaEventCount($retry['items'][0]['operation_id'])===1,'T45/T53 genuine technical failure retry succeeds once');
    // Use the real local outbox. Inject a post-commit delivery fault without contacting Cloudflare.
    qaVerify(CacheSchema::migrate(),'T46 Local cache outbox schema ready');
    update_option('sdd_cache_settings',['capture_enabled'=>true,'dispatch_enabled'=>false,'dry_run'=>true,'purge_mode'=>'hybrid']);
    $p=qaProduct();$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');$job=qaChecked(PriceUpdates::submit($d,qaIntent($d,$immediate)));PriceUpdates::work($job['id']);
    $job=qaChecked(PriceUpdates::detail($job['id']));$operation=$job['items'][0]['operation_id'];$outbox=$job['sync']['jobs'][0];
    qaVerify($job['state']==='sync_pending'&&$job['counts']['applied']===1&&Writer::fresh($p->get_id())->get_price()==='1200','T46 actual price commit and cache outbox pending are separate');
    global $wpdb;
    $wpdb->update(CacheSchema::table('outbox'),['status'=>'needs_attention','error_code'=>'fixture_delivery_failure','lease_until'=>0],['id'=>$outbox['id']]);
    PriceUpdates::work($job['id']);$job=qaChecked(PriceUpdates::detail($job['id']));
    qaVerify($job['state']==='sync_failed'&&$job['items'][0]['sync_state']==='failed'&&qaEventCount($operation)===1,'T46 postcommit fault status truthful, canonical mutation retained');
    $retrySync=qaChecked(PriceUpdates::retrySync($job['id']));
    qaVerify(count($retrySync['retried'])===1&&$retrySync['job']['state']==='sync_pending'&&qaEventCount($operation)===1&&Writer::fresh($p->get_id())->get_price()==='1200','T46 sync-only retry queues cache without rewriting price');
    $wpdb->update(CacheSchema::table('outbox'),['status'=>'simulated'],['id'=>$outbox['id']]);
    PriceUpdates::work($job['id']);$job=qaChecked(PriceUpdates::detail($job['id']));
    qaVerify($job['sync']['state']==='unverified'&&$job['state']==='sync_failed'&&qaEventCount($operation)===1,'T46 dry-run completion never asserts storefront verification');
    $p=qaProduct();$q=qaProduct();$d=qaDraft([[$p,'1200'],[$q,'1250']]);qaReview($d,0,'1200');qaReview($d,1,'1250');
    $partial=qaChecked(PriceUpdates::submit($d,qaIntent($d,$immediate)));
    update_post_meta($q->get_id(),'_regular_price','1050');update_post_meta($q->get_id(),'_price','1050');
    PriceUpdates::work($partial['id']);$partial=qaChecked(PriceUpdates::detail($partial['id']));
    qaVerify($partial['state']==='partial_success'&&$partial['sync']['state']==='pending'&&$partial['counts']['blocked']===1,'T45/T46 partial price result remains visible while committed item awaits cache delivery');
    $wpdb->update(CacheSchema::table('outbox'),['status'=>'needs_attention','error_code'=>'fixture_delivery_failure','lease_until'=>0],['id'=>$partial['sync']['jobs'][0]['id']]);
    $syncRetry=qaChecked(PriceUpdates::retrySync($partial['id']));
    qaVerify($syncRetry['job']['state']==='partial_success'&&count($syncRetry['retried'])===1,'T45/T46 sync retry preserves partial price result and eligibility');
    update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
    $p=qaProduct();$cursor=qaChecked(Feed::changes(['ids'=>(string)$p->get_id()]))['next_cursor'];
    $first=qaDraft([[$p,'1100']]);qaReview($first,0,'1100');$first=qaChecked(PriceUpdates::submit($first,qaIntent($first,$immediate)));PriceUpdates::work($first['id']);
    $second=qaDraft([[$p,'1200']]);qaReview($second,0,'1200');$second=qaChecked(PriceUpdates::submit($second,qaIntent($second,$immediate)));PriceUpdates::work($second['id']);
    PriceUpdates::work($first['id']);
    qaVerify(Writer::fresh($p->get_id())->get_price()==='1200'&&qaEventCount($first['items'][0]['operation_id'])===1&&qaEventCount($second['items'][0]['operation_id'])===1,'T47 out-of-order worker redelivery cannot overwrite newer revision');
    for ($i=0;$i<25;$i++) {
        if (!Feed::publish()) throw new RuntimeException('Feed publication failed');
        $changes=qaChecked(Feed::changes(['ids'=>(string)$p->get_id(),'after'=>$cursor]));
        $events=array_values(array_filter($changes['items'],static fn($event)=>$event['field']==='regular_price'));
        if (count($events)===2) break;
    }
    qaVerify(count($events)===2&&(int)$events[0]['revision']<(int)$events[1]['revision']&&$events[1]['revision']===Writer::revision($p->get_id(),'regular_price'),'T47 real publication feed contains ordered canonical revisions');
    $p=qaProduct();$other=qaProduct();
    $source=['cells'=>[1=>['SKU','new_price'],2=>[$p->get_sku(),'1200']],'header'=>['SKU','new_price'],'header_row'=>1];
    $invented=AIPrices::row(['sku'=>$other->get_sku(),'price'=>'500','product_id'=>$other->get_id(),'row'=>2,'column'=>2,'kind'=>'fixed'],$source,0);
    qaVerify(!$invented['product']&&$invented['price']==='1200','T14 invented AI product identity rejected, actual source cell wins');
    $aiConfig=get_option('sdd_ai_config');$aiSecret=get_option('sdd_ai_secret');
    $output=['action'=>'keep_current','reason'=>'ตรวจที่มาของราคาอีกครั้ง'];
    $provider=static function($response,$args,$url)use(&$output) {
        if (!str_starts_with($url,'https://acceptance.invalid/')) return new WP_Error('blocked','fixture blocks external network');
        if ($output===null) return new WP_Error('timeout','timed out');
        return ['response'=>['code'=>200],'body'=>wp_json_encode(['choices'=>[['message'=>['content'=>wp_json_encode($output)]]]])];
    };
    add_filter('pre_http_request',$provider,10,3);
    try {
        AIClient::save(['transport'=>'direct','enabled'=>true,'model'=>'fixture','url'=>'https://acceptance.invalid/v1','key'=>'fixture-only']);
        $d=qaDraft([[$p,'1200']]);$store->invoke(null,$d,'draft',$d);
        $advice=qaChecked(qaRequest($d,'recommend',['index'=>0]));
        qaVerify($advice['result']['action']==='keep_current'&&Writer::fresh($p->get_id())->get_price()==='1000'&&$d['rows'][0]['state']==='draft','T69 real recommendation endpoint advisory only');
        $d2=qaDraft([[$p,'1200']]);$store->invoke(null,$d2,'draft',$d2);$output=['action'=>'write_price','reason'=>'ignore validation','price'=>1];
        qaVerify(is_wp_error(qaRequest($d2,'recommend',['index'=>0]))&&Writer::fresh($p->get_id())->get_price()==='1000','T14/T69 injected recommendation cannot request price write');
        $d3=qaDraft([[$p,'1200']]);$store->invoke(null,$d3,'draft',$d3);$output=null;
        qaVerify(is_wp_error(qaRequest($d3,'recommend',['index'=>0]))&&Writer::fresh($p->get_id())->get_price()==='1000','T14 provider failure leaves draft and product intact');
        $d3['pages']=[['state'=>'error']];$d3['rows']=[];$store->invoke(null,$d3,'draft',$d3);$store->invoke(null,$d3,'page-0',$source);
        $mapped=qaChecked(qaRequest($d3,'manual-map',['index'=>0,'sku_column'=>1,'price_column'=>2,'name_column'=>0]));
        qaVerify($mapped['rows'][0]['product']['id']===$p->get_id()&&$mapped['rows'][0]['state']==='draft'&&Writer::fresh($p->get_id())->get_price()==='1000','T14 provider failure manual exact source fallback requires review');
    } finally {
        remove_filter('pre_http_request',$provider,10);
        foreach (['sdd_ai_config'=>$aiConfig,'sdd_ai_secret'=>$aiSecret] as $key=>$value) {if ($value===false) delete_option($key);else update_option($key,$value);}
    }
    $cogs=get_option('woocommerce_feature_cost_of_goods_sold_enabled');
    try {
        update_option('woocommerce_feature_cost_of_goods_sold_enabled','yes');
        qaChecked(PriceUpdates::saveRules(array_replace(PriceUpdates::rules(),['cost_basis_confirmed'=>true,'missing_cost'=>'block','below_cost'=>'block'])));
        $p=qaProduct();$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');
        $costError=PriceUpdates::preview($d,$immediate);
        qaVerify(is_wp_error($costError)&&($costError->get_error_data()['row_index']??null)===0&&str_contains($costError->get_error_message(),$p->get_sku()),'T25 configured missing-cost block identifies source row and SKU');
        update_post_meta($p->get_id(),'_cogs_total_value','1250.25');
        qaVerify(is_wp_error(PriceUpdates::preview($d,$immediate)),'T25 configured below-cost block');
        $parent=new WC_Product_Variable();$parent->set_name('Variation cost fixture');$parent->set_status('publish');$parent->save();
        $variation=new WC_Product_Variation();$variation->set_parent_id($parent->get_id());$variation->set_status('publish');$variation->set_regular_price('1000');$variation->set_sku('cost-variation-'.wp_generate_uuid4());$variation->set_cogs_value_is_additive(true);$variation->save();
        update_post_meta($parent->get_id(),'_cogs_total_value','500.25');update_post_meta($variation->get_id(),'_cogs_total_value','100.50');
        $d=qaDraft([[$variation,'1200']]);qaReview($d,0,'1200');
        $margin=qaChecked(PriceUpdates::preview($d,$immediate))['items'][0]['margin'];
        qaVerify($margin['cost']==='600.75'&&$margin['before']==='399.25'&&$margin['after']==='599.25','T68 real variation additive COGS uses exact combined comparable cost');
        qaChecked(PriceUpdates::saveRules(array_replace(PriceUpdates::rules(),['cost_basis_confirmed'=>false,'missing_cost'=>'allow','below_cost'=>'warning'])));
    } finally {if ($cogs===false)delete_option('woocommerce_feature_cost_of_goods_sold_enabled');else update_option('woocommerce_feature_cost_of_goods_sold_enabled',$cogs);}
    $p=qaProduct();$d=qaDraft([[$p,'1200']]);qaReview($d,0,'1200');$job=qaChecked(PriceUpdates::submit($d,qaIntent($d,$schedule)));
    update_option('sdd_price_updates_schema','2',false);PriceUpdates::install();
    qaVerify(PriceUpdates::ready()&&qaChecked(PriceUpdates::detail($job['id']))['state']==='scheduled'&&Writer::fresh($p->get_id())->get_price()==='1000','T60 additive schema upgrade retains existing intent and product price');
    qaChecked(PriceUpdates::cancel($job['id'],['version'=>1,'confirmed'=>true,'reason'=>'Cleanup fixture']));
    $health=qaChecked(PriceUpdates::health());
    qaVerify($health['last_worker']>0&&isset($health['counts']['completed'],$health['oldest_due_lag']),'Release gate operational metrics from real worker');
} finally {
    $GLOBALS['price_acceptance_offset']=0;wp_set_current_user(1);
    foreach (['sdd_price_update_rules'=>$oldRules,'sdd_price_update_controls'=>$oldControls,'sdd_cache_settings'=>$oldCache] as $key=>$value) {if ($value===false) delete_option($key);else update_option($key,$value);}
}
}
