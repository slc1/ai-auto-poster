<?php
require __DIR__ . '/bootstrap.php';
class WP_Error { public $m; function __construct($c,$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags($s)); }
function wp_kses_post($s){ return $s; }
function sanitize_text_field($s){ return trim(preg_replace('/\s+/',' ',strip_tags((string)$s))); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

$html = "<h2>Що таке \"аудит\"?</h2>\n<p>Текст з лапками \"так\" і бекслешем \\ та {дужками}.</p>\n<ul><li>Пункт</li></ul>";
$src = GAP_Generator::format_sections(['title'=>'Аудит: кроки','content'=>$html,'excerpt'=>'Коротко.','meta_description'=>'Опис','focus_keyword'=>'аудит безпеки','tags'=>'аудит, безпека']);
$d = GAP_Generator::parse_sections($src);
ok($d['content']===$html, 'HTML with quotes/backslashes/braces survives round-trip');
ok($d['title']==='Аудит: кроки' && $d['tags']==='аудит, безпека', 'title and tags parsed');
$n = GAP_Generator::normalize_article($d);
ok($n['tags']===['аудит','безпека'], 'comma tags normalized');

$messy = "Sure! Here is the translation:\n**===TITLE===**\nAudit: steps\n### ===CONTENT===\n<p>Body</p>\n=== TAGS ===\naudit, security\n===END===\nHope this helps";
$d = GAP_Generator::parse_sections($messy);
ok(($d['title']??'')==='Audit: steps' && ($d['content']??'')==='<p>Body</p>' && ($d['tags']??'')==='audit, security', 'bold/heading/spaced markers + chatter tolerated');
ok(!isset($d['end']) && strpos(implode('',$d),'Hope this helps')===false, 'text after END ignored');

$d = GAP_Generator::parse_sections("```\n===TITLE===\nT\n===CONTENT===\n<p>C</p>\n===END===\n```");
ok(($d['content']??'')==='<p>C</p>', 'code fences stripped');
$d = GAP_Generator::parse_sections('{"title":"J","content":"<p>x</p>"}');
ok(($d['title']??'')==='J', 'JSON answer still accepted as fallback');
ok(is_wp_error(GAP_Generator::parse_sections('just prose, no markers')), 'garbage -> error');
gap_test_done();
