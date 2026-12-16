<?php
/**
 * wp-bisect: WP-CLI package entry point.
 *
 * @package WPBisect
 */

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

// Loaded via Composer when installed with `wp package install`; via require when used with --require.
if ( ! class_exists( 'WPBisect\\Command' ) ) {
	foreach ( array( 'Bisector', 'TransportError', 'Session', 'Inventory', 'Checker', 'Report', 'Command' ) as $wp_bisect_class ) {
		require_once __DIR__ . "/src/$wp_bisect_class.php";
	}
}
require_once __DIR__ . '/loader/wp-bisect-loader.php';

WP_CLI::add_command( 'bisect', 'WPBisect\\Command' );
