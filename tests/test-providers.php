<?php
require __DIR__ . '/bootstrap.php';
$GLOBALS['opt']=[];
function get_option($k,$d=[]){ return $GLOBALS['opt'][$k] ?? $d; }
function wp_parse_args($a,$d){ return array_merge($d,$a); }
require GAP_TEST_PLUGIN.'/includes/class-gap-plugin.php';
$GLOBALS['opt']['gap_settings']=['provider'=>'xai','api_key'=>'gsk_abc','text_model'=>'grok-4','image_model'=>'grok-2-image'];
$s=GAP_Plugin::settings();
ok($s['provider']==='groq','gsk_ key forces groq');
ok($s['text_model']==='openai/gpt-oss-120b','xai default model swapped to groq default');
ok(!GAP_Plugin::images_supported(),'groq: images unsupported');
$GLOBALS['opt']['gap_settings']=['api_key'=>'xai-abc','text_model'=>'openai/gpt-oss-120b','image_model'=>''];
$s=GAP_Plugin::settings();
ok($s['provider']==='xai' && $s['text_model']==='grok-4' && $s['image_model']==='grok-2-image','xai- key -> xai with its defaults');
ok(GAP_Plugin::images_supported(),'xai: images supported');
$GLOBALS['opt']['gap_settings']=['api_key'=>'gsk_x','text_model'=>'llama-3.3-70b-versatile'];
ok(GAP_Plugin::settings()['text_model']==='llama-3.3-70b-versatile','custom model kept');
gap_test_done();
