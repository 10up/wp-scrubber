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

	/**
	 * Test that a dry run reports the default plan and the config plan, and skips the scrub and its checks.
	 */
	public function test_dry_run_reports_default_and_config_plan_without_scrubbing() {
		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';

		$wpdb->shouldReceive( 'get_var' )->with( 'SELECT COUNT(*) FROM wp_comments' )->andReturn( '3' );
		$wpdb->shouldReceive( 'get_var' )->with( 'SELECT COUNT(*) FROM wp_commentmeta' )->andReturn( '8' );
		$wpdb->shouldNotReceive( 'query', 'update', 'delete', 'insert' );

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
		WP_Mock::userFunction( 'wp_get_environment_type' )->never();
		WP_Mock::userFunction( 'wp_cache_flush' )->never();

		$config_row = [
			'table'  => 'wp_logs',
			'name'   => '*',
			'action' => 'truncate',
			'rows'   => 40,
		];

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'load_config', 'from_config', 'report' ] )
			->getMock();

		$command->expects( $this->once() )->method( 'load_config' )->willReturn( (object) [] );
		$command->expects( $this->once() )
			->method( 'from_config' )
			->with( (object) [], $this->callback( fn( $assoc_args ) => true === $assoc_args['dry-run'] ) )
			->willReturn( [ $config_row ] );

		$command->expects( $this->once() )
			->method( 'report' )
			->with(
				[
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
					$config_row,
				],
				'json'
			);

		$command->comments(
			[],
			[
				'config'  => 'wp-scrubber.json',
				'dry-run' => true,
				'format'  => 'json',
			]
		);
	}

	/**
	 * Test that a dry run of the config runs the same per-site loop, returns every site's rows and prints nothing.
	 */
	public function test_from_config_dry_run_returns_plan_for_every_site() {
		global $wpdb;

		$wpdb        = Mockery::mock( 'WPDB' );
		$wpdb->blogs = 'wp_blogs';
		$wpdb->shouldReceive( 'get_col' )->once()->with( 'SELECT blog_id FROM wp_blogs' )->andReturn( [ '1', '2' ] );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'switch_to_blog' )->twice();
		WP_Mock::userFunction( 'restore_current_blog' )->twice();

		$logger = Mockery::mock();
		$logger->shouldNotReceive( 'info', 'success' );
		WP_CLI::set_logger( $logger );

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'scrub_config' ] )
			->getMock();

		$command->expects( $this->exactly( 2 ) )
			->method( 'scrub_config' )
			->with( (object) [], true, true )
			->willReturnOnConsecutiveCalls( [ [ 'wp_options' ] ], [ [ 'wp_2_options' ] ] );

		$method = new ReflectionMethod( $command, 'from_config' );
		$method->setAccessible( true );

		$this->assertSame( [ [ 'wp_options' ], [ 'wp_2_options' ] ], $method->invoke( $command, (object) [], [ 'dry-run' => true ] ) );
	}
}
