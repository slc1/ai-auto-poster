<?php
require __DIR__ . '/bootstrap.php';
// "Image" column of the Posts list: placement, thumbnail, and the action or state under it.
function add_action(){} function add_filter(){}
function current_user_can(){ return $GLOBALS['can']; }
function get_the_post_thumbnail($id,$size,$attr){ return isset($GLOBALS['thumbs'][$id]) ? '<img src="t'.$id.'.jpg">' : ''; }
function get_edit_post_link($id){ return "post.php?post=$id&action=edit"; }
function get_option($k,$d=false){ return $GLOBALS['options'][$k] ?? $d; }
function wp_nonce_url($u,$a){ return $u.'&_wpnonce=n'; }
function admin_url($p){ return 'http://x/wp-admin/'.$p; }
function add_query_arg($k,$v,$u){ return $u.'&'.$k.'='.$v; }
function esc_url($u){ return $u; } function esc_html($s){ return htmlspecialchars($s); } function esc_js($s){ return addslashes($s); }
function esc_html_e($s,$d=null){ echo $s; }
class GAP_Plugin { static function images_supported(){ return $GLOBALS['supported']; } }
class GAP_Scheduler { static function image_queued($id){ return !empty($GLOBALS['queued'][$id]); } }
require GAP_TEST_PLUGIN.'/includes/class-gap-jobs.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-admin.php';

function cell($id){ ob_start(); GAP_Admin::render_image_column('gap_image',$id); return ob_get_clean(); }
function reset_state(){ $GLOBALS['can']=true; $GLOBALS['thumbs']=[]; $GLOBALS['options']=[]; $GLOBALS['supported']=true; $GLOBALS['queued']=[]; }

$cols = GAP_Admin::add_image_column(['cb'=>'','title'=>'Title','author'=>'Author']);
ok(array_keys($cols)===['cb','gap_image','title','author'], 'column placed right before the title');
ok(isset(GAP_Admin::add_image_column(['cb'=>''])['gap_image']), 'column added even without a title column');

reset_state();
$h = cell(5);
ok(false!==strpos($h,'dashicons-format-image') && false!==strpos($h,'action=gap_image&post=5') && false===strpos($h,'replace=1'), 'no image: placeholder and Generate');

reset_state(); $GLOBALS['thumbs'][5]=1;
$h = cell(5);
ok(false!==strpos($h,'t5.jpg') && false!==strpos($h,'replace=1') && false!==strpos($h,'confirm('), 'image: thumbnail and Regenerate with confirmation');
ok(false!==strpos($h,'post.php?post=5&action=edit'), 'thumbnail links to the editor');

reset_state(); $GLOBALS['queued'][5]=true;
ok(false!==strpos(cell(5),'Image queued') && false===strpos(cell(5),'gap_image&post'), 'queued: state instead of a link');

reset_state(); $GLOBALS['options']['gap_job_image_5']=['type'=>'image','id'=>5,'started'=>time(),'updated'=>time(),'stage'=>'AI Horde: position 2 in the queue, about 30 s left'];
ok(false!==strpos(cell(5),'position 2'), 'running: current step shown');

reset_state(); $GLOBALS['supported']=false; $GLOBALS['thumbs'][5]=1;
$h = cell(5);
ok(false!==strpos($h,'t5.jpg') && false===strpos($h,'gap_image&post'), 'images off: thumbnail only');

reset_state(); $GLOBALS['can']=false;
ok(false===strpos(cell(5),'gap_image&post'), 'no actions for users without the capability');

ob_start(); GAP_Admin::render_image_column('author',5);
ok(''===ob_get_clean(), 'other columns untouched');

gap_test_done();
