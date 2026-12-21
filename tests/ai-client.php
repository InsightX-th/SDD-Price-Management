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
function wp_remote_request($url,$args){global $result;return $result;}
function is_wp_error($r){return false;}
function wp_remote_retrieve_response_code($r){return $r[0];}
function wp_remote_retrieve_body($r){return json_encode($r[1]);}
function check($value,$name){if(!$value)throw new \RuntimeException($name);echo "PASS $name\n";}
$result=[200,['data'=>[['id'=>'Test'],['id'=>'Test'],['id'=>'vendor/model-A']]]];
$r=AIClient::test('connection');
check(!$r['ok']&&$r['models']===['Test','vendor/model-A'],'exact model ID and distinct choices');
$result[1]['data'][]=['id'=>'test'];
check(AIClient::test('connection')['ok'],'configured model listed');
foreach([404,502,401] as $status){
    $result=[$status,['error'=>['message'=>'model dummy']]];
    $r=AIClient::test('model');
    check(!$r['ok']&&str_contains($r['message'],"$status")&&!str_contains($r['message'],'dummy'),'safe diagnostic '.$status);
}
