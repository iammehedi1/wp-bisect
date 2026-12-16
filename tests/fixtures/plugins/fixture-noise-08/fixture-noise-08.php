<?php
/**
 * Plugin Name: Fixture: noise 08
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.08
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-08 -->";
} );
