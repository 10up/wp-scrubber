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

		WP_Mock::userFunction( 'path_is_absolute' )->andReturn( false );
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
		$method  = $this->getInaccessibleMethod( $command, 'load_config' );

		try {
			$method->invokeArgs( $command, [ [ 'config' => $file ] ] );
			$this->fail( 'The command did not stop.' );
		} catch ( WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( 'Config file is not a JSON object', $logger->stderr );
		} finally {
			$capture_exit->setValue( null, false );
			unlink( WP_CONTENT_DIR . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Test that using a config runs the default scrub before the config rules.
	 */
	public function test_config_runs_default_scrub_before_config_rules() {
		$calls = [];

		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $value ) {
				return rtrim( $value, '/' ) . '/';
			}
		);
		WP_Mock::userFunction( 'wp_get_environment_type' )->andReturn( 'local' );
		WP_Mock::userFunction( 'wp_cache_flush' );

		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->dbname      = 'test';
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';

		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' );
		$wpdb->shouldReceive( 'prepare' )->andReturn( '' );
		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function () use ( &$calls ) {
				$calls[] = 'comments';
			}
		);

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'load_config', 'from_config' ] )
			->getMock();

		$command->expects( $this->once() )
			->method( 'load_config' )
			->willReturnCallback(
				function () use ( &$calls ) {
					$calls[] = 'load';
					return (object) [];
				}
			);

		$command->expects( $this->once() )
			->method( 'from_config' )
			->willReturnCallback(
				function () use ( &$calls ) {
					$calls[] = 'config';
				}
			);

		$command->comments( [], [ 'config' => 'wp-scrubber.json' ] );

		$this->assertSame( [ 'load', 'comments', 'config' ], array_values( array_unique( $calls ) ) );
	}

	/**
	 * Test that the config path comes from the --config value.
	 */
	public function test_get_config_path_resolves_config_value() {
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $value ) {
				return rtrim( $value, '/' ) . '/';
			}
		);
		WP_Mock::userFunction( 'path_is_absolute' )->andReturnUsing(
			function ( $path ) {
				return 1 === preg_match( '#^([a-zA-Z]:[\\\\/]|/)#', $path );
			}
		);

		$command = new Command();
		$method  = new ReflectionMethod( $command, 'get_config_path' );
		$method->setAccessible( true );

		$this->assertSame( WP_CONTENT_DIR . '/wp-scrubber.json', $method->invoke( $command, [] ) );
		$this->assertSame( WP_CONTENT_DIR . '/rules.json', $method->invoke( $command, [ 'config' => 'rules.json' ] ) );
		$this->assertSame( WP_CONTENT_DIR . '/rules/site.json', $method->invoke( $command, [ 'config' => 'rules/site.json' ] ) );
		$this->assertSame( '/etc/scrubber/rules.json', $method->invoke( $command, [ 'config' => '/etc/scrubber/rules.json' ] ) );
		$this->assertSame( 'C:\\sites\\wp-scrubber.json', $method->invoke( $command, [ 'config' => 'C:\\sites\\wp-scrubber.json' ] ) );
		$this->assertSame( '/srv/my%20site/rules.json', $method->invoke( $command, [ 'config' => ' /srv/my%20site/rules.json ' ] ) );
	}

	/**
	 * Test that a bare --config or an empty --config value is rejected.
	 *
	 * @dataProvider invalid_config_provider
	 *
	 * @param mixed $value The --config value.
	 */
	public function test_get_config_path_rejects_invalid_config_value( $value ) {
		$logger = Mockery::mock();
		$logger->shouldReceive( 'error' )
			->once()
			->with( 'The --config option needs a file path, for example --config=wp-scrubber.json.' )
			->andThrow( new RuntimeException( 'halt' ) );
		WP_CLI::set_logger( $logger );

		$command = new Command();
		$method  = new ReflectionMethod( $command, 'get_config_path' );
		$method->setAccessible( true );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'halt' );

		$method->invoke( $command, [ 'config' => $value ] );
	}

	/**
	 * Values for a --config option without a usable path.
	 *
	 * @return array
	 */
	public function invalid_config_provider() {
		return [
			'bare flag'   => [ true ],
			'empty value' => [ '' ],
		];
	}
}
