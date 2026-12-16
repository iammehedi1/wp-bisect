<?php
/**
 * Plugin Name: Fixture: header breaker
 * Description: Test fixture. An over-eager firewall rule: answers 403 for the front page.
 * Version: 1.0.0
 */
add_action( 'template_redirect', function () {
	if ( is_front_page() || is_home() ) {
		status_header( 403 );
		nocache_headers();
		echo 'Blocked by fixture-header-breaker';
		exit;
	}
} );
