<?php
require __DIR__ . '/bootstrap.php';
// GAP_Generator::translate_article() when the model's reply hits its output limit: the content
// is translated again in pieces, split on block boundaries. The client is a fake.
class WP_Error { public $c; public $m; function __construct($c,$m=''){ $this->c=$c; $this->m=$m; } function get_error_message(){ return $this->m; } function get_error_code(){ return $this->c; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags((string)$s)); }
function wp_kses_post($s){ return $s; }
function sanitize_text_field($s){ return trim(preg_replace('/\s+/',' ',strip_tags((string)$s))); }
function sanitize_textarea_field($s){ return trim(strip_tags((string)$s)); }
function get_locale(){ return 'uk'; }
class GAP_Plugin {
	static function settings(){ return ['temperature'=>0.5,'text_model'=>'m']; }
	static function client(){ return new FakeClient(); }
}
class GAP_Lang { static function languages(){ return ['en'=>['name'=>'English','locale'=>'en_US']]; } static function active(){ return true; } }
// "Translates" by upper-casing; a reply longer than $limit bytes is cut off.
class FakeClient {
	static $limit = 1000; static $calls = []; static $cut = 0;
	function chat($msgs){
		$in = $msgs[1]['content'];
		self::$calls[] = $in;
		$out = preg_replace_callback('/>([^<]+)</u', fn($m)=>'>'.mb_strtoupper($m[1]).'<', $in);
		$out = preg_replace('/^(===TITLE===\n)(.*)$/mu', '$1EN $2', $out);
		if (strlen($out) > self::$limit && ++self::$cut) return ['content'=>substr($out,0,self::$limit),'finish_reason'=>'length','usage'=>['total_tokens'=>1]];
		return ['content'=>$out,'finish_reason'=>'stop','usage'=>['total_tokens'=>1]];
	}
}
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';

$paras = ''; for ($i=1;$i<=12;$i++) { $paras .= "<h2>розділ $i</h2><p>текст абзацу номер $i, досить довгий, щоб займати місце у відповіді моделі.</p>"; }
$article = ['title'=>'Заголовок','content'=>$paras,'excerpt'=>'опис','meta_description'=>'мета','focus_keyword'=>'ключ','tags'=>['а','б'],'image_prompt'=>'img'];

FakeClient::$limit = 100000;
$t = GAP_Generator::translate_article($article,'en');
ok(!is_wp_error($t) && 1===count(FakeClient::$calls), 'short enough: one request');

FakeClient::$calls=[]; FakeClient::$cut=0; FakeClient::$limit = 900;
$t = GAP_Generator::translate_article($article,'en');
ok(!is_wp_error($t), 'cut-off reply: translated in parts'.(is_wp_error($t)?' — '.$t->m:''));
ok(preg_replace_callback('/>([^<]+)</u', fn($m)=>'>'.mb_strtoupper($m[1]).'<', $paras)===str_replace("\n",'',$t['content']), 'all content translated, in order, markup kept');
ok('EN Заголовок'===$t['title'] && 'img'===$t['image_prompt'] && 2===count($t['tags']), 'short fields translated in their own request');
ok(count(FakeClient::$calls) > 3 && 0===strpos(FakeClient::$calls[1],"===TITLE===") && false===strpos(FakeClient::$calls[1],'===CONTENT==='), 'whole, then short fields, then content pieces');
ok(FakeClient::$cut >= 2 && $t['usage']['total_tokens']===count(FakeClient::$calls)-FakeClient::$cut, 'too-long pieces halved again; usage summed over the requests that were used');

FakeClient::$calls=[]; FakeClient::$limit = 60;
$t = GAP_Generator::translate_article($article,'en');
ok(is_wp_error($t) && 'gap_truncated'===$t->c, 'still too long after splitting: the cut-off error');

ok(null===GAP_Generator::split_html('<p>один</p>') && ['<p>a</p>','<p>b</p>']===GAP_Generator::split_html('<p>a</p><p>b</p>'), 'split on block tags, nothing to split');
ok(["<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->\n","<!-- wp:paragraph --><p>b</p><!-- /wp:paragraph -->"]===GAP_Generator::split_html("<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->\n<!-- wp:paragraph --><p>b</p><!-- /wp:paragraph -->"), 'editor blocks split before their comment, not inside');
gap_test_done();
