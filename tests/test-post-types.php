<?php
require __DIR__ . '/bootstrap.php';
// "Post types" setting: default, the list of selectable types, and lookups.
function get_option($k,$d=false){ return $GLOBALS['options'][$k] ?? $d; }
function sanitize_key($k){ return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$k)); }
function get_post_types($args,$out){
	$t=function($n){ return (object)['labels'=>(object)['name'=>$n]]; };
	return ['post'=>$t('Posts'),'page'=>$t('Pages'),'attachment'=>$t('Media'),'book'=>$t('Books'),'wp_block'=>$t('Patterns'),'wp_navigation'=>$t('Navigation')];
}
require GAP_TEST_PLUGIN.'/includes/class-gap-plugin.php';

ok(GAP_Plugin::enabled_post_types()===['post'], 'default: posts only');
ok(GAP_Plugin::supports_type('post') && !GAP_Plugin::supports_type('page'), 'default lookups');
ok(['post','page','book']===array_keys(GAP_Plugin::post_type_options()), 'standard and custom types listed; media and WP internals skipped');
ok('Books'===GAP_Plugin::post_type_options()['book'], 'labels come from the type');

$GLOBALS['options'][GAP_Plugin::OPTION]=['post_types'=>['page','book']];
ok(GAP_Plugin::supports_type('book') && GAP_Plugin::supports_type('page') && !GAP_Plugin::supports_type('post'), 'saved selection used');
$GLOBALS['options'][GAP_Plugin::OPTION]=['post_types'=>[]];
ok(GAP_Plugin::enabled_post_types()===[], 'everything switched off');
ok(!GAP_Plugin::supports_type(''), 'empty type never supported');

gap_test_done();
