<?php
require __DIR__ . '/bootstrap.php';
// GAP_Facebook: reading the Graph API and RSS/Atom feeds, turning a post into an article, and the
// task run (first check, new posts, duplicates, failures). The generator and the DB are fakes.
class WP_Error { public $c; public $m; function __construct($c,$m=''){ $this->c=$c; $this->m=$m; } function get_error_message(){ return $this->m; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function wp_strip_all_tags($s){ return trim(strip_tags((string)$s)); }
function esc_html($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s){ return (string)$s; } function esc_url_raw($s){ return (string)$s; }
function make_clickable($s){ return preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $s); }
function wp_parse_url($u,$c=-1){ return parse_url($u,$c); }
function wp_json_encode($x){ return json_encode($x); }
function wp_date($f,$t){ return date($f,$t); }
function current_time($t,$g=false){ return '2026-12-17 10:00:00'; }
function update_post_meta($id,$k,$v){ $GLOBALS['meta'][$id][$k]=$v; }
function get_posts($a){ foreach($GLOBALS['meta'] as $id=>$m){ if(($m[$a['meta_key']]??null)===$a['meta_value']) return [$id]; } return []; }

$GLOBALS['http']=[]; $GLOBALS['requested']=[];
function wp_remote_get($url,$a){ $GLOBALS['requested'][]=$url; return $GLOBALS['http']; }
function wp_remote_retrieve_body($r){ return $r['body']; }
function wp_remote_retrieve_response_code($r){ return $r['code']; }

class GAP_Lang { static function all_languages_query($a){ return $a; } }
class GAP_Plugin { static $problem=''; static function images_problem(){ return self::$problem; } static function images_supported(){ return ''===self::$problem; } }
class GAP_Scheduler { static $queued=[]; static $retried=[]; static function queue_image($id){ self::$queued[]=$id; return true; }
	static function retry_translations($id,$langs){ if(!$langs) return ''; self::$retried[]=[$id,$langs]; return 'RETRY '.implode(',',$langs); } }
class GAP_DB {
	static $logs=[]; static $task=[];
	static function log($t,$l,$m,$p=0){ self::$logs[]=[$l,$m,$p]; }
	static function update_task($id,$d){ foreach($d as $k=>$v){ $GLOBALS['task']->$k=$v; } }
}
class GAP_Generator {
	static $published=[]; static $fail=false; static $rewrites=[]; static $next=100;
	static function resolve_languages($csv){ return ['uk','en']; }
	static $fail_en=false;
	static function translate_set($a,$langs){ $t=$a; $t['title']='EN '.$a['title'];
		return self::$fail_en ? [['uk'=>$a],['[en] translation: cut off'],['en']] : [['uk'=>$a,'en'=>$t],[],[]]; }
	static function generate_article($p){ self::$rewrites[]=$p; return ['title'=>'Стаття','content'=>'<p>AI</p>','excerpt'=>'','meta_description'=>'','focus_keyword'=>'','tags'=>[],'image_prompt'=>'photo']; }
	static function publish_set($articles,$o,$image){
		if (self::$fail) return new WP_Error('x','DB is down');
		$id=++self::$next; self::$published[]=['articles'=>$articles,'o'=>$o,'image'=>$image];
		return ['posts'=>['uk'=>$id,'en'=>$id+50],'warnings'=>[],'attachment_id'=>$image?7:0];
	}
}
require GAP_TEST_PLUGIN.'/includes/class-gap-facebook.php';

// --- page address ---
ok(GAP_Facebook::normalize_page('https://www.facebook.com/detective.agency/?ref=x')==='detective.agency', 'page from URL');
ok(GAP_Facebook::normalize_page('https://m.facebook.com/profile.php?id=1000123')==='1000123', 'page id from profile.php URL');
ok(GAP_Facebook::normalize_page(' 123456 ')==='123456', 'bare id kept');

// --- Graph API ---
$GLOBALS['http']=['code'=>200,'body'=>json_encode(['data'=>[
	['id'=>'1_2','message'=>"Перший рядок.\r\nДругий",'created_time'=>'2026-12-16T10:00:00+0000','permalink_url'=>'https://fb.com/p/2','full_picture'=>'https://cdn/x.jpg'],
	['id'=>'1_1','created_time'=>'2026-12-15T10:00:00+0000'],
]])];
$items = GAP_Facebook::fetch(['via'=>'graph','page'=>'1','token'=>'SECRET']);
ok(is_array($items) && 2===count($items) && 'fb:1_2'===$items[0]['id'], 'graph posts parsed');
ok("Перший рядок.\nДругий"===$items[0]['text'] && 'https://cdn/x.jpg'===$items[0]['image'] && ''===$items[1]['text'], 'text normalized, picture kept, no message -> empty');
ok(false!==strpos($GLOBALS['requested'][0],'graph.facebook.com/1/posts?') && false!==strpos($GLOBALS['requested'][0],'access_token=SECRET'), 'graph URL');
$GLOBALS['http']=['code'=>400,'body'=>json_encode(['error'=>['message'=>'Session has expired','code'=>190]])];
$e = GAP_Facebook::fetch(['via'=>'graph','page'=>'1','token'=>'SECRET']);
ok(is_wp_error($e) && false!==strpos($e->m,'Session has expired') && false!==strpos($e->m,'new page access token') && false===strpos($e->m,'SECRET'), 'expired token explained, token not in message');
ok(is_wp_error(GAP_Facebook::fetch(['via'=>'graph','page'=>'','token'=>''])), 'graph without page/token -> error');

// --- RSS 2.0 (rss.app style) ---
$rss = '<?xml version="1.0"?><rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>
<item><title>Новина дня</title><link>https://www.facebook.com/page/posts/111</link><guid>https://www.facebook.com/page/posts/111</guid>
<description><![CDATA[<div><img src="https://scontent/a.jpg?x=1&amp;y=2"><p>Абзац один &amp; два.</p><p>Абзац три<br>рядок</p></div>]]></description>
<pubDate>Wed, 16 Dec 2026 09:00:00 GMT</pubDate></item>
<item><title>Друга</title><link>https://www.facebook.com/page/posts/110</link><guid>g110</guid><description>Текст</description>
<media:content url="https://scontent/b.jpg" medium="image"/><pubDate>Tue, 15 Dec 2026 09:00:00 GMT</pubDate></item>
</channel></rss>';
$items = GAP_Facebook::parse_feed($rss);
ok(2===count($items) && 'https://www.facebook.com/page/posts/111'===$items[0]['id'], 'rss items parsed, guid as id');
ok("Абзац один & два.\n\nАбзац три\nрядок"===$items[0]['text'], 'rss html -> text with paragraphs: '.json_encode($items[0]['text']));
ok('https://scontent/a.jpg?x=1&y=2'===$items[0]['image'] && 'https://scontent/b.jpg'===$items[1]['image'], 'image from <img> and from media:content');
ok(is_wp_error(GAP_Facebook::parse_feed('<html><body>login</body')), 'not a feed -> error');
// Atom
$atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><id>tag:1</id><title>A</title><link rel="alternate" href="https://fb.com/1"/><content type="html">&lt;p&gt;Hi&lt;/p&gt;</content><published>2026-12-16T09:00:00Z</published></entry></feed>';
$items = GAP_Facebook::parse_feed($atom);
ok(1===count($items) && 'tag:1'===$items[0]['id'] && 'https://fb.com/1'===$items[0]['url'] && 'Hi'===$items[0]['text'], 'atom entry parsed');
// No XXE: the external entity is not loaded.
$xxe = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><guid>1</guid><description>&x;</description></item></channel></rss>';
$items = GAP_Facebook::parse_feed($xxe);
ok(is_wp_error($items) || false===strpos(json_encode($items),'root:'), 'external entities not expanded');

// --- title and content ---
ok('Короткий заголовок'===GAP_Facebook::make_title("Короткий заголовок\nтекст"), 'first line is the title');
$long = 'Сьогодні наша агенція провела велике розслідування. Деталі читайте нижче у пості, там багато цікавого для всіх';
ok('Сьогодні наша агенція провела велике розслідування.'===GAP_Facebook::make_title($long), 'long line cut at sentence end');
$t = GAP_Facebook::make_title(str_repeat('слово ', 30));
ok(mb_strlen($t)<=70 && '…'===mb_substr($t,-1), 'no sentence end -> word cut with ellipsis');
ok('Резерв'===GAP_Facebook::make_title('https://x.com/a', 'Резерв'), 'URL-only line -> fallback');
$html = GAP_Facebook::text_to_html("Рядок 1\nРядок <2>\n\nДив. https://x.com/a");
ok("<p>Рядок 1<br>\nРядок &lt;2&gt;</p>\n<p>Див. <a href=\"https://x.com/a\">https://x.com/a</a></p>"===$html, 'paragraphs, breaks, escaping, links');
$a = GAP_Facebook::copy_article(['text'=>"Заголовок\nТіло",'title'=>'','image'=>'']);
ok('Заголовок'===$a['title'] && 'Заголовок Тіло'===$a['meta_description'] && []===$a['tags'], 'copied article');

// --- task run ---
$GLOBALS['meta']=[];
$feed2 = function($ids){ $x=''; foreach($ids as $i=>$id){ $x.="<item><guid>$id</guid><link>https://fb.com/$id</link><description>Пост $id</description><pubDate>".gmdate('D, d M Y H:i:s',1800000000+$id*60)." GMT</pubDate></item>"; } return ['code'=>200,'body'=>"<rss><channel>$x</channel></rss>"]; };
$GLOBALS['task'] = (object)['id'=>9,'task_type'=>'facebook','languages'=>'','prompt'=>'','char_count'=>2000,'post_status'=>'publish','generate_image'=>1,'author_id'=>2,'category_id'=>4,'runs'=>0,
	'source'=>json_encode(['via'=>'rss','feed'=>'https://rss.app/f.xml','per_run'=>2]),'source_state'=>''];
$task = $GLOBALS['task'];

$GLOBALS['http'] = $feed2([3,2,1]);
GAP_Facebook::run_task($task);
$st = GAP_Facebook::state($task);
ok($st['init'] && ['3','2','1']===$st['seen'] && !GAP_Generator::$published, 'first check: existing posts skipped, nothing copied');
ok('info'===GAP_DB::$logs[0][0] && false!==strpos(GAP_DB::$logs[0][1],'3 posts'), 'first check logged');

GAP_DB::$logs=[];
$GLOBALS['http'] = $feed2([6,5,4,3,2,1]);
$done = GAP_Facebook::run_task($task);
ok(2===count($done) && 2===count(GAP_Generator::$published), 'per_run limits the copies to 2');
$p0 = GAP_Generator::$published[0];
ok('Пост 4'===$p0['articles']['uk']['title'] && 'EN Пост 4'===$p0['articles']['en']['title'], 'oldest new post first, translated');
ok(false!==strpos($p0['articles']['uk']['content'],'https://fb.com/4') && false!==strpos($p0['articles']['en']['content'],'Source:'), 'source link added before translating');
ok(['status'=>'publish','author'=>2,'category'=>4,'task_id'=>9,'keywords'=>'']===$p0['o'] && null===$p0['image'], 'task options passed, no picture');
ok('4'===$GLOBALS['meta'][$done[0]]['_gap_source_id'] && 'https://fb.com/4'===$GLOBALS['meta'][$done[0]]['_gap_source_url'], 'source id/url stored on the post');
ok([$done[0],$done[1]]===GAP_Scheduler::$queued, 'no picture + generate_image -> image queued in background');
ok('success'===GAP_DB::$logs[0][0] && false!==strpos(GAP_DB::$logs[0][1],'background'), 'success logged with background note');
ok(in_array('4',GAP_Facebook::state($task)['seen'],true) && !in_array('6',GAP_Facebook::state($task)['seen'],true), 'copied marked seen, the rest wait');

// Duplicate guard: post 6 (the only one left) already has a WordPress post, e.g. after a lost state.
GAP_Generator::$published=[]; GAP_Scheduler::$queued=[];
$GLOBALS['meta'][555]['_gap_source_id']='6';
$done = GAP_Facebook::run_task($task);
ok(!$done && !GAP_Generator::$published && in_array('6',GAP_Facebook::state($task)['seen'],true), 'already imported post skipped, not copied twice');

// Failures: retried, then given up after MAX_FAILS.
GAP_Generator::$published=[]; GAP_DB::$logs=[]; GAP_Generator::$fail=true;
$GLOBALS['http'] = $feed2([7]);
for ($i=1;$i<=3;$i++) { GAP_Facebook::run_task($task); }
$st = GAP_Facebook::state($task);
ok(3===count(GAP_DB::$logs) && false!==strpos(GAP_DB::$logs[0][1],'try again') && false!==strpos(GAP_DB::$logs[2][1],'after 3 failed'), 'failure retried, then skipped');
ok(in_array('7',$st['seen'],true) && !isset($st['fails']['7']) && 'error'===$task->last_status, 'given-up post marked seen');
GAP_Generator::$fail=false;

// "Earlier posts to copy": the first check copies the N latest posts already on the page.
GAP_Generator::$published=[]; GAP_DB::$logs=[]; GAP_Scheduler::$queued=[];
$t2 = (object)(array)$task; $GLOBALS['task']=$t2;
$t2->source = json_encode(['via'=>'rss','feed'=>'https://rss.app/f.xml','per_run'=>2,'initial'=>3]); $t2->source_state='';
$GLOBALS['http'] = $feed2([11,15,12,14,13]);
ok(false!==strpos(GAP_Facebook::check($t2),'3 not copied yet'), 'check before first run counts the initial posts');
$done = GAP_Facebook::run_task($t2);
$st = GAP_Facebook::state($t2);
ok(['Пост 13','Пост 14']===array_map(fn($p)=>$p['articles']['uk']['title'],GAP_Generator::$published), 'first check copies the latest of them, oldest first, per_run at a time');
ok(in_array('11',$st['seen'],true) && in_array('12',$st['seen'],true) && !in_array('15',$st['seen'],true), 'older posts skipped, the rest wait');
ok(false!==strpos(GAP_DB::$logs[0][1],'3 latest') && false!==strpos(GAP_DB::$logs[0][1],'2 older'), 'first check logged with counts');
GAP_Generator::$published=[];
GAP_Facebook::run_task($t2);
ok(['Пост 15']===array_map(fn($p)=>$p['articles']['uk']['title'],GAP_Generator::$published), 'remaining initial post copied at the next check');
ok(GAP_Facebook::FETCH===GAP_Facebook::initial_count(GAP_Facebook::config((object)['source'=>json_encode(['skip_old'=>0])]))
	&& 0===GAP_Facebook::initial_count(GAP_Facebook::config((object)['source'=>json_encode(['skip_old'=>1])]))
	&& 25===GAP_Facebook::initial_count(['initial'=>99]), 'legacy skip_old mapped, value clamped');
$GLOBALS['task']=$task;

// A failed translation is queued again for the new post.
GAP_Generator::$published=[]; GAP_DB::$logs=[]; GAP_Generator::$fail_en=true;
$t3 = (object)(array)$task; $t3->source = json_encode(['via'=>'rss','feed'=>'https://rss.app/f.xml','initial'=>1]); $t3->source_state=''; $GLOBALS['task']=$t3;
$GLOBALS['http'] = $feed2([21]);
$done = GAP_Facebook::run_task($t3);
ok([[$done[0],['en']]]===GAP_Scheduler::$retried && false!==strpos(end(GAP_DB::$logs)[1],'RETRY en'), 'failed translation retried, noted in the log');
GAP_Generator::$fail_en=false; $GLOBALS['task']=$task;

// Picture from the post, rewrite mode.
GAP_Generator::$published=[]; GAP_Scheduler::$queued=[];
$task->source = json_encode(['via'=>'rss','feed'=>'https://rss.app/f.xml','per_run'=>3,'text'=>'rewrite','link'=>0]);
$GLOBALS['http'] = ['code'=>200,'body'=>'<rss><channel><item><guid>8</guid><description><![CDATA[<img src="https://cdn/p.jpg"><p>Текст поста</p>]]></description></item></channel></rss>'];
GAP_Facebook::run_task($task);
$p = GAP_Generator::$published[0];
ok(['url'=>'https://cdn/p.jpg']===$p['image'] && !GAP_Scheduler::$queued, 'post picture used, nothing queued');
$rw = end(GAP_Generator::$rewrites);
ok('Текст поста'===$rw['source'] && 2000===$rw['chars'] && 'uk'===$rw['language'] && false===$rw['image'], 'rewrite gets the text; no image prompt when the post has a picture');
ok('<p>AI</p>'===$p['articles']['uk']['content'], 'no source link when disabled');

// Check source: nothing copied.
GAP_Generator::$published=[];
$GLOBALS['http'] = $feed2([10,8]);
$msg = GAP_Facebook::check($task);
ok(is_string($msg) && false!==strpos($msg,'2 posts read, 1 not copied') && !GAP_Generator::$published, 'check reports without copying: '.$msg);
$GLOBALS['http'] = ['code'=>404,'body'=>''];
ok(is_wp_error(GAP_Facebook::check($task)), 'check reports HTTP errors');

gap_test_done();
