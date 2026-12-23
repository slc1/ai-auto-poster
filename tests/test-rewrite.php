<?php
require __DIR__ . '/bootstrap.php';
// GAP_Generator::generate_article() with 'source' (Facebook rewrite) and translate_set().
class WP_Error { public $c; public $m; function __construct($c,$m=''){ $this->c=$c; $this->m=$m; } function get_error_message(){ return $this->m; } function get_error_code(){ return $this->c; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags((string)$s)); }
function wp_kses_post($s){ return $s; }
function sanitize_text_field($s){ return trim(preg_replace('/\s+/',' ',strip_tags((string)$s))); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
function get_bloginfo($k){ return 'Детектив'; }
function get_locale(){ return 'uk'; }
$GLOBALS['sent']=[]; $GLOBALS['fail_lang']='';
class GAP_Plugin {
	static function settings(){ return ['master_prompt'=>'MASTER {keywords}','temperature'=>0.5,'text_model'=>'m']; }
	static function default_rewrite_prompt(){ return 'REWRITE for {site_name}: {source}'; }
	static function client(){ return new FakeClient(); }
}
class FakeClient { function chat($msgs){ $GLOBALS['sent'][]=$msgs;
	if ($GLOBALS['fail_lang'] && false!==strpos($msgs[0]['content'],$GLOBALS['fail_lang'])) return new WP_Error('x','quota');
	return ['content'=>"===TITLE===\nT\n===CONTENT===\n<p>C</p>\n===END===",'finish_reason'=>'stop','usage'=>[]]; } }
class GAP_Lang { static function languages(){ return ['uk'=>['name'=>'Українська','locale'=>'uk'],'en'=>['name'=>'English','locale'=>'en_US'],'ru'=>['name'=>'Русский','locale'=>'ru_RU']]; } static function active(){ return true; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

$a = GAP_Generator::generate_article(['prompt'=>'','keywords'=>'','source'=>'Текст поста','chars'=>1000,'language'=>'uk','image'=>false]);
$user = $GLOBALS['sent'][0][1]['content'];
ok(!is_wp_error($a) && 'T'===$a['title'], 'rewrite returns an article');
ok(0===strpos($user,'REWRITE for Детектив: Текст поста') && false===strpos($user,'Keywords:'), 'default rewrite prompt with {source}, no keywords line');

GAP_Generator::generate_article(['prompt'=>'Own prompt','keywords'=>'','source'=>'Пост','chars'=>1000,'language'=>'uk']);
ok("Own prompt\n\nSource post:\nПост"===$GLOBALS['sent'][1][1]['content'], 'task prompt without {source} gets the post appended');

GAP_Generator::generate_article(['prompt'=>'','keywords'=>'аудит','chars'=>1000,'language'=>'uk']);
ok('MASTER аудит'===$GLOBALS['sent'][2][1]['content'], 'keyword tasks unchanged');

$GLOBALS['fail_lang']='Русский';
list($articles,$warnings) = GAP_Generator::translate_set($a, ['uk','en','ru']);
ok(['uk','en']===array_keys($articles) && 1===count($warnings) && false!==strpos($warnings[0],'[ru] translation: quota'), 'translate_set: failed language is a warning');
gap_test_done();
