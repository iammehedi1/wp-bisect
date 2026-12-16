<?php
add_action( 'wp_footer', function () {
	if ( defined( 'FIXTURE_NOISE_05' ) ) {
		echo '<p>THEME-CONFLICT</p>';
	}
} );
