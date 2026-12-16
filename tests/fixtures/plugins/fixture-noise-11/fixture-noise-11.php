<?php
/**
 * Plugin Name: Fixture: noise 11
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.11
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-11 -->";
} );
