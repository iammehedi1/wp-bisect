<?php
/**
 * Plugin Name: Fixture: noise 05
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.05
 */
define( "FIXTURE_NOISE_05", true );
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-05 -->";
} );
