<?php
/**
 * PHPUnit tests for the TenUpWPScrubber\Command class.
 */

use TenUpWPScrubber\Command;
use WP_Mock\Tools\TestCase;

class CommandTest extends TestCase {

	/**
	 * Test that calling 'all' runs scrub with correct modes.
	 */
	public function test_all_runs_scrub_with_correct_modes() {
		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'scrub' ] )
			->getMock();

		$args       = [];
		$assoc_args = [];

		$command->expects( $this->once() )
			->method( 'scrub' )
			->with( [ 'users', 'comments' ], $args, $assoc_args );

		$command->all( $args, $assoc_args );
	}

	/**
	 * Test that calling 'users' runs scrub with correct modes.
	 */
	public function test_users_runs_scrub_with_correct_modes() {
		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'scrub' ] )
			->getMock();

		$args       = [];
		$assoc_args = [];

		$command->expects( $this->once() )
			->method( 'scrub' )
			->with( [ 'users' ], $args, $assoc_args );

		$command->users( $args, $assoc_args );
	}

	/**
	 * Test that calling 'comments' runs scrub with correct modes.
	 */
	public function test_comments_runs_scrub_with_correct_modes() {
		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'scrub' ] )
			->getMock();

		$args       = [];
		$assoc_args = [];

		$command->expects( $this->once() )
			->method( 'scrub' )
			->with( [ 'comments' ], $args, $assoc_args );

		$command->comments( $args, $assoc_args );
	}

	/**
	 * Test that a dry run reports the default plan and does not scrub.
	 */
	public function test_dry_run_reports_default_plan_without_scrubbing() {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/wp-scrubber-missing' );
		}

		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';

		$wpdb->shouldReceive( 'get_var' )
			->with( 'SELECT COUNT(*) FROM wp_comments' )
			->andReturn( '3' );
		$wpdb->shouldReceive( 'get_var' )
			->with( 'SELECT COUNT(*) FROM wp_commentmeta' )
			->andReturn( '8' );
		$wpdb->shouldNotReceive( 'query', 'update', 'delete', 'insert' );

		$plan = [
			[
				'table'  => 'wp_comments',
				'name'   => '*',
				'action' => 'truncate',
				'rows'   => 3,
			],
			[
				'table'  => 'wp_commentmeta',
				'name'   => '*',
				'action' => 'truncate',
				'rows'   => 8,
			],
		];

		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $path ) {
				return rtrim( $path, '/' ) . '/';
			}
		);
		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'report' ] )
			->getMock();

		$command->expects( $this->once() )
			->method( 'report' )
			->with( $plan, 'json' );

		$command->comments(
			[],
			[
				'dry-run' => true,
				'format'  => 'json',
			]
		);
	}
}
