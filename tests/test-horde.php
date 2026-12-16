<?php
require __DIR__ . '/bootstrap.php';
// AI Horde client: submit, poll, fetch result, and the error paths. HTTP is scripted per test.
class WP_Error { public $c, $m, $d; function __construct($c,$m='',$d=''){ $this->c=$c; $this->m=$m; $this->d=$d; } function get_error_message(){ return $this->m; } function get_error_data(){ return $this->d; } function get_error_code(){ return $this->c; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
$GLOBALS['opt']=[]; $GLOBALS['script']=[]; $GLOBALS['calls']=[];
function get_option($k,$d=[]){ return $GLOBALS['opt'][$k] ?? $d; }
function wp_parse_args($a,$d){ return array_merge($d,$a); }
function apply_filters($h,$v){ return 'gap_horde_poll_interval'===$h ? 0 : $v; }
function wp_json_encode($x){ return json_encode($x); }
function wp_strip_all_tags($s){ return strip_tags($s); }
function wp_remote_request($url,$args){
	$GLOBALS['calls'][]=['method'=>$args['method'],'path'=>substr($url,strlen('https://aihorde.net/api/v2/')),'body'=>isset($args['body'])?json_decode($args['body'],true):null,'headers'=>$args['headers']];
	return array_shift($GLOBALS['script']) ?? ['code'=>500,'body'=>'{"message":"unscripted"}'];
}
function wp_remote_retrieve_response_code($r){ return $r['code']; }
function wp_remote_retrieve_body($r){ return $r['body']; }
require GAP_TEST_PLUGIN.'/includes/class-gap-plugin.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-image-client.php';

function run($settings,$script){ $GLOBALS['opt']['gap_settings']=$settings+['api_key'=>'gsk_x','image_provider'=>'horde']; $GLOBALS['script']=$script; $GLOBALS['calls']=[]; return GAP_Image_Client::generate('A detective office at night'); }
function r($code,$data){ return ['code'=>$code,'body'=>json_encode($data)]; }
$paths = fn()=>array_map(fn($c)=>$c['method'].' '.$c['path'],$GLOBALS['calls']);

$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','image_provider'=>'horde'];
ok(GAP_Plugin::images_supported(),'horde works without any key');

// Happy path: queued, waiting, done -> R2 URL.
$res = run([], [ r(202,['id'=>'abc']), r(200,['done'=>false,'is_possible'=>true]), r(200,['done'=>true]), r(200,['generations'=>[['img'=>'https://r2.example/x.webp','censored'=>false]]]) ]);
ok(!is_wp_error($res) && $res['url']==='https://r2.example/x.webp' && $res['b64']==='', 'URL result returned');
ok($paths()===['POST generate/async','GET generate/check/abc','GET generate/check/abc','GET generate/status/abc'], 'submit, poll twice, one status read');
$c0=$GLOBALS['calls'][0];
ok($c0['headers']['apikey']==='0000000000', 'anonymous key when none set');
ok(0===strpos($c0['headers']['Client-Agent'],'ai-auto-poster:'), 'Client-Agent sent');
ok($c0['body']['models']===array_map('trim',explode(',',GAP_Plugin::HORDE_MODELS)) && count($c0['body']['models'])>1 && $c0['body']['params']['width']===1024 && $c0['body']['params']['height']===576, 'default model and 1024x576');
ok($c0['body']['params']['width']%64===0 && $c0['body']['params']['height']%64===0, 'size is a multiple of 64');
ok($c0['body']['censor_nsfw']===true && $c0['body']['nsfw']===false && $c0['body']['slow_workers']===true, 'safe flags; slow workers allowed');

// Base64 result, custom key, empty model = any.
$res = run(['horde_key'=>'mykey','horde_model'=>''], [ r(202,['id'=>'b']), r(200,['done'=>true]), r(200,['generations'=>[['img'=>'UklGRg==']]]) ]);
ok(!is_wp_error($res) && $res['b64']==='UklGRg==' && $res['url']==='', 'base64 result returned');
ok($GLOBALS['calls'][0]['headers']['apikey']==='mykey' && !isset($GLOBALS['calls'][0]['body']['models']), 'own key; no models restriction');

// Kudos upfront -> retry smaller.
$res = run([], [ r(403,['message'=>'needs kudos','rc'=>'KudosUpfront']), r(202,['id'=>'s']), r(200,['done'=>true]), r(200,['generations'=>[['img'=>'https://r2.example/s.webp']]]) ]);
ok(!is_wp_error($res) && $GLOBALS['calls'][1]['body']['params']['width']===704 && $GLOBALS['calls'][1]['body']['params']['height']===384, 'KudosUpfront -> retried at 704x384');

// Other submit error is not retried.
$res = run([], [ r(401,['message'=>'Invalid API Key','rc'=>'InvalidAPIKey']) ]);
ok(is_wp_error($res) && false!==strpos($res->get_error_message(),'Invalid API Key') && count($GLOBALS['calls'])===1, 'invalid key: error, no retry');

// No workers for model -> cancel and explain.
$res = run([], [ r(202,['id'=>'n']), r(200,['done'=>false,'is_possible'=>false]), r(200,[]) ]);
ok(is_wp_error($res) && false!==strpos($res->get_error_message(),'AlbedoBase') && end($GLOBALS['calls'])['method']==='DELETE', 'impossible job: cancelled, model named');

// Faulted.
$res = run([], [ r(202,['id'=>'f']), r(200,['done'=>true,'faulted'=>true]) ]);
ok(is_wp_error($res) && count($GLOBALS['calls'])===2, 'faulted job -> error before status read');

// Censored.
$res = run([], [ r(202,['id'=>'c']), r(200,['done'=>true]), r(200,['generations'=>[['img'=>'https://r2.example/c.webp','censored'=>true]]]) ]);
ok(is_wp_error($res), 'censored image -> error');

// Request dropped by the Horde while queued -> retryable "expired" error.
$res = run([], [ r(202,['id'=>'e']), r(404,['message'=>'Request not found','rc'=>'RequestNotFound']) ]);
ok(is_wp_error($res) && 'gap_horde_expired'===$res->c && GAP_Image_Client::is_retryable($res), 'expired request -> retryable error');
$res = run([], [ r(202,['id'=>'n2']), r(200,['done'=>false,'is_possible'=>false]), r(200,[]) ]);
ok(GAP_Image_Client::is_retryable($res), 'no workers -> retryable');
$res = run([], [ r(401,['message'=>'Invalid API Key','rc'=>'InvalidAPIKey']) ]);
ok(!GAP_Image_Client::is_retryable($res), 'invalid key -> not retryable');
$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','horde_model'=>'AlbedoBase XL (SDXL)'];
ok(GAP_Plugin::settings()['horde_model']===GAP_Plugin::HORDE_MODELS, 'old single-model default upgraded to the model list');
$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','horde_model'=>'Juggernaut XL'];
ok(GAP_Plugin::settings()['horde_model']==='Juggernaut XL', 'custom model kept');

// Progress reported while waiting.
$GLOBALS['gap_actions']=[];
run([], [ r(202,['id'=>'p']), r(200,['done'=>false,'queue_position'=>3,'wait_time'=>40]), r(200,['done'=>false,'processing'=>1]), r(200,['done'=>true]), r(200,['generations'=>[['img'=>'https://r2.example/p.webp']]]) ]);
$stages = array_map(fn($a)=>$a[1][0], array_filter($GLOBALS['gap_actions'], fn($a)=>'gap_progress'===$a[0]));
ok(array_values($stages)===['AI Horde: position 3 in the queue, about 40 s left','AI Horde: the image is being generated'], 'queue position, then generating, reported');

gap_test_done();
