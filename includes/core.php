<?php
/**
 * Core plugin functionality.
 *
 * @package TenUpWPScrubber
 */

namespace TenUpWPScrubber\Core;

/**
 * Default setup routine
 *
 * @return void
 */
function setup(): void {
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		\WP_CLI::add_command( 'scrub', '\TenUpWPScrubber\Command' );

		if ( defined( 'VIP_GO_APP_ENVIRONMENT' ) ) {
			add_action( 'vip_datasync_cleanup', __NAMESPACE__ . '\\vip_scrub_data' );
		}
	}

	do_action( 'wp_scrubber_loaded' );
}

/**
 * Scrub data on WP VIP data sync
 *
 * @return void
 */
function vip_scrub_data(): void {
	/**
	 * Filters the WP-CLI command run on a VIP data sync.
	 *
	 * @param string $command WP-CLI command without the leading wp.
	 */
	$command = apply_filters( 'wp_scrubber_vip_cleanup_command', 'scrub all' );
	\WP_CLI::runCommand( $command );
}
