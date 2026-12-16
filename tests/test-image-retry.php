<?php
require __DIR__ . '/bootstrap.php';
// GAP_Scheduler::retry_image(): a busy image service gets up to IMAGE_ATTEMPTS tries, 15 minutes apart.
$GLOBALS['meta']=[]; $GLOBALS['events']=[];
function add_action(){} function add_filter(){}
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function delete_post_meta($id,$k){ unset($GLOBALS['meta'][$id][$k]); }
function wp_next_scheduled($h,$a){ foreach($GLOBALS['events'] as $e){ if($e[1]===$h && $e[2]===$a) return $e[0]; } return false; }
function wp_schedule_single_event($t,$h,$a,$err=false){ $GLOBALS['events'][]=[$t,$h,$a]; return true; }
function wp_date($f,$t){ return date($f,$t); }
require GAP_TEST_PLUGIN.'/includes/class-gap-scheduler.php';

$next = GAP_Scheduler::retry_image(5);
ok($next >= time()+GAP_Scheduler::IMAGE_RETRY_DELAY-2 && 1===count($GLOBALS['events']), 'first failure -> queued 15 min later');
ok(false!==strpos(GAP_Scheduler::retry_note(5,$next),'attempt 2 of 3'), 'note says attempt 2 of 3');

ok(!GAP_Scheduler::retry_image(5), 'already queued -> not queued twice');

$GLOBALS['events']=[];
$next = GAP_Scheduler::retry_image(5);
ok(0===$next && 0===count($GLOBALS['events']) && !isset($GLOBALS['meta'][5]['_gap_image_attempts']), 'third failure -> no more attempts, counter cleared');
ok(false!==strpos(GAP_Scheduler::retry_note(5,0),'No more automatic attempts'), 'final note');

// Queue markers used by the editor box and by regeneration.
$GLOBALS['events']=[]; $GLOBALS['meta']=[];
ok(GAP_Scheduler::queue_image(8, 0, true), 'regenerate queued');
ok(1===$GLOBALS['meta'][8]['_gap_image_replace'] && $GLOBALS['meta'][8]['_gap_image_pending']>0, 'replace flag and pending marker set');
ok(GAP_Scheduler::queue_image(9) && !isset($GLOBALS['meta'][9]['_gap_image_replace']), 'plain generate has no replace flag');

gap_test_done();
