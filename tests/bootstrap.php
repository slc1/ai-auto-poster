<?php
/**
 * Shared setup for the plugin's unit tests. They run without WordPress or a database:
 * each test file defines the WP functions it needs as small stubs.
 *
 * Run all:  php tests/run.php
 * Run one:  php tests/test-generator.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
define( 'GAP_TEST_PLUGIN', dirname( __DIR__ ) );

$GLOBALS['gap_test_failures'] = 0;

function ok( $cond, $msg ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$GLOBALS['gap_test_failures'];
	}
}

function gap_test_done() {
	exit( $GLOBALS['gap_test_failures'] ? 1 : 0 );
}

/** Cyr2Lat plugin folder: CYR2LAT_DIR env var, or the sibling wp-content/plugins/cyr2lat. Exit code 2 = skipped. */
function gap_test_cyr2lat() {
	$dir = getenv( 'CYR2LAT_DIR' ) ?: dirname( GAP_TEST_PLUGIN ) . '/cyr2lat';
	if ( ! is_file( $dir . '/src/php/ConversionTables.php' ) ) {
		echo "SKIP Cyr2Lat not found (set CYR2LAT_DIR)\n";
		exit( 2 );
	}
	return $dir;
}

// Identity gettext stubs.
function __( $s, $d = null ) { return $s; }
function esc_html__( $s, $d = null ) { return $s; }
function esc_attr__( $s, $d = null ) { return $s; }
function _n( $s, $p, $n, $d = null ) { return 1 == $n ? $s : $p; }
function _x( $s, $c, $d = null ) { return $s; }

// Records actions so tests can check progress reports (gap_progress).
$GLOBALS['gap_actions'] = array();
function do_action( $hook, ...$args ) { $GLOBALS['gap_actions'][] = array( $hook, $args ); }

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
function wp_doing_ajax() { return ! empty( $GLOBALS['gap_doing_ajax'] ); }
