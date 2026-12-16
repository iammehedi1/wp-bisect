<?php
/**
 * Plugin Name: Fixture: companion activator
 * Description: Test fixture. Like bundles that re-activate their add-on, it activates fixture-noise-12 whenever it finds it inactive. Under wp-bisect a skipped plugin looks inactive, so without the write guard this would save the reduced plugin list to the database.
 * Version: 1.0.0
 */
add_action( 'init', function () {
	$companion = 'fixture-noise-12/fixture-noise-12.php';
	if ( ! function_exists( 'activate_plugin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( file_exists( WP_PLUGIN_DIR . '/' . $companion ) && ! is_plugin_active( $companion ) ) {
		activate_plugin( $companion, '', false, true );
	}
} );
