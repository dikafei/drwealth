<?php
/**
 * Small spacing fixes:
 *  - space under the author box on posts (before "Read next")
 *  - space under the comment box (before the footer)
 *  - gap between the My account menu items
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'wp_head',
	function () {
		?>
		<style id="drwealth-spacing-fixes">
			.single article > .dw-wrap { padding-bottom: 48px; }
			#comments { padding-bottom: 72px; }
			.woocommerce-MyAccount-navigation ul { display: flex; flex-direction: column; gap: 6px; }
		</style>
		<?php
	},
	99
);
