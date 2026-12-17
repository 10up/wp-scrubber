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
	 * Replace a WP_CLI static method for the current test.
	 *
	 * @param string   $method   Method name.
	 * @param callable $callback Replacement.
	 */
	protected function redefine_cli( $method, $callback ) {
		\Patchwork\redefine( 'WP_CLI::' . $method, $callback );
	}

	/**
	 * Restore redefined methods.
	 */
	public function tearDown(): void {
		\Patchwork\restoreAll();
		parent::tearDown();
	}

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
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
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

					return [];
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

	/**
	 * Test that a dry run reports a table missing on every site as an error row.
	 */
	public function test_from_config_dry_run_reports_table_missing_on_every_site() {
		global $wpdb;

		$wpdb        = Mockery::mock( 'WPDB' );
		$wpdb->blogs = 'wp_blogs';
		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( [ '1', '2' ] );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'switch_to_blog' );
		WP_Mock::userFunction( 'restore_current_blog' );

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'scrub_config', 'get_missing_tables' ] )
			->getMock();
		$command->method( 'get_missing_tables' )->willReturn( [ 'wp_leads' ] );
		$command->method( 'scrub_config' )->willReturn( [] );

		$method = new ReflectionMethod( $command, 'from_config' );
		$method->setAccessible( true );

		$this->assertSame(
			[
				[
					'table'  => 'wp_leads',
					'name'   => '*',
					'action' => 'missing',
					'rows'   => 'error',
				],
			],
			$method->invoke( $command, (object) [], [ 'dry-run' => true ] )
		);
	}

	/**
	 * Test that a scrub stops before the default scrub and the before_scrub hook when a table is missing on every site.
	 */
	public function test_scrub_stops_before_writing_when_table_missing_on_every_site() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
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
		WP_Mock::userFunction( 'wp_cache_flush' )->never();
		WP_Mock::expectActionNotAdded( 'wp_scrubber_before_scrub', 'anything' );

		global $wpdb;

		$wpdb = Mockery::mock( 'WPDB' );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' );
		$wpdb->shouldReceive( 'get_col' )->andReturn( [] );
		$wpdb->shouldNotReceive( 'query', 'update', 'delete' );
		$wpdb->dbname      = 'test';
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';

		$this->redefine_cli(
			'error',
			function ( $message ) {
				throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'load_config', 'from_config' ] )
			->getMock();
		$command->method( 'load_config' )->willReturn( (object) [ 'truncate_tables' => [ 'wp_leads' ] ] );
		$command->expects( $this->never() )->method( 'from_config' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp_leads' );

		$command->comments( [], [ 'config' => 'wp-scrubber.json' ] );
	}

	/**
	 * Mock a network where each site has the given tables.
	 *
	 * @param array $tables Tables that exist, keyed by site ID.
	 * @return void
	 */
	private function mock_network_tables( array $tables ) {
		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'get_col' )->with( 'SHOW TABLES' )->once()->andReturn( array_merge( ...array_values( $tables ) ) );
		$wpdb->shouldReceive( 'get_blog_prefix' )->andReturnUsing(
			function ( $blog_id ) {
				return 1 === $blog_id ? 'wp_' : "wp_{$blog_id}_";
			}
		);
	}

	/**
	 * Test that a table missing on one site only is not reported.
	 */
	public function test_get_missing_tables_ignores_table_missing_on_one_site() {
		$this->mock_network_tables(
			[
				1 => [ 'wp_leads' ],
				2 => [],
			]
		);

		$command = new Command();
		$method  = $this->getInaccessibleMethod( $command, 'get_missing_tables' );

		$this->assertSame( [], $method->invoke( $command, (object) [ 'truncate_tables' => [ 'wp_leads' ] ], [ '1', '2' ] ) );
	}

	/**
	 * Test that a table missing on every site is reported.
	 */
	public function test_get_missing_tables_reports_table_missing_on_every_site() {
		$this->mock_network_tables(
			[
				1 => [ 'wp_logs' ],
				2 => [ 'wp_2_logs' ],
			]
		);

		$command = new Command();
		$method  = $this->getInaccessibleMethod( $command, 'get_missing_tables' );
		$config  = (object) [ 'truncate_tables' => [ 'wp_leads', 'wp_logs' ] ];

		$this->assertSame( [ 'wp_leads' ], $method->invoke( $command, $config, [ '1', '2' ] ) );
	}

	/**
	 * Test that table names are matched case-insensitively.
	 */
	public function test_get_missing_tables_matches_case_insensitively() {
		$this->mock_network_tables( [ 1 => [ 'wp_leads' ] ] );

		$command = new Command();
		$method  = $this->getInaccessibleMethod( $command, 'get_missing_tables' );

		$this->assertSame( [], $method->invoke( $command, (object) [ 'truncate_tables' => [ 'wp_Leads' ] ], [ '1' ] ) );
	}

	/**
	 * Mock $wpdb for verify: no users or user meta, and the given count for every COUNT query.
	 *
	 * @param string $comments Rows left in the comments table.
	 * @param string $failed   Query that fails.
	 * @param array  $users    Users in the users table.
	 * @return void
	 */
	private function mock_verify( $comments, $failed = '', $users = [] ) {
		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->users       = 'wp_users';
		$wpdb->usermeta    = 'wp_usermeta';
		$wpdb->options     = 'wp_options';
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $query, ...$args ) {
				return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) use ( $users ) {
				return str_contains( $query, 'ID > 0 ' ) ? $users : [];
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ) use ( $comments, $failed, $wpdb ) {
				$wpdb->last_error = $failed === $query ? "Table doesn't exist" : '';

				return 'SELECT COUNT(*) FROM wp_comments' === $query ? $comments : '0';
			}
		);
		$wpdb->shouldNotReceive( 'query', 'update', 'delete', 'insert', 'replace' );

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
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'wp_get_environment_type' )->never();
		WP_Mock::userFunction( 'wp_cache_flush' )->never();
	}

	/**
	 * Get a command that records the report instead of printing it.
	 *
	 * @param array $reported Set to the report rows and format.
	 * @return Command
	 */
	private function verify_command( &$reported ) {
		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'report' ] )
			->getMock();

		$command->expects( $this->once() )
			->method( 'report' )
			->willReturnCallback(
				function ( $plan, $format ) use ( &$reported ) {
					$reported = [ $plan, $format ];
				}
			);

		return $command;
	}

	/**
	 * Test that verify succeeds when no rule has rows left, and writes nothing.
	 */
	public function test_verify_passes_and_writes_nothing() {
		$this->mock_verify( '0' );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'success' )->once()->with( 'No unscrubbed data found.' );
		$logger->shouldNotReceive( 'error' );
		WP_CLI::set_logger( $logger );

		$reported = null;
		$this->verify_command( $reported )->verify( [], [ 'ignore-config' => true ] );

		$this->assertSame( 'table', $reported[1] );
		$this->assertSame( [ 0 ], array_values( array_unique( array_column( $reported[0], 'rows' ) ) ) );
		$this->assertContains(
			[
				'table'  => 'wp_comments',
				'name'   => '*',
				'action' => 'truncate',
				'rows'   => 0,
			],
			$reported[0]
		);
		$this->assertConditionsMet();
	}

	/**
	 * Test that verify exits with an error when a rule has rows left.
	 */
	public function test_verify_fails_when_rows_are_left() {
		$this->mock_verify( '3' );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'error' )
			->once()
			->with( '3 rows still hold unscrubbed data.' )
			->andThrow( new RuntimeException( 'halt' ) );
		$logger->shouldNotReceive( 'success' );
		WP_CLI::set_logger( $logger );

		$reported = null;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'halt' );

		$this->verify_command( $reported )->verify( [], [ 'ignore-config' => true ] );
	}

	/**
	 * Test that verify exits with an error naming the table when a count query fails.
	 */
	public function test_verify_fails_when_a_count_fails() {
		$this->mock_verify( '0', 'SELECT COUNT(*) FROM wp_commentmeta' );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'error' )
			->once()
			->with( 'Could not check wp_commentmeta. The table or a column in the config may not exist.' )
			->andThrow( new RuntimeException( 'halt' ) );
		$logger->shouldNotReceive( 'success' );
		WP_CLI::set_logger( $logger );

		$reported = null;

		try {
			$this->verify_command( $reported )->verify( [], [ 'ignore-config' => true ] );
			$this->fail( 'verify must fail.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'halt', $e->getMessage() );
		}

		$this->assertContains(
			[
				'table'  => 'wp_commentmeta',
				'name'   => '*',
				'action' => 'truncate',
				'rows'   => 'error',
			],
			$reported[0]
		);
	}

	/**
	 * Test that verify lists users as not checked when a config user_data rule writes the email.
	 */
	public function test_verify_skips_default_check_overwritten_by_config() {
		$this->mock_verify(
			'0',
			'',
			[
				[
					'ID'         => '2',
					'user_login' => 'jane',
					'user_email' => 'random@example.org',
				],
			]
		);

		$logger = Mockery::mock();
		$logger->shouldReceive( 'success' )->once()->with( 'No unscrubbed data found.' );
		$logger->shouldNotReceive( 'error' );
		WP_CLI::set_logger( $logger );

		$config = json_decode( '{"user_data":{"fields":[{"name":"user_email","action":"faker","faker_type":"email"}]}}' );

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'load_config', 'scrub_config', 'report' ] )
			->getMock();

		$command->expects( $this->once() )->method( 'load_config' )->willReturn( $config );
		$command->expects( $this->once() )->method( 'scrub_config' )->willReturn( [] );

		$command->verify( [], [ 'config' => 'wp-scrubber.json' ] );
	}

	/**
	 * Test that verify prints the report as JSON and keeps stdout valid JSON on success.
	 */
	public function test_verify_json_format() {
		$this->mock_verify( '0' );

		$logger = Mockery::mock();
		$logger->shouldNotReceive( 'success', 'error' );
		WP_CLI::set_logger( $logger );

		$reported = null;
		$this->verify_command( $reported )->verify(
			[],
			[
				'ignore-config' => true,
				'format'        => 'json',
			]
		);

		$this->assertSame( 'json', $reported[1] );
		$this->assertConditionsMet();
	}

	/**
	 * Test that verify runs the config rules in verify mode.
	 */
	public function test_verify_runs_config_in_verify_mode() {
		$this->mock_verify( '0' );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'success' )->once();
		WP_CLI::set_logger( $logger );

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'load_config', 'scrub_config', 'report' ] )
			->getMock();

		$command->expects( $this->once() )->method( 'load_config' )->willReturn( (object) [] );
		$command->expects( $this->once() )
			->method( 'scrub_config' )
			->with( (object) [], true, true, true )
			->willReturn( [] );

		$command->verify( [], [ 'config' => 'wp-scrubber.json' ] );
	}

	/**
	 * Mock the functions scrub() needs before it reaches the scrub.
	 */
	protected function mock_scrub_environment() {
		WP_CLI::set_logger( Mockery::mock()->shouldIgnoreMissing() );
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
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'get_users' )->andReturn( [] );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->andReturn( Mockery::mock( 'WP_CLI\Utils\ProgressBar' )->shouldIgnoreMissing() );

		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->dbname      = 'test';
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';
		$wpdb->users       = 'wp_users';
		$wpdb->usermeta    = 'wp_usermeta';
		$wpdb->options     = 'wp_options';
		$wpdb->sitemeta    = 'wp_sitemeta';
		$wpdb->signups     = 'wp_signups';

		$wpdb->shouldReceive( 'prepare' )->andReturn( '' );
		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );
		$wpdb->shouldReceive( 'get_var' )->andReturn( 0 );
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function () {
				++$this->writes;
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function () {
				++$this->writes;
			}
		);
	}

	/**
	 * Writes seen by the mocked database.
	 *
	 * @var int
	 */
	protected $writes = 0;

	/**
	 * Test that a dry run does not warn about administrators, and writes nothing.
	 */
	public function test_dry_run_skips_admin_warning() {
		$this->mock_scrub_environment();
		$this->writes = 0;

		$calls = [];
		$this->redefine_cli(
			'warning',
			function () use ( &$calls ) {
				$calls[] = 'warning';
			}
		);

		$command = $this->getMockBuilder( Command::class )
			->onlyMethods( [ 'report' ] )
			->getMock();
		$command->expects( $this->once() )->method( 'report' );

		$command->all( [], [ 'dry-run' => true ] );

		$this->assertSame( [], $calls );
		$this->assertSame( 0, $this->writes );
	}

	/**
	 * Test that the before scrub hook does not fire when production blocks the command.
	 */
	public function test_before_scrub_hook_does_not_fire_on_production() {
		$this->mock_scrub_environment();
		\Patchwork\redefine(
			'wp_get_environment_type',
			function () {
				return 'production';
			}
		);
		WP_Mock::expectAction(
			'wp_scrubber_before_scrub',
			[],
			[
				'allowed-domains'   => '',
				'allowed-emails'    => '',
				'ignore-size-limit' => '',
				'config'            => null,
				'ignore-config'     => null,
				'ignore-db-errors'  => false,
				'dry-run'           => false,
				'format'            => 'table',
			]
		);

		$this->redefine_cli(
			'error',
			function () {
				throw new RuntimeException( 'blocked' );
			}
		);

		try {
			( new Command() )->all( [], [] );
			$this->fail( 'Expected the production check to stop the command.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'blocked', $e->getMessage() );
		}

		$this->expectException( \Mockery\Exception\InvalidCountException::class );
		\Mockery::close();
		WP_Mock::assertActionsCalled();
	}

	/**
	 * Test that the warning lists scrubbed admins and skips allowed ones.
	 */
	public function test_admin_warning_lists_only_scrubbed_admins() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'get_users' )->andReturn(
			[
				(object) [
					'user_login' => 'bob',
					'user_email' => 'bob@client.com',
				],
				(object) [
					'user_login' => 'dev',
					'user_email' => 'dev@10up.com',
				],
				(object) [
					'user_login' => 'ann',
					'user_email' => 'ann@keep.org',
				],
			]
		);

		$messages = [];
		$this->redefine_cli(
			'warning',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$command = new Command();
		$method  = new ReflectionMethod( $command, 'warn_about_scrubbed_admins' );
		$method->setAccessible( true );
		$method->invoke( $command, [ '10up.com' ], [ 'ann@keep.org' ] );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'bob', $messages[0] );
		$this->assertStringNotContainsString( 'dev', $messages[0] );
		$this->assertStringNotContainsString( 'ann', $messages[0] );
	}

	/**
	 * Test that super admins are included on multisite.
	 */
	public function test_admin_warning_includes_super_admins() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'get_users' )->andReturn( [] );
		WP_Mock::userFunction( 'get_super_admins' )->andReturn( [ 'root' ] );
		WP_Mock::userFunction( 'get_user_by' )->andReturn(
			(object) [
				'user_login' => 'root',
				'user_email' => 'root@client.com',
			]
		);

		$messages = [];
		$this->redefine_cli(
			'warning',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$command = new Command();
		$method  = new ReflectionMethod( $command, 'warn_about_scrubbed_admins' );
		$method->setAccessible( true );
		$method->invoke( $command, [ '10up.com' ], [] );

		$this->assertStringContainsString( 'root', $messages[0] );
	}
}
