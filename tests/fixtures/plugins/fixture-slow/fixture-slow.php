<?php
/**
 * Plugin Name: Fixture: slow
 * Description: Test fixture. Adds 700 ms to every front-end page (a slow remote call without a timeout, simulated).
 * Version: 1.0.0
 */
add_action( 'template_redirect', function () {
	usleep( 700000 );
} );
