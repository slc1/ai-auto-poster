<?php
require __DIR__ . '/bootstrap.php';
// "Run now" and the WP-Cron diagnostics shown when queued jobs are overdue.
class WP_Error { public $m; function __construct($c='',$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function add_action(){}
function _get_cron_array(){ ksort($GLOBALS['cron']); return $GLOBALS['cron']; }
function wp_unschedule_event($t,$h,$a){ unset($GLOBALS['cron'][$t][$h][md5(serialize($a))]); if(empty($GLOBALS['cron'][$t][$h])) unset($GLOBALS['cron'][$t][$h]); if(empty($GLOBALS['cron'][$t])) unset($GLOBALS['cron'][$t]); }
function do_action_ref_array($h,$a){ $GLOBALS['ran'][]=[$h,$a, isset($GLOBALS['cron_has'][$h]) ? still_queued($h,$a[0]) : still_queued($h,$a[0])]; }
function still_queued($h,$id){ foreach($GLOBALS['cron'] as $ev) foreach(($ev[$h]??[]) as $e) if($e['args'][0]==$id) return true; return false; }
function get_transient($k){ return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k,$v,$t){ $GLOBALS['transients'][$k]=$v; }
function site_url($p){ return 'https://example.test/'.$p; }
function add_query_arg($k,$v,$u){ return $u.'?'.$k.'='.$v; }
function apply_filters($h,$v){ return $v; }
function wp_remote_get($u,$a){ $GLOBALS['http_calls']++; return $GLOBALS['http']; }
function wp_remote_retrieve_response_code($r){ return $r['code']; }
function human_time_diff($a,$b){ return round(($b-$a)/60).' mins'; }
class GAP_Scheduler { const HOOK='gap_run_task'; const HOOK_NOW='gap_run_task_now'; const HOOK_TRANSLATE='gap_translate_post'; const HOOK_IMAGE='gap_image_post'; }
require GAP_TEST_PLUGIN.'/includes/class-gap-jobs.php';

function ev($t,$h,$id){ $GLOBALS['cron'][$t][$h][md5(serialize([$id]))]=['schedule'=>false,'args'=>[$id]]; }
function reset_state(){ $GLOBALS['cron']=[]; $GLOBALS['ran']=[]; $GLOBALS['transients']=[]; $GLOBALS['http']=['code'=>200]; $GLOBALS['http_calls']=0; }

// Run now.
reset_state(); $t=time()-900; ev($t,'gap_image_post',5); ev($t,'gap_image_post',6);
ok(GAP_Jobs::run_now('image',5), 'queued image job run');
ok([['gap_image_post',[5],false]]===$GLOBALS['ran'], 'callback ran with its args after the event was unscheduled');
ok(still_queued('gap_image_post',6), 'other jobs stay queued');
ok(!GAP_Jobs::run_now('image',5), 'second run refused: no longer queued');
ok(!GAP_Jobs::run_now('bogus',6) && !GAP_Jobs::run_now('translate',6), 'unknown type or wrong hook refused');

// Diagnostics.
reset_state();
ok([]===GAP_Jobs::cron_problems(), 'healthy: no problems');
$GLOBALS['http']=['code'=>401]; $GLOBALS['transients']=[]; $GLOBALS['http_calls']=0;
$p=GAP_Jobs::cron_problems();
ok(1===count($p) && false!==strpos($p[0],'HTTP 401'), 'loopback HTTP error reported');
GAP_Jobs::cron_problems();
ok(1===$GLOBALS['http_calls'], 'loopback result cached');
reset_state(); $GLOBALS['http']=new WP_Error('http','cURL error 60: SSL certificate problem');
ok(false!==strpos(implode(' ',GAP_Jobs::cron_problems()),'SSL certificate'), 'connection error reported');
reset_state(); $GLOBALS['http']=new WP_Error('http','cURL error 28: Operation timed out after 5001 milliseconds');
ok([]===GAP_Jobs::cron_problems(), 'timeout = wp-cron.php reached and busy');
reset_state(); ev(time()-7200,'some_plugin_hook',1); ev(time()-600,'gap_image_post',5);
$p=GAP_Jobs::cron_problems();
ok(1===count($p) && false!==strpos($p[0],'some_plugin_hook'), 'stuck event of another plugin reported');
reset_state(); ev(time()-120,'some_plugin_hook',1);
ok([]===GAP_Jobs::cron_problems(), 'recently overdue foreign event ignored');
reset_state(); define('DISABLE_WP_CRON', true);
$p=GAP_Jobs::cron_problems();
ok(1===count($p) && false!==strpos($p[0],'DISABLE_WP_CRON') && false!==strpos($p[0],'wget -q -O - https://example.test/wp-cron.php') && 0===$GLOBALS['http_calls'], 'DISABLE_WP_CRON reported with the server cron command');

gap_test_done();
