<?php
/**
 * Plugin Name: Fixture: noise 10
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.10
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-10 -->";
} );
