<?php
/**
 * PHPUnit tests for the TenUpWPScrubber\Helpers functions.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;
use TenUpWPScrubber\Helpers;

/**
 * Class ScrubUsersProgressTest
 */
final class ScrubUsersProgressTest extends TestCase {

	/**
	 * Build a wpdb mock holding two users.
	 *
	 * @return void
	 */
	private function mock_wpdb() {
		global $wpdb;

		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->users    = 'wp_users';
		$wpdb->usermeta = 'wp_usermeta';

		$users = [
			[
				'ID'         => 1,
				'user_login' => 'one',
				'user_email' => 'one@example.com',
			],
			[
				'ID'         => 2,
				'user_login' => 'two',
				'user_email' => 'two@example.com',
			],
		];

		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'sql' );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '2' );
		$wpdb->shouldReceive( 'get_results' )->andReturn( $users, [] );
	}

	/**
	 * Test that scrub_users shows a progress bar ticked once per user and once per user meta pass.
	 */
	public function test_scrub_users_ticks_progress_per_user() {
		$this->mock_wpdb();

		$users_progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$users_progress->shouldReceive( 'tick' )->times( 2 );
		$users_progress->shouldReceive( 'finish' )->once();

		$meta_progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$meta_progress->shouldReceive( 'tick' )->times( 2 );
		$meta_progress->shouldReceive( 'finish' )->once();

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )
			->once()
			->with( 'Scrubbing users', 2 )
			->andReturn( $users_progress );

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )
			->once()
			->with( 'Scrubbing user meta', 2 )
			->andReturn( $meta_progress );

		Helpers\scrub_users( [ 'example.com' ], [], null, false );

		$this->assertConditionsMet();
	}
}
