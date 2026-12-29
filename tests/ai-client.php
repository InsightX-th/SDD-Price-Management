<?php
/** Offline transport fixtures. No WordPress or real API credentials. */
namespace SDD;
if (defined('ABSPATH') || PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/ai-client.php';
define('SDD_AI_KEY','dummy');
define('SDD_AI_URL','https://mock.invalid/v1');
function get_option($key,$default){return ['enabled'=>true,'url'=>SDD_AI_URL,'model'=>'test'];}
function sanitize_text_field($s){return trim(strip_tags($s));}
function wp_json_encode($value){return json_encode($value);}
function wp_remote_request($url,$args){global $result,$sent;$sent=[$url,$args];return $result;}
function is_wp_error($r){return false;}
function wp_remote_retrieve_response_code($r){return $r[0];}
function wp_remote_retrieve_body($r){return json_encode($r[1]);}
function check($value,$name){if(!$value)throw new \RuntimeException($name);echo "PASS $name\n";}
$result=[200,['data'=>[['id'=>'Test'],['id'=>'Test'],['id'=>'vendor/model-A']]]];
$r=AIClient::test('connection');
check(!$r['ok']&&$r['models']===['Test','vendor/model-A'],'exact model ID and distinct choices');
$result[1]['data'][]=['id'=>'test'];
check(AIClient::test('connection')['ok'],'configured model listed');
$result=[404,['error'=>['message'=>'Cannot POST /v1/chat/completions private']]];
$r=AIClient::test('model','','vendor/model-A');
check($r['status']===404&&str_contains($r['message'],'ไม่พบเส้นทาง')&&!str_contains($r['message'],'private'),'listed model can fail on missing route');
check($sent[0]===SDD_AI_URL.'/chat/completions'&&json_decode($sent[1]['body'],true)['model']==='vendor/model-A'&&AIClient::settings()['model']==='test','preview uses selected model without saving');
$result=[404,['error'=>['code'=>'model_not_found']]];
check(str_contains(AIClient::test('model')['message'],'ไม่พบโมเดล'),'missing model distinguished from missing route');
$result=[400,['error'=>['message'=>'Send image_url content for model private']]];
$r=AIClient::test('json');
check(str_contains($r['message'],'image_url')&&!str_contains($r['message'],'private'),'image-only model rejects OCR text');
$result=[400,['error'=>['param'=>'response_format']]];
check(str_contains(AIClient::test('json')['message'],'response_format'),'structured request rejected');
$strict=json_decode($sent[1]['body'],true);
$result=[200,['choices'=>[['message'=>['content'=>'{"ok":true}']]]]];
check(AIClient::test('json_plain')['ok'],'plain JSON sample validated');
unset($strict['response_format']);
check(json_decode($sent[1]['body'],true)===$strict,'only response_format removed');
$result[1]['choices'][0]['message']['content']='{"ok":"true"}';
check(!AIClient::test('json_plain')['ok'],'plain JSON must return boolean');
check(!AIClient::test('model','',[])['ok'],'invalid preview ID rejected');
foreach([404,502,401] as $status){
    $result=[$status,['error'=>['message'=>'model dummy']]];
    $r=AIClient::test('model');
    check(!$r['ok']&&str_contains($r['message'],"$status")&&!str_contains($r['message'],'dummy'),'safe diagnostic '.$status);
}
check(AIClient::recommendationResult('{"action":"keep_current","reason":"ตรวจราคาต้นฉบับ"}')['action']==='keep_current','AI recommendation allowed advisory action');
try {AIClient::recommendationResult('{"action":"set_price","reason":"guess","price":10}');throw new \LogicException('Unsafe recommendation accepted');}
catch (\RuntimeException $e) {check(true,'AI recommendation rejects invented price operation');}
