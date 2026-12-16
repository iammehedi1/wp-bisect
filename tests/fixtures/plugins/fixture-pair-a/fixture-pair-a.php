<?php
/**
 * Plugin Name: Fixture: pair A
 * Description: Test fixture. Declares a global helper that fixture-pair-b also declares; each is fine alone, both together fatal ("Cannot redeclare").
 * Version: 1.0.0
 */
add_action( 'plugins_loaded', function () {
	require __DIR__ . '/helper.php';
} );
