<?php
require __DIR__ . '/bootstrap.php';
// GAP_Updater: GitHub releases offered through the WordPress update screens. HTTP and transients are stubs.
class WP_Error { public $c; function __construct($c='',$m=''){ $this->c=$c; } }
function is_wp_error($x){ return $x instanceof WP_Error; }
function add_filter(){} function add_action(){}
function plugin_basename($f){ return 'ai-auto-poster/ai-auto-poster.php'; }
function esc_html($s){ return htmlspecialchars((string)$s, ENT_QUOTES); }

function make_clickable($s){ return preg_replace('#(https://\S+)#','<a href="$1">$1</a>',$s); }
function trailingslashit($s){ return rtrim($s,'/').'/'; } function untrailingslashit($s){ return rtrim($s,'/'); }
$GLOBALS['tr']=[]; $GLOBALS['http_calls']=0;
function get_site_transient($k){ return $GLOBALS['tr'][$k] ?? false; }
function set_site_transient($k,$v,$t){ $GLOBALS['tr'][$k]=$v; $GLOBALS['ttl']=$t; }
function delete_site_transient($k){ unset($GLOBALS['tr'][$k]); }
function wp_remote_get($url,$a){ $GLOBALS['http_calls']++; $GLOBALS['url']=$url; $GLOBALS['ua']=$a['headers']['User-Agent']; return $GLOBALS['http']; }
function wp_remote_retrieve_response_code($r){ return $r['code']; }
function wp_remote_retrieve_body($r){ return $r['body']; }
$GLOBALS['disk_version']='1.1.0';
function get_file_data($f,$h,$c){ return ['Version'=>$GLOBALS['disk_version']]; }
define('GAP_VERSION','1.1.0');
define('GAP_FILE', sys_get_temp_dir().'/gap-upd-'.getmypid().'/ai-auto-poster.php');
require GAP_TEST_PLUGIN.'/includes/class-gap-updater.php';

$rel = fn($tag,$extra=[]) => ['code'=>200,'body'=>json_encode(array_merge(['tag_name'=>$tag,'html_url'=>'https://github.com/slc1/ai-auto-poster/releases/tag/'.$tag,'body'=>"## Changes\n- **New** thing\n- fix `x`\n\nMore at https://example.com",'published_at'=>'2026-12-23T10:00:00Z','zipball_url'=>'https://api.github.com/zip/'.$tag,
	'assets'=>[['name'=>'other.zip','browser_download_url'=>'https://x/other.zip'],['name'=>'ai-auto-poster.zip','browser_download_url'=>'https://github.com/dl/ai-auto-poster.zip']]],$extra))];

$GLOBALS['http'] = $rel('v1.2.0');
$t = GAP_Updater::check((object)['response'=>[],'no_update'=>[]]);
$i = $t->response['ai-auto-poster/ai-auto-poster.php'] ?? null;
ok($i && '1.2.0'===$i->new_version && 'https://github.com/dl/ai-auto-poster.zip'===$i->package && 'ai-auto-poster'===$i->slug, 'newer release offered, attached zip preferred');
ok(false!==strpos($GLOBALS['url'],'/repos/slc1/ai-auto-poster/releases/latest') && 'AI-Auto-Poster-Updater'===$GLOBALS['ua'], 'GitHub latest release API, generic user agent');
GAP_Updater::check((object)['response'=>[]]);
ok(1===$GLOBALS['http_calls'] && GAP_Updater::CACHE_TTL===$GLOBALS['ttl'], 'cached for 12 hours');

$GLOBALS['tr']=[]; $GLOBALS['http'] = $rel('v1.1.0');
$t = GAP_Updater::check((object)['response'=>[],'no_update'=>[]]);
ok(!$t->response && isset($t->no_update['ai-auto-poster/ai-auto-poster.php']), 'same version: listed as up to date (auto-update toggle works)');

$GLOBALS['tr']=[]; $GLOBALS['http'] = $rel('v1.3.0',['assets'=>[]]);
$t = GAP_Updater::check((object)['response'=>[]]);
ok('https://api.github.com/zip/v1.3.0'===$t->response['ai-auto-poster/ai-auto-poster.php']->package, 'no attached zip: source zip');

$GLOBALS['tr']=[]; $GLOBALS['http'] = ['code'=>403,'body'=>'rate limited']; $n=$GLOBALS['http_calls'];
$t = GAP_Updater::check((object)['response'=>[]]);
GAP_Updater::check((object)['response'=>[]]);
ok(!$t->response && GAP_Updater::ERROR_TTL===$GLOBALS['ttl'] && $n+1===$GLOBALS['http_calls'], 'GitHub error: nothing offered, retried after an hour');

ok(null===GAP_Updater::parse_release(['tag_name'=>'v2.0.0','prerelease'=>true,'zipball_url'=>'z']) && null===GAP_Updater::parse_release(['tag_name'=>'latest','zipball_url'=>'z']), 'pre-releases and odd tags ignored');

// Just updated: the old code (old GAP_VERSION) is still loaded, the file on disk is new.
$GLOBALS['tr']=[]; $GLOBALS['http'] = $rel('v1.2.0'); $GLOBALS['disk_version']='1.2.0';
$t = GAP_Updater::check((object)['response'=>[],'no_update'=>[]]);
ok(!$t->response && isset($t->no_update['ai-auto-poster/ai-auto-poster.php']), 'version read from disk: no update offered right after updating');
$GLOBALS['disk_version']='1.1.0';

// A git checkout is never offered an update.
$GLOBALS['tr']=[]; $GLOBALS['http'] = $rel('v9.0.0');
@mkdir(dirname(GAP_FILE).'/.git',0777,true);
$t = GAP_Updater::check((object)['response'=>[]]);
ok(!$t->response, 'git checkout: no update');
rmdir(dirname(GAP_FILE).'/.git'); rmdir(dirname(GAP_FILE));

// View details.
$GLOBALS['tr']=[]; $GLOBALS['http'] = $rel('v1.2.0');
$info = GAP_Updater::info(false,'plugin_information',(object)['slug'=>'ai-auto-poster']);
ok('1.2.0'===$info->version && false!==strpos($info->sections['changelog'],'<li><strong>New</strong> thing</li>') && false!==strpos($info->sections['changelog'],'<code>x</code>') && false!==strpos($info->sections['changelog'],'<a href="https://example.com">'), 'details: version and changelog HTML');
ok('kept'===GAP_Updater::info('kept','plugin_information',(object)['slug'=>'akismet']), 'other plugins untouched');
ok(false===strpos(GAP_Updater::notes_html('<script>x</script>'),'<script>'), 'notes escaped');

// Folder of GitHub's source zip renamed.
class FS { public $moved; function move($a,$b,$o){ $this->moved=[$a,$b]; return true; } }
$GLOBALS['wp_filesystem'] = new FS();
$r = GAP_Updater::fix_folder('/tmp/up/slc1-ai-auto-poster-abc123/','/tmp/up',null,['plugin'=>'ai-auto-poster/ai-auto-poster.php']);
ok('/tmp/up/ai-auto-poster/'===$r && ['/tmp/up/slc1-ai-auto-poster-abc123','/tmp/up/ai-auto-poster']===$GLOBALS['wp_filesystem']->moved, 'source zip folder renamed');
$GLOBALS['wp_filesystem']->moved=null;
ok('/tmp/up/ai-auto-poster/'===GAP_Updater::fix_folder('/tmp/up/ai-auto-poster/','/tmp/up',null,['plugin'=>'ai-auto-poster/ai-auto-poster.php']) && null===$GLOBALS['wp_filesystem']->moved, 'right folder kept');
ok('/tmp/up/x/'===GAP_Updater::fix_folder('/tmp/up/x/','/tmp/up',null,['plugin'=>'akismet/akismet.php']), 'other plugins untouched');
gap_test_done();
