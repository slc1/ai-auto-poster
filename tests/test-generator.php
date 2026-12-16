<?php
require __DIR__ . '/bootstrap.php';
class WP_Error { public $m; function __construct($c,$m=''){ $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags($s)); }
function wp_kses_post($s){ return preg_replace('#<script.*?</script>#is','',$s); }
function sanitize_text_field($s){ return trim(preg_replace('/\s+/',' ',strip_tags((string)$s))); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

// fit_length: within tolerance -> unchanged
$p = str_repeat('Слово ', 50);
$html = "<p>$p</p><h2>A</h2><p>$p</p><h2>Висновок</h2><p>Кінець статті.</p>";
ok(GAP_Generator::fit_length($html, 1000) === $html, 'short text untouched');
// over-long: 10 sections of ~300 chars, target 1000
$blocks = "<p>Вступ ".str_repeat('а ', 100)."</p>";
for($i=1;$i<=10;$i++) $blocks .= "<h2>Розділ $i</h2><p>".str_repeat('б ', 150)."</p>";
$blocks .= "<h2>Висновок</h2><p>Підсумок статті.</p>";
$out = GAP_Generator::fit_length($blocks, 1000);
$len = GAP_Generator::text_length($out);
ok($len <= 1100 && $len >= 500, "trimmed length $len within 500..1100");
ok(str_ends_with($out, '<p>Підсумок статті.</p>') && strpos($out,'<h2>Висновок</h2>')!==false, 'conclusion kept with its heading');
ok(!preg_match('#<h2>Розділ \d+</h2>\s*<h2>#u', $out), 'no orphan heading before conclusion');
// parse_json with fences
$j = GAP_Generator::parse_json("```json\n{\"title\":\"«Тест»\",\"content\":\"<h1>X</h1><p>Y</p>\",\"tags\":\"a, b\"}\n```");
ok(is_array($j), 'json in code fence parsed');
$n = GAP_Generator::normalize_article($j);
ok($n['title']==='Тест', 'title quotes stripped: '.$n['title']);
ok(strpos($n['content'],'<h2>X</h2>')===0, 'h1 converted to h2');
ok($n['tags']===['a','b'], 'string tags split');
ok(is_wp_error(GAP_Generator::parse_json('no json here')), 'missing json -> error');
// keywords
$t=(object)['keywords'=>"один\n\n два \nтри",'keyword_mode'=>'rotate','keyword_index'=>4];
ok(GAP_Generator::pick_keywords($t)==='два', 'rotate index 4 of 3 -> second line');
$t->keyword_mode='all'; ok(GAP_Generator::pick_keywords($t)==='один, два, три', 'all mode joins');
gap_test_done();
