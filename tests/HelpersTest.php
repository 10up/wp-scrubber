<?php
/**
 * PHPUnit tests for the TenUpWPScrubber helpers.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;

use function TenUpWPScrubber\Helpers\scrub_sensitive_data;

/**
 * Class HelpersTest
 */
class HelpersTest extends TestCase {

	/**
	 * Test that the sensitive user meta and options are removed and the admin email is replaced.
	 */
	public function test_scrub_sensitive_data() {
		global $wpdb;

		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->usermeta = 'wp_usermeta';

		$wpdb->shouldReceive( 'query' )
			->once()
			->with( "DELETE FROM wp_usermeta WHERE meta_key IN ('_application_passwords','community-events-location','_new_email')" );

		WP_Mock::userFunction( 'update_option' )->once()->with( 'admin_email', 'admin@example.com' );
		WP_Mock::userFunction( 'delete_option' )->once()->with( 'new_admin_email' );
		WP_Mock::userFunction( 'delete_option' )->once()->with( 'adminhash' );
		WP_Mock::userFunction( 'delete_site_option' )->once()->with( 'network_admin_hash' );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		scrub_sensitive_data();

		$this->assertConditionsMet();
	}

	/**
	 * Test that the signup log is emptied on multisite.
	 */
	public function test_scrub_sensitive_data_empties_registration_log_on_multisite() {
		global $wpdb;

		$wpdb                   = Mockery::mock( 'wpdb' );
		$wpdb->usermeta         = 'wp_usermeta';
		$wpdb->registration_log = 'wp_registration_log';

		WP_Mock::userFunction( 'update_option' );
		WP_Mock::userFunction( 'delete_option' );
		WP_Mock::userFunction( 'delete_site_option' );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		$wpdb->shouldReceive( 'query' )->once()->with( Mockery::pattern( '/^DELETE FROM wp_usermeta/' ) );
		$wpdb->shouldReceive( 'query' )->once()->with( 'TRUNCATE TABLE wp_registration_log' );

		scrub_sensitive_data();

		$this->assertConditionsMet();
	}
}
