<?php
/**
 * Plugin Name: Fixture: noise 01
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.01
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-01 -->";
} );
