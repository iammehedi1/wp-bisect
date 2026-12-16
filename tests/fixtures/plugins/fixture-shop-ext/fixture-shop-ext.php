<?php
/**
 * Plugin Name: Fixture: shop extension
 * Description: Test fixture. Requires fixture-shop and calls it on plugins_loaded, so loading it without fixture-shop is a fatal error. Prints a broken checkout marker.
 * Version: 1.0.0
 * Requires Plugins: fixture-shop
 */
add_action( 'plugins_loaded', function () {
	fixture_shop_version(); // Fatal if fixture-shop is not active.
} );
add_action( 'wp_footer', function () {
	echo '<p>SHOP-EXT-BROKEN-CHECKOUT</p>';
} );
