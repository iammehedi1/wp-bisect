<?php
/**
 * Plugin Name: Fixture: noise 09
 * Description: Test fixture. Harmless: adds an HTML comment to the footer.
 * Version: 1.0.09
 */
add_action( 'wp_footer', function () {
	echo "<!-- fixture-noise-09 -->";
} );
