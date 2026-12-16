<?php
/**
 * Runs every tests/test-*.php in its own PHP process (the files define conflicting WP stubs).
 *
 *   php tests/run.php
 *
 * Exit code is non-zero if any test file fails.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$failed = 0;
foreach ( glob( __DIR__ . '/test-*.php' ) as $file ) {
	$out  = array();
	$code = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $out, $code );
	$pass   = count( preg_grep( '/^PASS /', $out ) );
	$status = 0 === $code ? 'ok' : ( 2 === $code ? 'skipped' : 'FAILED' );
	printf( "%-30s %-8s %d passed\n", basename( $file ), $status, $pass );
	if ( 0 !== $code && 2 !== $code ) {
		++$failed;
		foreach ( $out as $line ) {
			if ( 0 !== strpos( $line, 'PASS ' ) ) {
				echo '    ' . $line . "\n";
			}
		}
	}
}
exit( $failed ? 1 : 0 );
