<?php
require __DIR__ . '/bootstrap.php';
// GAP_Jobs: the job record is both the lock and the status; queued jobs come from the cron array.
$GLOBALS['options'] = []; $GLOBALS['cron'] = [];
function add_option($k,$v,$d='',$a='yes'){ if(array_key_exists($k,$GLOBALS['options'])) return false; $GLOBALS['options'][$k]=$v; return true; }
function get_option($k,$d=false){ return $GLOBALS['options'][$k] ?? $d; }
function update_option($k,$v,$a=null){ $GLOBALS['options'][$k]=$v; return true; }
function delete_option($k){ unset($GLOBALS['options'][$k]); return true; }
function add_action(){}
function _get_cron_array(){ return $GLOBALS['cron']; }
class WPDB_Stub { public $options='wp_options'; function esc_like($s){ return addcslashes($s,'_%\\'); } function prepare($q,$a){ return str_replace('%s',"'".$a."'",$q); }
	function get_col($q){ return array_values(array_filter(array_keys($GLOBALS['options']), fn($k)=>0===strpos($k,'gap_job_'))); } }
$GLOBALS['wpdb'] = new WPDB_Stub();
class GAP_Scheduler { const HOOK_NOW='gap_run_task_now'; const HOOK_TRANSLATE='gap_translate_post'; const HOOK_IMAGE='gap_image_post'; }
require GAP_TEST_PLUGIN.'/includes/class-gap-jobs.php';

ok(GAP_Jobs::start('image',10), 'first start claims the job');
ok(!GAP_Jobs::start('image',10), 'second start of the same job refused');
ok(GAP_Jobs::start('translate',10), 'other job type for the same post is independent');

GAP_Jobs::progress('AI Horde: position 3 in the queue');
$run = GAP_Jobs::running();
$tr  = array_values(array_filter($run, fn($j)=>'translate'===$j['type']))[0];
$im  = array_values(array_filter($run, fn($j)=>'image'===$j['type']))[0];
ok(2===count($run), 'both running jobs listed');
ok('AI Horde: position 3 in the queue'===$tr['stage'] && ''===$im['stage'], 'progress goes to the job running in this request');
ok(!$tr['stale'], 'fresh job not stale');

GAP_Jobs::finish('translate',10);
GAP_Jobs::progress('after finish');
ok(!isset($GLOBALS['options']['gap_job_translate_10']) && 1===count(GAP_Jobs::running()), 'finish removes the record');
ok(''===GAP_Jobs::running()[0]['stage'], 'progress after finish does not touch other jobs');

// A record left by a crashed run expires.
$GLOBALS['options']['gap_job_image_10']['updated'] = time() - GAP_Jobs::STALE - 5;
ok(GAP_Jobs::running()[0]['stale'], 'old record shown as stale');
ok(GAP_Jobs::start('image',10), 'stale record can be taken over');
GAP_Jobs::finish('image',10);

// Queued from cron: only the one-off hooks, not the recurring task schedule.
$t = time() + 30;
$GLOBALS['cron'] = [
	$t   => [ 'gap_image_post' => [ 'a' => ['args'=>[12]] ], 'gap_run_task' => [ 'b' => ['args'=>[3]] ] ],
	$t+5 => [ 'gap_run_task_now' => [ 'c' => ['args'=>[4]] ], 'gap_translate_post' => [ 'd' => ['args'=>[13]] ] ],
	'version' => 2,
];
$q = GAP_Jobs::queued();
$got = array_map(fn($j)=>$j['type'].':'.$j['id'], $q);
sort($got);
ok($got===['image:12','task:4','translate:13'], 'queued: image, run-now task, translation; recurring schedule ignored');

gap_test_done();
