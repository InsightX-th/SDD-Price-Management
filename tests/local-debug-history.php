<?php
/** Run using WP-CLI eval-file on a disposable local installation with WooCommerce active. */
use SDD\{CloudflareClient, DebugHistory};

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
debugCheck(get_option('sdd_debug_schema_version') === '1', 'Debug migration creates isolated storage');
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

$manager = get_user_by('login', 'fixturemanager')->ID ?? wp_insert_user(['user_login' => 'fixturemanager', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager']);
debugUser((int)$manager);
debugCheck(debugRequest('GET', 'debug/rest')->get_status() === 200 && debugRequest('GET', 'debug/cloudflare')->get_status() === 403
    && debugRequest('POST', 'debug/rest', [], ['enabled' => false])->get_status() === 403, 'shop manager can read REST history only');
$customer = get_user_by('login', 'fixturecustomer')->ID ?? wp_insert_user(['user_login' => 'fixturecustomer', 'user_pass' => wp_generate_password(), 'role' => 'customer']);
debugUser((int)$customer);
debugCheck(debugRequest('GET', 'debug/rest')->get_status() === 403 && debugRequest('GET', 'debug/cloudflare')->get_status() === 403, 'customer cannot read either history');
