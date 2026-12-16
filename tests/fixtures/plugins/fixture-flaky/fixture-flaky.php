<?php
/**
 * Plugin Name: Fixture: flaky
 * Description: Test fixture. Throws on every third front-end request (a race that only sometimes loses), counted in a file so the CI run is deterministic.
 * Version: 1.0.0
 */
add_action( 'template_redirect', function () {
	$file = sys_get_temp_dir() . '/fixture-flaky-counter';
	$n    = (int) @file_get_contents( $file ) + 1;
	file_put_contents( $file, (string) $n );
	if ( 0 === $n % 3 ) {
		throw new RuntimeException( 'fixture-flaky lost the race' );
	}
} );
