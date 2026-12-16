<?php
require __DIR__ . '/bootstrap.php';
$GLOBALS['filters']=[];
function add_filter($h,$cb,$p=10){ $GLOBALS['filters'][$h][]=$cb; }
function remove_filter($h,$cb,$p=10){ $GLOBALS['filters'][$h]=array_values(array_filter($GLOBALS['filters'][$h]??[], fn($x)=>$x!==$cb)); }
function apply_filters($h,$v){ foreach($GLOBALS['filters'][$h]??[] as $cb) $v=$cb($v); return $v; }
function get_locale(){ return 'ru_RU'; }
function pll_languages_list($a){ $d=['slug'=>['uk','ru','en'],'name'=>['Українська','Русский','English'],'locale'=>['uk','ru_RU','en_US']]; return $d[$a['fields']]; }
function pll_default_language(){ return 'uk'; }
require GAP_TEST_PLUGIN.'/includes/class-gap-lang.php';
require GAP_TEST_PLUGIN.'/includes/class-gap-generator.php';
require gap_test_cyr2lat().'/src/php/ConversionTables.php';
$slug = function(){ $t=\CyrToLat\ConversionTables::get(apply_filters('ctl_locale', get_locale())); return strtr(mb_strtolower('Аудит безпеки підприємства'), $t); };
ok(strpos($slug(),'є')!==false || strpos($slug(),'ye')===false, 'baseline (site locale ru_RU) loses є: '.$slug());
$in = GAP_Generator::with_slug_locale('uk', $slug);
ok($in==='audyt bezpeky pidpryiemstva' || strpos($in,'ye')!==false || strpos($in,'ie')!==false, 'with uk post language: '.$in);
ok(strpos($in,'є')===false, 'no raw є left');
ok(empty($GLOBALS['filters']['ctl_locale']), 'filter removed afterwards');
ok(GAP_Generator::with_slug_locale('ru', fn()=>apply_filters('ctl_locale','x'))==='ru_RU', 'ru post -> ru_RU table');
try { GAP_Generator::with_slug_locale('uk', function(){ throw new Exception('boom'); }); } catch (Exception $e) {}
ok(empty($GLOBALS['filters']['ctl_locale']), 'filter removed even on exception');
gap_test_done();
