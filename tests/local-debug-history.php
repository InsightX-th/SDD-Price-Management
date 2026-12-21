<?php
/** Run using WP-CLI eval-file on a disposable local installation with WooCommerce active. */
use SDD\{CachePurge, CacheSchema, CloudflareClient, DebugHistory};
global $wpdb;

if (wp_get_environment_type() !== 'local' || home_url('/') !== 'https://fixture.test/') {
    throw new RuntimeException('Disposable fixture site required.');
}

function debugCheck(bool $condition, string $label): void {
    if (!$condition) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

function debugUser(int $id): void {
    wp_set_current_user($id);
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($id, time() + 300, 'logged_in');
}

function debugRequest(string $method, string $path, array $query = [], ?array $body = null, bool $nonce = true): WP_REST_Response {
    $request = new WP_REST_Request($method, '/sdd/v1/' . $path);
    $request->set_query_params($query);
    if ($nonce) { $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest')); }
    if ($body !== null) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));
    }
    $server = rest_get_server();
    return apply_filters('rest_post_dispatch', $server->dispatch($request), $server, $request);
}

debugUser((int)get_user_by('login', 'fixtureadmin')->ID);
DebugHistory::migrate();
debugCheck(get_option('sdd_debug_schema_version') === '3', 'Debug migration creates isolated storage');
debugCheck(debugRequest('GET', 'debug/rest')->get_data()['enabled'] === false, 'REST starts disabled');
debugCheck(debugRequest('GET', 'session')->get_status() === 200, 'normal session API works');
debugCheck(debugRequest('GET', 'debug/rest')->get_data()['items'] === [], 'disabled REST does not log');
debugCheck(debugRequest('POST', 'debug/rest', [], ['enabled' => true])->get_status() === 200, 'administrator enables REST history');

for ($i = 0; $i < 26; $i++) { debugRequest('GET', 'session', ['secret' => 'fixture-query']); }
debugRequest('GET', 'session', [], null, false);
debugRequest('POST', 'products/987654321/field', [], ['secret' => 'fixture-body']);
$serverError = static function ($result, $handler, $request) {
    return $request->get_route() === '/sdd/v1/session' ? new WP_Error('fixture', 'fixture-response', ['status' => 503]) : $result;
};
add_filter('rest_request_after_callbacks', $serverError, 10, 3);
debugRequest('GET', 'session');
remove_filter('rest_request_after_callbacks', $serverError, 10);
$first = debugRequest('GET', 'debug/rest')->get_data();
$second = debugRequest('GET', 'debug/rest', ['page' => '2'])->get_data();
debugCheck($first['has_more'] && count($first['items']) === 25 && count($second['items']) === 4, 'REST pagination excludes its own reads');
$session = debugRequest('GET', 'debug/rest', ['route' => 'GET /sdd/v1/session', 'status' => '2xx'])->get_data();
$denied = debugRequest('GET', 'debug/rest', ['status' => '4xx'])->get_data()['items'];
$failed = debugRequest('GET', 'debug/rest', ['status' => '5xx'])->get_data()['items'];
debugCheck(count($session['items']) === 25 && $session['has_more'] && array_map('intval', array_column($denied, 'status')) === [400, 403] && (int)$failed[0]['status'] === 503, 'REST logs success, invalid input, permission denial and server errors');
debugCheck($denied[0]['route'] === '/sdd/v1/products/{id}/field' && !preg_match('/987654321|fixture-query|fixture-body|fixture-response/', wp_json_encode([$first, $second])), 'REST omits request identifiers and raw content');

$emptyCloud = debugRequest('GET', 'debug/cloudflare')->get_data();
debugCheck($emptyCloud['items'] === [] && isset($emptyCloud['queue_state']), 'empty Cloudflare history exposes queue state');
$httpCalls = 0;
$httpStatus = 200;
add_filter('pre_http_request', static function ($result, $args, $url) use (&$httpCalls, &$httpStatus) {
    if (!str_starts_with($url, 'https://api.cloudflare.com/')) { return new WP_Error('fixture_no_network'); }
    $httpCalls++;
    $started = DebugHistory::listing('cloudflare', [])['items'][0];
    debugCheck($started['outcome'] === 'started' && (int)$started['status'] === 0, 'attempt is visible before Cloudflare responds');
    if (!$httpStatus) { return new WP_Error('fixture_network', 'fixture-response'); }
    return ['headers' => $httpStatus === 429 ? ['retry-after' => '60'] : [],
        'response' => ['code' => $httpStatus],
        'body' => wp_json_encode(['success' => $httpStatus === 200, 'diagnostic' => 'fixture-response'])];
}, 10, 3);
$zone = str_repeat('a', 32);
$token = 'fixture-private-token';
debugCheck(!is_wp_error(CloudflareClient::connect(['zone_id' => $zone, 'api_token' => $token])), 'connection check uses mocked Cloudflare');
$files = [['url' => 'https://fixture.test/fixture-private-target/'], ['url' => 'https://fixture.test/fixture-prefix/', 'kind' => 'prefix']];
debugCheck(CloudflareClient::purge($files, $zone, [17, 18, 17])['ok'], 'URL and prefix batches return success');
$httpStatus = 429;
debugCheck(CloudflareClient::purge([$files[0]], $zone, [17])['retry_after'] === 60, 'logging preserves Retry-After');
$httpStatus = 0;
debugCheck(CloudflareClient::purge([$files[0]], $zone, [18])['code'] === 'network', 'logging preserves network failure');
$cloud = debugRequest('GET', 'debug/cloudflare')->get_data()['items'];
debugCheck($httpCalls === 5 && count($cloud) === 5 && array_column($cloud, 'outcome') === ['unconfirmed','rejected','accepted','accepted','accepted'], 'one history entry per HTTP attempt');
debugCheck($cloud[2]['job_ids'] === ['17','18'] && $cloud[2]['target_kind'] === 'prefixes' && $cloud[4]['origin'] === 'connection', 'Cloudflare history links every affected job and distinguishes connection checks');
debugCheck(!preg_match('/fixture-private|fixture-response|fixture-prefix|a{32}/', wp_json_encode($cloud)), 'Cloudflare history omits tokens, zone, URLs and body');

debugCheck(CacheSchema::migrate(), 'cache queue schema is available');
update_option('sdd_cache_settings', array_replace(CachePurge::settings(), ['dry_run'=>false,'dispatch_enabled'=>false]), false);
$httpStatus = 200;
$queue = CacheSchema::table('outbox');
$targets = CacheSchema::table('targets');
$fixtureJob = static function () use ($wpdb, $queue, $targets, $zone): int {
    $snapshot=['home'=>home_url('/'),'zone'=>$zone,'pretty'=>true,'pagination_base'=>'page','devices'=>[''],'entries'=>[]];
    $wpdb->insert($queue, [
        'item_id'=>wp_generate_uuid4(),'operation_id'=>wp_generate_uuid4(),'product_id'=>100,'source'=>'inline',
        'mode'=>'live','status'=>'processing','snapshot_json'=>wp_json_encode($snapshot),
        'enumerated'=>1,'created_at'=>time(),'updated_at'=>time(),
    ]);
    $job=(int)$wpdb->insert_id;
    $payload=wp_json_encode(['url'=>home_url('/fixture-backlog/')]);
    $wpdb->insert($targets, [
        'outbox_id'=>$job,'target_hash'=>hash('sha256',$payload),'payload_json'=>$payload,
        'status'=>'pending','next_attempt_at'=>0,
    ]);
    return $job;
};
$old=$fixtureJob();
$preview=debugRequest('POST','cache-backlog',[],['action'=>'preview'])->get_data();
$new=$fixtureJob();
$run=debugRequest('POST','cache-backlog',[],['action'=>'start','id'=>$preview['id'],'pace'=>'once'])->get_data()['run'];
CachePurge::dispatch();
$log=debugRequest('GET','debug/cloudflare',['run_id'=>$run['id']])->get_data()['items'];
debugCheck(count($log)===1 && $log[0]['origin']==='backlog' && $log[0]['run_id']===$run['id'] && $log[0]['job_ids']=== [(string)$old],
    'Real REST starts a scoped dispatch and links the correct job in Debug');
debugCheck($wpdb->get_var($wpdb->prepare("SELECT status FROM $queue WHERE id=%d",$new))==='processing'
    && debugRequest('GET','cache-backlog')->get_data()['run']['state']==='finished', 'Finishing one run keeps newer jobs out');
$wpdb->delete($targets,['outbox_id'=>$new]);
$wpdb->delete($targets,['outbox_id'=>$old]);
$wpdb->delete($queue,['id'=>$new]);
$wpdb->delete($queue,['id'=>$old]);

$item = new WC_Product_Simple();
$item->set_name('Public probe fixture');
$item->set_status('publish');
$item->set_regular_price('100');
$item->save();
$probeRoute = 'debug/cloudflare-test/'.$item->get_id();
$beforeProbe = $httpCalls;
$connectionBeforeProbe = get_option('sdd_cf_connection');
$preview = debugRequest('GET', $probeRoute);
debugCheck($preview->get_status()===200 && $httpCalls===$beforeProbe, 'Probe preview resolves the product URL without purging');
$url = $preview->get_data()['url'];
debugCheck(debugRequest('POST', $probeRoute, [], ['url'=>'https://elsewhere.example/'])->get_status()===409
    && $httpCalls===$beforeProbe, 'Probe rejects a changed or arbitrary URL');
$probe = debugRequest('POST', $probeRoute, [], ['url'=>$url])->get_data();
$probeLog = debugRequest('GET', 'debug/cloudflare')->get_data()['items'][0];
debugCheck($probe['ok'] && $probe['http_status']===200 && $probeLog['origin']==='probe' && $probeLog['job_ids']===[]
    && $httpCalls===$beforeProbe+1 && get_option('sdd_cf_connection')===$connectionBeforeProbe, 'Probe sends one real-shaped request with independent Debug history and leaves credentials intact');
debugCheck(debugRequest('POST', $probeRoute, [], ['url'=>$url])->get_status()===429 && $httpCalls===$beforeProbe+1, 'Rapid repeats cannot send a second test');
wp_update_post(['ID'=>$item->get_id(),'post_password'=>'fixture-private']);
debugCheck(debugRequest('GET', $probeRoute)->get_status()===404, 'Probe rejects password-protected products');

$purgeAllRoute = 'debug/cloudflare-purge-all';
$beforeAll = $httpCalls;
debugCheck(debugRequest('POST',$purgeAllRoute,[],['hostname'=>'wrong.fixture.test'])->get_status()===400
    && $httpCalls===$beforeAll, 'Zone-wide purge requires confirmation of the current site');
delete_option('sdd_cf_probe_after');
update_option('sdd_debug_schema_version','unavailable',false);
$reject = debugRequest('POST',$purgeAllRoute,[],['hostname'=>'fixture.test']);
debugCheck($reject->get_status()===503 && $httpCalls===$beforeAll, 'Zone-wide purge does not send without a history entry');
update_option('sdd_debug_schema_version','3',false);
delete_option('sdd_cf_probe_after');
$payload = null;
add_filter('pre_http_request', static function ($pre,$args,$url) use (&$payload) {
    if (str_starts_with($url,'https://api.cloudflare.com/')) { $payload=json_decode($args['body'],true); }
    return $pre;
}, 9, 3);
$all = debugRequest('POST',$purgeAllRoute,[],['hostname'=>'fixture.test'])->get_data();
$logAll = debugRequest('GET','debug/cloudflare')->get_data()['items'][0];
debugCheck($all['ok'] && $all['http_status']===200 && $payload===['purge_everything'=>true] && $httpCalls===$beforeAll+1
    && $logAll['origin']==='purge_all' && $logAll['target_kind']==='everything' && $logAll['outcome']==='accepted',
    'Zone-wide purge sends one Cloudflare request and records the result');
debugCheck(debugRequest('POST',$purgeAllRoute,[],['hostname'=>'fixture.test'])->get_status()===429
    && $httpCalls===$beforeAll+1, 'Zone-wide purge cannot bypass the cooldown');

$manager = get_user_by('login', 'fixturemanager')->ID ?? wp_insert_user(['user_login' => 'fixturemanager', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager']);
debugUser((int)$manager);
debugCheck(debugRequest('GET', 'debug/rest')->get_status() === 200 && debugRequest('GET', 'debug/cloudflare')->get_status() === 200
    && debugRequest('POST', 'debug/rest', [], ['enabled' => false])->get_status() === 403
    && debugRequest('GET', 'cache-backlog')->get_status() === 200
    && debugRequest('GET', $probeRoute)->get_status() === 404
    && debugRequest('POST',$purgeAllRoute,[],['hostname'=>'wrong.fixture.test'])->get_status()===400, 'shop manager has equal Cloudflare access while REST logging remains administrator-only');
$customer = get_user_by('login', 'fixturecustomer')->ID ?? wp_insert_user(['user_login' => 'fixturecustomer', 'user_pass' => wp_generate_password(), 'role' => 'customer']);
debugUser((int)$customer);
debugCheck(debugRequest('GET', 'debug/rest')->get_status() === 403 && debugRequest('GET', 'debug/cloudflare')->get_status() === 403, 'customer cannot read either history');
