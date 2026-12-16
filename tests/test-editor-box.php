<?php
require __DIR__ . '/bootstrap.php';
// Post editor box: the status it reports and the checks before an image is queued.
class Json_Exit extends Exception { public $ok, $data; function __construct($ok,$data){ $this->ok=$ok; $this->data=$data; } }
function wp_send_json_success($d=null){ throw new Json_Exit(true,$d); }
function wp_send_json_error($d=null,$c=null){ throw new Json_Exit(false,$d); }
function current_user_can(){ return true; }
function check_ajax_referer(){ return true; }
function add_action(){} function add_filter(){}
function human_time_diff($a,$b){ return '2 mins'; }
function wp_date($f,$t){ return date($f,$t); }
function spawn_cron(){ $GLOBALS['spawned']=true; }
function get_option($k,$d=false){ return $GLOBALS['options'][$k] ?? $d; }
function get_post($id){ return $GLOBALS['posts'][(int)$id] ?? null; }
function has_post_thumbnail($id){ return !empty($GLOBALS['thumbs'][$id]); }
function get_post_thumbnail_id($id){ return $GLOBALS['thumbs'][$id] ?? 0; }
function _wp_post_thumbnail_html($t,$p){ return "<img data-id=\"$t\">"; }
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function post_type_supports($t,$f){ return true; }
function delete_post_meta($id,$k){ unset($GLOBALS['meta'][$id][$k]); }
function wp_next_scheduled($h,$a){ return $GLOBALS['next'][$a[0]] ?? false; }
class GAP_Plugin { static function supports_type($t){ return in_array($t, $GLOBALS['types'] ?? ['post'], true); } static function images_problem(){ return $GLOBALS['problem']; } static function images_supported(){ return ''===$GLOBALS['problem']; } }
class GAP_Scheduler { const HOOK_IMAGE='gap_image_post'; static function queue_image($id,$delay=0,$replace=false){ $GLOBALS['next'][$id]=time(); $GLOBALS['replace'][$id]=$replace; return true; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-jobs.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-admin.php';

function reset_state(){
	$GLOBALS['posts']=[ 5=>(object)['ID'=>5,'post_type'=>'post','post_status'=>'draft'], 6=>(object)['ID'=>6,'post_type'=>'post','post_status'=>'auto-draft'], 7=>(object)['ID'=>7,'post_type'=>'page','post_status'=>'publish'] ];
	$GLOBALS['thumbs']=[]; $GLOBALS['meta']=[]; $GLOBALS['next']=[]; $GLOBALS['replace']=[]; $GLOBALS['options']=[]; $GLOBALS['problem']=''; $GLOBALS['spawned']=false;
}
function status($id){ $m=new ReflectionMethod('GAP_Admin','post_image_status'); return $m->invoke(null,$id); }
function ajax($action,$id){ $_POST=['post'=>$id,'nonce'=>'x']; try { GAP_Admin::$action(); } catch (Json_Exit $e) { return $e; } return null; }

reset_state();
ok('idle'===status(5)['state'], 'no image, nothing queued -> idle');

$GLOBALS['options']['gap_job_image_5']=['type'=>'image','id'=>5,'started'=>time()-120,'updated'=>time(),'stage'=>'AI Horde: position 3 in the queue, about 40 s left'];
$s=status(5);
ok('running'===$s['state'] && false!==strpos($s['text'],'position 3'), 'running -> current step shown');

reset_state(); $GLOBALS['next'][5]=time()+120;
ok('queued'===status(5)['state'], 'scheduled -> queued');

reset_state(); $GLOBALS['thumbs'][5]=44;
$s=status(5);
ok('done'===$s['state'] && 44===$s['thumb'] && false!==strpos($s['html'],'data-id="44"'), 'thumbnail -> done with id and classic-editor HTML');

reset_state(); $GLOBALS['meta'][5]['_gap_image_last']=['level'=>'error','message'=>'AI Horde HTTP 503'];
ok('failed'===status(5)['state'] && 'AI Horde HTTP 503'===status(5)['text'], 'last error shown');

// Queueing.
reset_state(); $GLOBALS['meta'][5]['_gap_image_last']=['level'=>'error','message'=>'old'];
$r=ajax('ajax_post_image',5);
ok($r->ok && 'queued'===$r->data['state'] && $GLOBALS['spawned'], 'queued and cron kicked');
ok(!isset($GLOBALS['meta'][5]['_gap_image_last']), 'old error cleared on a new attempt');

reset_state();
$r=ajax('ajax_post_image',6);
ok(!$r->ok && false!==strpos($r->data['message'],'Save the post first'), 'unsaved post refused');

reset_state(); $GLOBALS['thumbs'][5]=44;
$r=ajax('ajax_post_image',5);
ok(!$r->ok && empty($GLOBALS['next']), 'saved post with an image refused');

reset_state(); $GLOBALS['problem']='The OpenAI API key is not set.';
$r=ajax('ajax_post_image',5);
ok(!$r->ok && 'The OpenAI API key is not set.'===$r->data['message'], 'images not configured -> reason returned');

// Regenerate.
reset_state(); $GLOBALS['thumbs'][5]=44; $_POST=[];
$r=(function(){ $_POST=['post'=>5,'nonce'=>'x','replace'=>1]; try { GAP_Admin::ajax_post_image(); } catch (Json_Exit $e) { return $e; } })();
ok($r->ok && true===$GLOBALS['replace'][5], 'regenerate queued with the replace flag');
reset_state();
$r=(function(){ $_POST=['post'=>5,'nonce'=>'x','replace'=>1]; try { GAP_Admin::ajax_post_image(); } catch (Json_Exit $e) { return $e; } })();
ok(!$r->ok && empty($GLOBALS['next']), 'regenerate refused when the saved post has no image');

// Between WP-Cron taking the event and the job starting, the box keeps waiting instead of reporting "done".
reset_state(); $GLOBALS['thumbs'][5]=44; $GLOBALS['meta'][5]['_gap_image_pending']=time();
ok('queued'===status(5)['state'], 'pending marker -> still queued, not done');
$GLOBALS['meta'][5]['_gap_image_pending']=time()-GAP_Jobs::STALE-1;
ok('done'===status(5)['state'], 'old pending marker ignored');

reset_state();
$r=ajax('ajax_post_image',7);
ok(!$r->ok, 'pages are not supported');

gap_test_done();
