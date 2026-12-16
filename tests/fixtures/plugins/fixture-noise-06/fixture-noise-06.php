<?php
/**
 * Plugin Name: Fixture: noise 06
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.06
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-06 -->";
} );
