<?php
/**
 * Plugin Name: Fixture: pair B
 * Description: Test fixture. Declares the same global helper as fixture-pair-a.
 * Version: 1.0.0
 */
add_action( 'plugins_loaded', function () {
	require __DIR__ . '/helper.php';
} );
