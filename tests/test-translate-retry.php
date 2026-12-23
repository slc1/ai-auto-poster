<?php
require __DIR__ . '/bootstrap.php';
// Failed translations are tried again: GAP_Scheduler::retry_translations() and run_translation()
// with only the failed languages, up to TRANSLATE_ATTEMPTS in all. The generator is a fake.
$GLOBALS['meta']=[]; $GLOBALS['events']=[];
class WP_Error { function get_error_message(){ return 'e'; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function add_action(){} function add_filter(){}
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function delete_post_meta($id,$k){ unset($GLOBALS['meta'][$id][$k]); }
function wp_next_scheduled($h,$a){ foreach($GLOBALS['events'] as $e){ if($e[1]===$h && $e[2]===$a) return $e[0]; } return false; }
function wp_schedule_single_event($t,$h,$a,$err=false){ $GLOBALS['events'][]=[$t,$h,$a]; return true; }
function wp_date($f,$t){ return date($f,$t); }
function get_the_title($id){ return 'Пост'; }
class GAP_Jobs { static function start(){ return true; } static function finish(){} }
class GAP_DB { static $logs=[]; static function log($t,$l,$m){ self::$logs[]=[$l,$m]; } }
class GAP_Generator { static $calls=[]; static $fail=[];
	static function translate_missing($id,$only=[]){ self::$calls[]=$only; $f=array_values(array_intersect(self::$fail,$only?:['en','ru']));
		return ['posts'=>array_fill_keys(array_diff($only?:['en','ru'],$f),1),'warnings'=>array_map(fn($l)=>"[$l] translation: cut",$f),'failed'=>$f]; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-scheduler.php';
$pop = function(){ $GLOBALS['events']=[]; };

$note = GAP_Scheduler::retry_translations(5, ['en']);
ok(1===count($GLOBALS['events']) && $GLOBALS['events'][0][0]>=time()+GAP_Scheduler::TRANSLATE_RETRY_DELAY-2 && ['en']===$GLOBALS['meta'][5]['_gap_translate_langs'], 'failure in the task: queued 15 min later for the failed language');
ok(false!==strpos($note,'into en') && false!==strpos($note,'attempt 2 of 3'), 'note: language and attempt');
ok(''===GAP_Scheduler::retry_translations(5, []), 'nothing failed: no retry');

GAP_Generator::$fail=['en']; $pop();
GAP_Scheduler::run_translation(5);
ok([['en']]===GAP_Generator::$calls, 'retry translates only the failed language');
ok(1===count($GLOBALS['events']) && false!==strpos(GAP_DB::$logs[0][1],'attempt 3 of 3'), 'failed again: queued once more');

$pop();
GAP_Scheduler::run_translation(5);
ok(!$GLOBALS['events'] && false!==strpos(GAP_DB::$logs[1][1],'No more automatic translation attempts (3 made)') && !isset($GLOBALS['meta'][5]['_gap_translate_attempts']) && !isset($GLOBALS['meta'][5]['_gap_translate_langs']), 'third failure: stops, counters cleared');

// Success on a retry clears the counter.
GAP_DB::$logs=[]; GAP_Generator::$calls=[]; GAP_Generator::$fail=[];
GAP_Scheduler::retry_translations(6, ['ru']); $pop();
GAP_Scheduler::run_translation(6);
ok([['ru']]===GAP_Generator::$calls && 'success'===GAP_DB::$logs[0][0] && !isset($GLOBALS['meta'][6]['_gap_translate_attempts']) && !$GLOBALS['events'], 'retry succeeded: counter cleared, nothing queued');

// A translation queued by hand covers all missing languages and starts the attempts over.
$GLOBALS['meta'][7]=['_gap_translate_langs'=>['en'],'_gap_translate_attempts'=>2];
ok(GAP_Scheduler::queue_translation(7) && !isset($GLOBALS['meta'][7]['_gap_translate_langs']) && !isset($GLOBALS['meta'][7]['_gap_translate_attempts']), 'manual queue resets');
ok(''===GAP_Scheduler::retry_translations(7, ['en']), 'already queued: no second event, no note');
gap_test_done();
