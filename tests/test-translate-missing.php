<?php
require __DIR__ . '/bootstrap.php';
// Simulates a Ukrainian post with only an English translation; expects a Russian one to be created, linked and published.
class WP_Error { public $m; function __construct($c,$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
$GLOBALS['posts']=[10=>(object)['ID'=>10,'post_type'=>'post','post_title'=>'Аудит безпеки','post_content'=>'<h2>Вступ</h2><p>Текст "в лапках".</p>','post_excerpt'=>'Коротко','post_status'=>'publish','post_author'=>3],
                   11=>(object)['ID'=>11,'post_type'=>'post','post_status'=>'publish']];
$GLOBALS['meta']=[10=>['_gap_task_id'=>5,'_gap_keywords'=>'аудит','_yoast_wpseo_metadesc'=>'Опис','_yoast_wpseo_focuskw'=>'аудит безпеки']];
$GLOBALS['lang']=[10=>'uk',11=>'en']; $GLOBALS['tr']=['uk'=>10,'en'=>11]; $GLOBALS['saved']=null; $GLOBALS['updates']=[]; $GLOBALS['sent']='';
function get_post_type($id){ return 'post'; }
function get_post($id){ return $GLOBALS['posts'][(int)$id] ?? null; }
function metadata_exists($t,$id,$k){ return isset($GLOBALS['meta'][$id][$k]); }
function get_post_meta($id,$k,$s=false){ return $GLOBALS['meta'][$id][$k] ?? ''; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function pll_languages_list($a){ $d=['slug'=>['uk','ru','en'],'name'=>['Українська','Русский','English'],'locale'=>['uk','ru_RU','en_US']]; return $d[$a['fields']]; }
function pll_default_language(){ return 'uk'; }
function pll_get_post_language($id){ return $GLOBALS['lang'][$id] ?? false; }
function pll_get_post_translations($id){ return $GLOBALS['tr']; }
function pll_save_post_translations($a){ $GLOBALS['tr']=$a; $GLOBALS['saved']=$a; }
function pll_get_term($id,$l){ return $id+100; }
function pll_insert_post($arr,$lang){ $id=max(array_keys($GLOBALS['posts']))+1; $GLOBALS['posts'][$id]=(object)array_merge($arr,['ID'=>$id]); $GLOBALS['lang'][$id]=$lang; return $id; }
function wp_update_post($a,$e){ $GLOBALS['updates'][]=$a; return $a['ID']; }
function wp_get_post_terms($id,$t,$a){ return ['аудит','безпека']; }
function wp_get_post_categories($id){ return [7]; }
function is_object_in_taxonomy($type,$tax){ return 'post'===$type || ('genre'===$tax && 'book'===$type); }
function get_object_taxonomies($type){ return 'book'===$type ? ['genre','shelf'] : ['category','post_tag','post_format']; }
function wp_get_object_terms($id,$tax,$a){ return $GLOBALS['terms'][$id][$tax] ?? []; }
function wp_set_object_terms($id,$ids,$tax){ $GLOBALS['set_terms'][$id][$tax]=$ids; }
function pll_is_translated_taxonomy($tax){ return 'genre'===$tax; }
function pll_get_post($id,$lang){ return $GLOBALS['tr_parent'][$id][$lang] ?? 0; }
function get_post_format($id){ return false; } function set_post_format($id,$f){}
function get_post_thumbnail_id($id){ return 99; }
function set_post_thumbnail($id,$t){ $GLOBALS['thumb'][$id]=$t; }
function wp_kses_post($s){ return preg_replace('#<iframe.*?</iframe>#s','',$s); }
$GLOBALS['caps']=[3=>true,4=>false]; $GLOBALS['kses']=true; $GLOBALS['kses_off_calls']=0;
function user_can($u,$c){ return $GLOBALS['caps'][$u] ?? false; }
function has_filter($h,$f){ return $GLOBALS['kses'] ? 10 : false; }
function kses_remove_filters(){ $GLOBALS['kses']=false; $GLOBALS['kses_off_calls']++; }
function kses_init_filters(){ $GLOBALS['kses']=true; }
function sanitize_text_field($s){ return trim(strip_tags((string)$s)); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
function sanitize_title($s){ return 'slug'; }
function add_filter(){} function remove_filter(){} function get_users(){ return [1]; } function get_locale(){ return 'uk'; }
function get_terms($a){ return []; } function pll_insert_term($n,$t,$l){ static $i=500; return ['term_id'=>++$i]; } function wp_set_post_terms(){}
class GAP_Plugin { static function supports_type($t){ return in_array($t, $GLOBALS['types'] ?? ['post'], true); } static function settings(){ return ['text_model'=>'m']; } static function client(){ return new FakeClient(); } }
class FakeClient { function chat($msgs,$model,$extra){ $GLOBALS['sent']=$msgs[1]['content'];
  if (!empty($GLOBALS['reply'])) return ['content'=>$GLOBALS['reply'],'finish_reason'=>'stop','usage'=>[]];
  return ['content'=>"===TITLE===\nАудит безопасности\n===CONTENT===\n<h2>Введение</h2><p>Текст \"в кавычках\".</p>\n===EXCERPT===\nКратко\n===META_DESCRIPTION===\nОписание\n===FOCUS_KEYWORD===\nаудит безопасности\n===TAGS===\nаудит, безопасность\n===END===",'finish_reason'=>'stop','usage'=>[]]; } }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

ok(GAP_Generator::missing_languages(10)===['ru'], 'missing = ru');
$r = GAP_Generator::translate_missing(10);
ok(!is_wp_error($r) && array_keys($r['posts'])===['ru'] && !$r['warnings'], 'ru created, no warnings');
$new = $r['posts']['ru'];
ok($GLOBALS['posts'][$new]->post_title==='Аудит безопасности' && strpos($GLOBALS['posts'][$new]->post_content,'кавычках')!==false, 'translated title/content stored');
ok($GLOBALS['saved']===['uk'=>10,'en'=>11,'ru'=>$new], 'linked with existing translations');
ok(($GLOBALS['thumb'][$new]??0)===99, 'featured image reused');
ok($GLOBALS['updates']===[['ID'=>$new,'post_status'=>'publish']], 'published because source is published');
ok(($GLOBALS['posts'][$new]->post_category??[])===[107] && $GLOBALS['meta'][$new]['_gap_task_id']===5, 'category mapped, task id kept');
ok(strpos($GLOBALS['sent'],'===CONTENT===')!==false && strpos($GLOBALS['sent'],'аудит, безпека')!==false, 'source sent in section format with tags');
ok(GAP_Generator::missing_languages(10)===[], 'nothing missing afterwards');
$r2 = GAP_Generator::translate_missing(10);
ok($r2['posts']===[] , 'second run is a no-op');
// Non-generated post with blocks + iframe.
$block = "<!-- wp:paragraph -->\n<p>Привіт</p>\n<!-- /wp:paragraph -->\n<!-- wp:html --><iframe src=\"https://x\"></iframe><!-- /wp:html -->";
$GLOBALS['posts'][20]=(object)['ID'=>20,'post_type'=>'post','post_title'=>'Старий пост','post_content'=>$block,'post_excerpt'=>'','post_status'=>'draft','post_author'=>3];
$GLOBALS['lang'][20]='uk'; $GLOBALS['tr']=['uk'=>20]; $GLOBALS['updates']=[]; echo 'calls before post 20: '.$GLOBALS['kses_off_calls']."\n"; $GLOBALS['kses_off_calls']=0;
$GLOBALS['reply'] = "===TITLE===\nOld post\n===CONTENT===\n<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->\n<!-- wp:html --><iframe src=\"https://x\"></iframe><!-- /wp:html -->\n===END===";
$r = GAP_Generator::translate_missing(20);
ok(count($r['posts'])===2, 'non-generated post translated into ru+en');
$en = $r['posts']['en'];
ok(strpos($GLOBALS['posts'][$en]->post_content,'<iframe')!==false && strpos($GLOBALS['posts'][$en]->post_content,'<!-- wp:paragraph -->')!==false, 'admin author: blocks and iframe preserved');
ok($GLOBALS['kses']===true && $GLOBALS['kses_off_calls']===2, 'kses filters restored after each insert');
ok($GLOBALS['updates']===[], 'draft source -> translations stay drafts');
ok(strpos($GLOBALS['sent'],'<!-- wp:paragraph -->')!==false, 'block comments sent to translator');
// Untrusted author: iframe stripped, kses untouched.
$GLOBALS['posts'][30]=(object)['ID'=>30,'post_type'=>'post','post_title'=>'Т','post_content'=>$block,'post_excerpt'=>'','post_status'=>'draft','post_author'=>4];
$GLOBALS['lang'][30]='uk'; $GLOBALS['tr']=['uk'=>30,'en'=>11]; $GLOBALS['kses_off_calls']=0;
$r = GAP_Generator::translate_missing(30);
ok(strpos($GLOBALS['posts'][$r['posts']['ru']]->post_content,'<iframe')===false && $GLOBALS['kses_off_calls']===0, 'non-admin author: iframe stripped, kses kept on');
// Custom post type: type, parent, order, template and terms carry over; translated taxonomies are mapped.
$GLOBALS['types']=['post','book'];
$GLOBALS['posts'][30]=(object)['ID'=>30,'post_type'=>'book','post_title'=>'Книга','post_content'=>'<p>Текст</p>','post_excerpt'=>'','post_status'=>'draft','post_author'=>3,'post_parent'=>29,'menu_order'=>4];
$GLOBALS['lang'][30]='uk'; $GLOBALS['tr']=['uk'=>30]; $GLOBALS['tr_parent'][29]['ru']=129;
$GLOBALS['meta'][30]['_wp_page_template']='tpl-book.php';
$GLOBALS['terms'][30]=['genre'=>[5],'shelf'=>[8]];
$r = GAP_Generator::translate_missing(30);
$b = $GLOBALS['posts'][$r['posts']['ru']];
ok('book'===$b->post_type && 129===$b->post_parent && 4===$b->menu_order, 'book: type, translated parent and order kept');
ok('tpl-book.php'===$GLOBALS['meta'][$b->ID]['_wp_page_template'], 'book: page template kept');
ok([105]===$GLOBALS['set_terms'][$b->ID]['genre'] && [8]===$GLOBALS['set_terms'][$b->ID]['shelf'], 'book: translated taxonomy mapped, other copied');
ok(!isset($b->post_category), 'book: no category for a type without categories');
$GLOBALS['types']=['post'];
ok(is_wp_error(GAP_Generator::translate_missing(30)), 'disabled post type refused');

gap_test_done();
