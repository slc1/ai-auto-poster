<?php
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
// GAP_Generator::add_image_to_post(): prompt source, thumbnail on the post and its translations, skip and error paths.
// save_image() loads wp-admin/includes/*.php from ABSPATH, so a temporary ABSPATH with empty files stands in for WordPress.
$abs = sys_get_temp_dir() . '/gap-test-abspath-' . getmypid() . '/';
@mkdir( $abs . 'wp-admin/includes', 0777, true );
foreach ( array( 'file', 'media', 'image' ) as $f ) { touch( $abs . "wp-admin/includes/$f.php" ); }
define( 'ABSPATH', $abs );
require __DIR__ . '/bootstrap.php';
register_shutdown_function( static function () use ( $abs ) { foreach ( glob( $abs . 'wp-admin/includes/*.php' ) as $f ) { unlink( $f ); } @rmdir( $abs . 'wp-admin/includes' ); @rmdir( $abs . 'wp-admin' ); @rmdir( $abs ); } );

class WP_Error { public $m; function __construct($c,$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags($s)); }
function sanitize_title($s){ return 'post'; }
function add_filter(){} function remove_filter(){}

// A 1x1 PNG so getimagesize() recognises the downloaded file.
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

function reset_state() {
	$GLOBALS['posts']  = [ 10 => (object)['ID'=>10,'post_type'=>'post','post_title'=>'Аудит безпеки','post_excerpt'=>'Коротко про аудит','post_content'=>'<p>Текст</p>'],
	                       11 => (object)['ID'=>11,'post_type'=>'post','post_title'=>'Security audit'],
	                       12 => (object)['ID'=>12,'post_type'=>'post','post_title'=>'Аудит безопасности'] ];
	$GLOBALS['thumbs'] = [ 12 => 500 ];        // the ru translation already has its own image
	$GLOBALS['meta']   = [];
	$GLOBALS['chat']   = [ 'content' => 'A detective office at dusk' ];
	$GLOBALS['image']  = [ 'b64' => PNG, 'url' => '' ];
	$GLOBALS['problem']= '';
	$GLOBALS['prompts']= [];
	$GLOBALS['sideloads'] = 0;
}
function get_post($id){ return $GLOBALS['posts'][(int)$id] ?? null; }
function has_post_thumbnail($id){ return !empty($GLOBALS['thumbs'][(int)$id]); }
function set_post_thumbnail($id,$att){ $GLOBALS['thumbs'][(int)$id]=$att; }
function get_post_thumbnail_id($id){ return $GLOBALS['thumbs'][(int)$id] ?? 0; }
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function wp_tempnam($p){ return tempnam(sys_get_temp_dir(),'gap'); }
function media_handle_sideload($file,$post_id,$title){ $GLOBALS['sideloads']++; @unlink($file['tmp_name']); return 321; }
function pll_languages_list($a){ $d=['slug'=>['uk','en','ru'],'name'=>['Українська','English','Русский'],'locale'=>['uk','en_US','ru_RU']]; return $d[$a['fields']]; }
function pll_default_language(){ return 'uk'; }
function pll_get_post_language($id){ return [10=>'uk',11=>'en',12=>'ru'][$id] ?? false; }
function pll_get_post_translations($id){ $t=['uk'=>10,'en'=>11,'ru'=>12]; if(isset($GLOBALS['posts'][13])) $t['de']=13; return $t; }

class GAP_Chat { function chat($m,$model,$x){ $GLOBALS['chat_msgs']=$m; return is_array($GLOBALS['chat']) ? $GLOBALS['chat'] : $GLOBALS['chat']; } }
class GAP_Plugin {
	static function supports_type($t){ return in_array($t, $GLOBALS['types'] ?? ['post'], true); }
	static function settings(){ return ['text_model'=>'m']; }
	static function client(){ return new GAP_Chat(); }
	static function images_problem(){ return $GLOBALS['problem']; }
}
class GAP_Image_Client { static function generate($p){ $GLOBALS['prompts'][]=$p; return $GLOBALS['image']; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

// Prompt written by the text model; image set on the post and the translation without one.
reset_state();
$r = GAP_Generator::add_image_to_post(10);
ok(!is_wp_error($r) && 321===$r['attachment'], 'attachment created');
ok($GLOBALS['prompts']===['A detective office at dusk'], 'prompt from the text model');
ok(false!==strpos($GLOBALS['chat_msgs'][1]['content'],'Аудит безпеки') && false!==strpos($GLOBALS['chat_msgs'][1]['content'],'Коротко про аудит'), 'title and excerpt sent to the model');
ok(321===$GLOBALS['thumbs'][10] && 321===$GLOBALS['thumbs'][11], 'thumbnail set on post and en translation');
ok(500===$GLOBALS['thumbs'][12], 'translation with its own image left alone');
ok($r['posts']===[10,11] && !$r['warnings'], 'result lists both posts, no warnings');
ok('A detective office at dusk'===$GLOBALS['meta'][10]['_gap_image_prompt'], 'prompt saved for next time');

// Saved prompt is reused without asking the model.
reset_state();
$GLOBALS['meta'][10]['_gap_image_prompt']='Saved prompt'; $GLOBALS['chat']=new WP_Error('x','should not be called');
unset($GLOBALS['chat_msgs']);
$r = GAP_Generator::add_image_to_post(10);
ok(!is_wp_error($r) && $GLOBALS['prompts']===['Saved prompt'] && !isset($GLOBALS['chat_msgs']), 'saved prompt reused, no chat call');

// Text model fails -> title used, warning reported.
reset_state();
$GLOBALS['chat']=new WP_Error('x','Groq HTTP 429');
$r = GAP_Generator::add_image_to_post(10);
ok(!is_wp_error($r) && $GLOBALS['prompts']===['Аудит безпеки'] && 1===count($r['warnings']) && false!==strpos($r['warnings'][0],'429'), 'chat error -> title prompt with warning');

// Post already has a thumbnail -> skipped, nothing generated.
reset_state();
$GLOBALS['thumbs'][10]=7;
$r = GAP_Generator::add_image_to_post(10);
ok(!is_wp_error($r) && 0===$r['attachment'] && !$GLOBALS['prompts'], 'existing thumbnail -> skipped');

// Images disabled -> error.
reset_state();
$GLOBALS['problem']='Image generation is disabled in the settings.';
$r = GAP_Generator::add_image_to_post(10);
ok(is_wp_error($r) && !$GLOBALS['prompts'], 'images off -> error, nothing generated');

// Image service fails -> error, no attachment.
reset_state();
$GLOBALS['image']=new WP_Error('x','AI Horde HTTP 503: Maintenance');
$r = GAP_Generator::add_image_to_post(10);
ok(is_wp_error($r) && 0===$GLOBALS['sideloads'] && empty($GLOBALS['thumbs'][10]), 'image error -> nothing saved');

// Generated attachments are marked.
reset_state();
GAP_Generator::add_image_to_post(10);
ok(1===($GLOBALS['meta'][321]['_gap_generated'] ?? 0), 'new attachment marked as generated');

// Regenerate: replaces the post's image, the translation sharing it and a generated one; keeps a hand-picked one.
reset_state();
$GLOBALS['posts'][13]=(object)['ID'=>13,'post_type'=>'post','post_title'=>'Audyt'];
$GLOBALS['thumbs']=[10=>200, 11=>200, 12=>500, 13=>300];
$GLOBALS['meta'][300]['_gap_generated']=1;   // de: an earlier generated image
$r = GAP_Generator::add_image_to_post(10, true);
ok(!is_wp_error($r) && 321===$r['attachment'], 'regenerate creates a new image');
ok(321===$GLOBALS['thumbs'][10] && 321===$GLOBALS['thumbs'][11], 'post and translation with the same image updated');
ok(321===$GLOBALS['thumbs'][13], 'translation with an older generated image updated');
ok(500===$GLOBALS['thumbs'][12], 'hand-picked translation image kept');

// Without the replace flag an existing image is never replaced.
reset_state();
$GLOBALS['thumbs'][10]=200;
$r = GAP_Generator::add_image_to_post(10);
ok(0===$r['attachment'] && 200===$GLOBALS['thumbs'][10], 'plain generate skips a post that has an image');

// Not a post.
reset_state();
ok(is_wp_error(GAP_Generator::add_image_to_post(999)), 'missing post -> error');

gap_test_done();
