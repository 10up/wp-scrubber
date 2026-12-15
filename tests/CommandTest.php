<?php
/**
 * PHPUnit tests for the TenUpWPScrubber\Command class.
 *
 * @package TenUpWPScrubber
 */

use TenUpWPScrubber\Command;
use WP_Mock\Tools\TestCase;

/**
 * Tests for the Command class.
 */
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
	 * Test that a config file that is not a JSON object stops the command.
	 */
	public function test_from_config_stops_when_config_is_not_a_json_object() {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		}

		$file = 'wp-scrubber-test-' . uniqid() . '.json';
		file_put_contents( WP_CONTENT_DIR . '/' . $file, 'not json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		WP_Mock::passthruFunction( 'sanitize_text_field' );
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $value ) {
				return rtrim( $value, '/' ) . '/';
			}
		);

		$logger = new WP_CLI\Loggers\Execution();
		WP_CLI::set_logger( $logger );

		$capture_exit = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		$capture_exit->setAccessible( true );
		$capture_exit->setValue( null, true );

		$command = new Command();
		$method  = $this->getInaccessibleMethod( $command, 'from_config' );

		try {
			$method->invokeArgs( $command, [ [ $file ], [] ] );
			$this->fail( 'The command did not stop.' );
		} catch ( WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( 'Config file is not a JSON object', $logger->stderr );
		} finally {
			$capture_exit->setValue( null, false );
			unlink( WP_CONTENT_DIR . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
}
