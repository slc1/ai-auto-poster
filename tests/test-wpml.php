<?php
require __DIR__ . '/bootstrap.php';
// WPML through its public hooks: a fake WPML keeps language details per element and answers the filters.
define( 'ICL_SITEPRESS_VERSION', '4.7.0' );
class WP_Error { public $m; function __construct($c='',$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }

// ---------- fake WPML ----------
$GLOBALS['W']=['el'=>[],'next_trid'=>100,'cur'=>'uk','insert_lang'=>[]];
function wpml_el($type,$id,$lang,$trid,$src=null){ $GLOBALS['W']['el'][$type][$id]=['lang'=>$lang,'trid'=>$trid,'src'=>$src]; }
function wpml_drain(){
	foreach ($GLOBALS['gap_actions'] ?? [] as [$hook,$args]) {
		if ('wpml_set_element_language_details'===$hook) { $a=$args[0];
			$trid = $a['trid'] ?: ++$GLOBALS['W']['next_trid'];
			wpml_el($a['element_type'],$a['element_id'],$a['language_code'],$trid,$a['source_language_code']); }
		if ('wpml_switch_language'===$hook) { $GLOBALS['W']['cur']=$args[0]; }
	}
	$GLOBALS['gap_actions']=[];
}
function has_filter($h,$f=false){ return 'wpml_active_languages'===$h ? 10 : ($GLOBALS['kses'] ?? false ? 10 : false); }
function apply_filters($h,$v=null,...$a){
	wpml_drain(); $W=&$GLOBALS['W'];
	switch ($h) {
		case 'wpml_active_languages': return ['en'=>['native_name'=>'English','default_locale'=>'en_US'],'uk'=>['native_name'=>'Українська','default_locale'=>'uk'],'ru'=>['native_name'=>'Русский','default_locale'=>'ru_RU']];
		case 'wpml_default_language': return 'uk';
		case 'wpml_current_language': return $W['cur'];
		case 'wpml_is_translated_post_type': return 'nope'!==$a[0];
		case 'wpml_element_language_details': $e=$W['el'][$a[0]['element_type']][$a[0]['element_id']] ?? null; return $e ? (object)['language_code'=>$e['lang'],'trid'=>$e['trid']] : null;
		case 'wpml_element_trid': return $W['el'][$a[1]][$a[0]]['trid'] ?? null;
		case 'wpml_get_element_translations': $o=[]; foreach ($W['el'][$a[1]] ?? [] as $id=>$e) if ($e['trid']==$a[0]) $o[$e['lang']]=(object)['element_id'=>$id]; return $o;
		case 'wpml_object_id': [$type,,$lang]=$a; foreach (['post_'.$type,'tax_'.$type] as $t) { $trid=$W['el'][$t][$v]['trid'] ?? null; if ($trid) foreach ($W['el'][$t] as $id=>$e) if ($e['trid']==$trid && $e['lang']===$lang) return $id; } return null;
	}
	return $v;
}

// ---------- WordPress ----------
$GLOBALS['posts']=[10=>(object)['ID'=>10,'post_type'=>'post','post_title'=>'Аудит безпеки','post_content'=>'<p>Текст</p>','post_excerpt'=>'','post_status'=>'publish','post_author'=>3],
                   11=>(object)['ID'=>11,'post_type'=>'post','post_status'=>'publish']];
wpml_el('post_post',10,'uk',1); wpml_el('post_post',11,'en',1,'uk');
wpml_el('tax_category',7,'uk',5); wpml_el('tax_category',107,'ru',5,'uk');
$GLOBALS['terms']=[ (object)['term_id'=>40,'term_taxonomy_id'=>40,'name'=>'аудит'] ]; wpml_el('tax_post_tag',40,'uk',9);
$GLOBALS['meta']=[]; $GLOBALS['updates']=[]; $GLOBALS['set_tags']=[];
function get_post_type($id){ return isset($GLOBALS['posts'][$id]) ? $GLOBALS['posts'][$id]->post_type : 'post'; }
function get_post($id){ return $GLOBALS['posts'][(int)$id] ?? null; }
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function wp_slash($x){ return $x; }
function wp_insert_post($arr,$e){ wpml_drain(); $id=max(array_keys($GLOBALS['posts']))+1; $GLOBALS['posts'][$id]=(object)array_merge($arr,['ID'=>$id]); $GLOBALS['W']['insert_lang'][$id]=$GLOBALS['W']['cur']; return $id; }
function wp_update_post($a,$e){ $GLOBALS['updates'][]=$a; return $a['ID']; }
function wp_get_post_terms($id,$t,$a){ return ['аудит','безпека']; }
function wp_get_post_categories($id){ return [7]; }
function is_object_in_taxonomy($type,$tax){ return true; }
function get_object_taxonomies($type){ return ['category','post_tag']; }
function get_post_format($id){ return false; }
function get_terms($a){ return array_values(array_filter($GLOBALS['terms'], fn($t)=>$t->name===$a['name'])); }
function wp_insert_term($name,$tax,$args=[]){
	foreach ($GLOBALS['terms'] as $t) if ($t->name===$name && empty($args['slug'])) return new WP_Error('term_exists','exists');
	$id=count($GLOBALS['terms'])+500; $GLOBALS['terms'][]=(object)['term_id'=>$id,'term_taxonomy_id'=>$id,'name'=>$name,'slug'=>$args['slug'] ?? $name];
	return ['term_id'=>$id,'term_taxonomy_id'=>$id];
}
function wp_set_post_terms($id,$ids,$tax){ $GLOBALS['set_tags'][$id]=$ids; }
function get_post_thumbnail_id($id){ return 0; }
function user_can($u,$c){ return true; }
function kses_remove_filters(){} function kses_init_filters(){}
function sanitize_text_field($s){ return trim(strip_tags((string)$s)); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
function sanitize_title($s){ return 'slug'; }
function add_filter(){} function remove_filter(){} function get_users(){ return [1]; } function get_locale(){ return 'uk'; }
class GAP_Plugin { static function supports_type($t){ return true; } static function settings(){ return ['text_model'=>'m']; } static function client(){ return new FakeClient(); } }
class FakeClient { function chat($m,$model,$x){ return ['content'=>"===TITLE===\nАудит безопасности\n===CONTENT===\n<p>Текст</p>\n===EXCERPT===\n\n===META_DESCRIPTION===\n\n===FOCUS_KEYWORD===\n\n===TAGS===\nаудит\n===END===",'finish_reason'=>'stop','usage'=>[]]; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

ok('wpml'===GAP_Lang::provider() && 'WPML'===GAP_Lang::provider_name(), 'WPML detected');
ok(['uk','en','ru']===array_keys(GAP_Generator::languages()), 'languages listed, default first');
ok('ru_RU'===GAP_Generator::languages()['ru']['locale'] && 'Русский'===GAP_Generator::languages()['ru']['name'], 'names and locales');
ok(['uk','en']===GAP_Generator::resolve_languages('en,uk'), 'default language goes first in tasks');
ok('en'===GAP_Lang::post_language(11) && [ 'uk'=>10,'en'=>11 ]===GAP_Lang::post_translations(10), 'post language and translations');
ok(['ru']===GAP_Generator::missing_languages(10), 'missing = ru');
ok(true===(GAP_Lang::all_languages_query([])['suppress_filters']), 'queries across all languages');

$r = GAP_Generator::translate_missing(10);
ok(!is_wp_error($r) && !$r['warnings'] && isset($r['posts']['ru']), 'ru translation created');
$ru = $r['posts']['ru'];
ok('ru'===GAP_Lang::post_language($ru), 'new post has the ru language');
ok(['uk'=>10,'en'=>11,'ru'=>$ru]===GAP_Lang::post_translations(10), 'linked into the same translation group');
ok('uk'===$GLOBALS['W']['el']['post_post'][$ru]['src'], 'source language recorded');
ok('ru'===$GLOBALS['W']['insert_lang'][$ru] && 'uk'===$GLOBALS['W']['cur'], 'inserted while ru was current, language restored');
ok([107]===($GLOBALS['posts'][$ru]->post_category ?? null), 'category mapped to its ru translation');
$tag = $GLOBALS['set_tags'][$ru][0] ?? 0;
ok($tag && 40!==$tag && 'ru'===$GLOBALS['W']['el']['tax_post_tag'][$tag]['lang'], 'tag created in ru, the uk tag with the same name not reused');
ok(GAP_Generator::missing_languages(10)===[], 'nothing missing afterwards');
ok(GAP_Generator::missing_languages(10)===[] && GAP_Lang::find_term('аудит','post_tag','ru')===$tag, 'ru tag found by name next time');

// A full task set: posts in two languages are linked, the first one as the source.
$set = GAP_Generator::publish_set(['uk'=>['title'=>'А','content'=>'','excerpt'=>'','meta_description'=>'','focus_keyword'=>'','tags'=>[],'image_prompt'=>''],
                                   'en'=>['title'=>'A','content'=>'','excerpt'=>'','meta_description'=>'','focus_keyword'=>'','tags'=>[],'image_prompt'=>'']],
                                  ['status'=>'draft','author'=>1,'category'=>0,'task_id'=>1,'keywords'=>'']);
ok(!is_wp_error($set) && GAP_Lang::post_translations($set['posts']['uk'])===$set['posts'], 'task posts linked as translations');

ok([]===GAP_Lang::post_translations(999), 'post unknown to WPML has no translations');
$GLOBALS['posts'][50]=(object)['ID'=>50,'post_type'=>'nope'];
ok([]===GAP_Generator::missing_languages(50), 'untranslated post type is skipped');

gap_test_done();
