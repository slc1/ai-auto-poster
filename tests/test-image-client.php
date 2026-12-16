<?php
require __DIR__ . '/bootstrap.php';
$GLOBALS['opt']=[]; $GLOBALS['last']=null; $GLOBALS['resp']=null;
class WP_Error { public $m; function __construct($c,$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function get_option($k,$d=[]){ return $GLOBALS['opt'][$k] ?? $d; }
function wp_parse_args($a,$d){ return array_merge($d,$a); }
function wp_json_encode($x){ return json_encode($x); }
function wp_strip_all_tags($s){ return strip_tags($s); }
function wp_remote_post($url,$args){ $GLOBALS['last']=['url'=>$url,'body'=>json_decode($args['body'],true),'auth'=>$args['headers']['Authorization']]; return $GLOBALS['resp']; }
function wp_remote_retrieve_response_code($r){ return $r['code']; }
function wp_remote_retrieve_body($r){ return $r['body']; }
function wp_remote_retrieve_header($r,$h){ return $r['type']; }
require GAP_TEST_PLUGIN.'/includes/class-gap-plugin.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-image-client.php';

$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x'];
ok(GAP_Plugin::settings()['image_provider']==='none','groq default: images off');
$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','image_provider'=>'cloudflare'];
ok(GAP_Plugin::images_problem()!=='','cloudflare without creds -> problem');
$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','image_provider'=>'cloudflare','cf_account'=>'acc1','cf_token'=>'tok'];
ok(GAP_Plugin::images_supported(),'cloudflare with creds -> supported');
$GLOBALS['resp']=['code'=>200,'type'=>'application/json','body'=>json_encode(['result'=>['image'=>'QUJD'],'success'=>true])];
$r=GAP_Image_Client::generate('a cat');
ok(($r['b64']??'')==='QUJD','cloudflare JSON image parsed');
ok($GLOBALS['last']['url']==='https://api.cloudflare.com/client/v4/accounts/acc1/ai/run/@cf/black-forest-labs/flux-1-schnell','cloudflare URL');
ok($GLOBALS['last']['body']['steps']===8 && $GLOBALS['last']['auth']==='Bearer tok','schnell steps + auth');
$GLOBALS['resp']=['code'=>200,'type'=>'image/png','body'=>"\x89PNG"];
$r=GAP_Image_Client::generate('x'); ok(($r['b64']??'')===base64_encode("\x89PNG"),'binary image response encoded');
$GLOBALS['resp']=['code'=>429,'type'=>'application/json','body'=>json_encode(['errors'=>[['message'=>'daily free allocation exceeded']]])];
$r=GAP_Image_Client::generate('x'); ok(is_wp_error($r) && strpos($r->m,'daily free allocation')!==false,'cloudflare error message surfaced: '.(is_wp_error($r)?$r->m:''));

$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','image_provider'=>'openai','openai_key'=>'sk-1'];
$GLOBALS['resp']=['code'=>200,'type'=>'application/json','body'=>json_encode(['data'=>[['b64_json'=>'WFla']]])];
$r=GAP_Image_Client::generate('x');
ok(($r['b64']??'')==='WFla','openai b64 parsed');
$b=$GLOBALS['last']['body'];
ok(!isset($b['response_format']) && $b['quality']==='low' && $b['model']==='gpt-image-1-mini' && $b['size']==='1536x1024','gpt-image body: no response_format, low quality, landscape');
$GLOBALS['opt']['gap_settings']['openai_model']='dall-e-3';
GAP_Image_Client::generate('x'); $b=$GLOBALS['last']['body'];
ok($b['response_format']==='b64_json' && !isset($b['quality']) && $b['size']==='1792x1024','dall-e-3 body');

$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','image_provider'=>'xai'];
ok(GAP_Plugin::images_problem()!=='','xai images with groq key -> problem');
gap_test_done();
