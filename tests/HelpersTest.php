<?php
/**
 * PHPUnit tests for the TenUpWPScrubber helpers.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;

use function TenUpWPScrubber\Helpers\get_all_revision_ids_from_post_ids;
use function TenUpWPScrubber\Helpers\get_default_plan;
use function TenUpWPScrubber\Helpers\get_dummy_users;
use function TenUpWPScrubber\Helpers\scrub_comments;
use function TenUpWPScrubber\Helpers\scrub_sensitive_data;
use function TenUpWPScrubber\Helpers\scrub_users;
use function TenUpWPScrubber\Helpers\should_scrub_user;

/**
 * Class HelpersTest
 */
class HelpersTest extends TestCase {

	/**
	 * Test that scrub_users deletes the sensitive user meta from the temp table before the tables are swapped or exported.
	 *
	 * @dataProvider replace_tables_provider
	 *
	 * @param bool $replace_tables Replace user tables with temp ones.
	 */
	public function test_scrub_users_deletes_sensitive_user_meta( $replace_tables ) {
		global $wpdb;

		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->users    = 'wp_users';
		$wpdb->usermeta = 'wp_usermeta';

		$queries = [];
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $query ) use ( &$queries ) {
				$queries[] = $query;
			}
		);
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'SELECT' );
		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' );

		$progress = Mockery::mock();
		$progress->shouldReceive( 'tick' );
		$progress->shouldReceive( 'finish' );
		WP_Mock::userFunction( 'WP_CLI\\Utils\\make_progress_bar' )->andReturn( $progress );

		scrub_users( [], [], null, $replace_tables );

		$delete = array_search( "DELETE FROM wp_usermeta_temp WHERE meta_key IN ('_application_passwords','community-events-location','_new_email')", $queries, true );
		$rename = array_search( 'RENAME TABLE wp_usermeta_temp TO wp_usermeta', $queries, true );

		$this->assertIsInt( $delete );
		$this->assertSame( $replace_tables, false !== $rename );
		if ( $replace_tables ) {
			$this->assertLessThan( $rename, $delete );
		}
		$this->assertEmpty( preg_grep( '/^DELETE FROM wp_usermeta /', $queries ) );
	}

	/**
	 * Values for the replace_tables argument of scrub_users.
	 *
	 * @return array
	 */
	public function replace_tables_provider() {
		return [
			'command'   => [ true ],
			'snapshots' => [ false ],
		];
	}

	/**
	 * Test that the pending admin email changes are removed and the admin email is replaced without firing option hooks.
	 */
	public function test_scrub_sensitive_data() {
		global $wpdb;

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'update_option' )->never();
		WP_Mock::userFunction( 'delete_option' )->never();
		WP_Mock::userFunction( 'update_site_option' )->never();
		WP_Mock::userFunction( 'delete_site_option' )->never();
		$wpdb->shouldReceive( 'update' )->once()->with( 'wp_options', [ 'option_value' => 'admin@example.com' ], [ 'option_name' => 'admin_email' ] );
		$wpdb->shouldReceive( 'query' )->once()->with( "DELETE FROM wp_options WHERE option_name IN ('new_admin_email','adminhash')" );
		$wpdb->shouldNotReceive( 'delete' );

		scrub_sensitive_data();

		$this->assertConditionsMet();
	}

	/**
	 * Test that multisite scrubs the network admin email, the signup tables and every site's options.
	 */
	public function test_scrub_sensitive_data_on_multisite() {
		global $wpdb;

		$wpdb                   = Mockery::mock( 'wpdb' );
		$wpdb->options          = 'wp_options';
		$wpdb->sitemeta         = 'wp_sitemeta';
		$wpdb->registration_log = 'wp_registration_log';
		$wpdb->signups          = 'wp_signups';
		$wpdb->blogs            = 'wp_blogs';

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'update_option' )->never();
		WP_Mock::userFunction( 'delete_option' )->never();
		WP_Mock::userFunction( 'update_site_option' )->never();
		WP_Mock::userFunction( 'delete_site_option' )->never();
		$wpdb->shouldReceive( 'update' )->once()->with( 'wp_sitemeta', [ 'meta_value' => 'admin@example.com' ], [ 'meta_key' => 'admin_email' ] );
		$wpdb->shouldReceive( 'query' )->once()->with( "DELETE FROM wp_sitemeta WHERE meta_key IN ('network_admin_hash','new_admin_email')" );
		$wpdb->shouldReceive( 'query' )->once()->with( 'TRUNCATE TABLE wp_registration_log' );
		$wpdb->shouldReceive( 'query' )->once()->with( 'TRUNCATE TABLE wp_signups' );
		$wpdb->shouldReceive( 'get_col' )->once()->with( 'SELECT blog_id FROM wp_blogs' )->andReturn( [ '1', '2' ] );
		WP_Mock::userFunction( 'switch_to_blog' )->once()->with( '1' );
		WP_Mock::userFunction( 'switch_to_blog' )->once()->with( '2' );
		WP_Mock::userFunction( 'restore_current_blog' )->twice();
		$wpdb->shouldReceive( 'update' )->twice()->with( 'wp_options', [ 'option_value' => 'admin@example.com' ], [ 'option_name' => 'admin_email' ] );
		$wpdb->shouldReceive( 'query' )->twice()->with( "DELETE FROM wp_options WHERE option_name IN ('new_admin_email','adminhash')" );

		scrub_sensitive_data();

		$this->assertConditionsMet();
	}

	/**
	 * Mock $wpdb for the dry run plan and count the rows each query asks for.
	 *
	 * @param array $counts Row count by query.
	 * @param array $errors Queries that fail.
	 * @return void
	 */
	private function mock_plan_wpdb( $counts, $errors = [] ) {
		global $wpdb;

		$wpdb                   = Mockery::mock( 'wpdb' );
		$wpdb->users            = 'wp_users';
		$wpdb->usermeta         = 'wp_usermeta';
		$wpdb->options          = 'wp_options';
		$wpdb->comments         = 'wp_comments';
		$wpdb->commentmeta      = 'wp_commentmeta';
		$wpdb->sitemeta         = 'wp_sitemeta';
		$wpdb->registration_log = 'wp_registration_log';
		$wpdb->signups          = 'wp_signups';
		$wpdb->blogs            = 'wp_blogs';

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $query, ...$args ) {
				return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ) use ( $counts, $errors, $wpdb ) {
				$wpdb->last_error = in_array( $query, $errors, true ) ? "Table doesn't exist" : '';

				return $wpdb->last_error ? null : $counts[ $query ] ?? '0';
			}
		);
		$wpdb->shouldNotReceive( 'query', 'update', 'delete', 'insert' );
	}

	/**
	 * Test that the user plan reads users in batches of 1,000 and lists every column and meta key the user scrub changes.
	 */
	public function test_get_default_plan_users() {
		global $wpdb;

		$this->mock_plan_wpdb(
			[
				"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'description'" => '4',
				"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'first_name'" => '1001',
				"SELECT COUNT(*) FROM wp_options WHERE option_name = 'admin_email'" => '1',
			]
		);

		$batch = [];
		for ( $i = 1; $i <= 1000; $i++ ) {
			$batch[] = [
				'ID'         => $i,
				'user_login' => "user{$i}",
				'user_email' => "user{$i}@example.org",
			];
		}

		$wpdb->shouldReceive( 'get_results' )
			->times( 3 )
			->andReturn(
				$batch,
				[
					[
						'ID'         => 1001,
						'user_login' => 'staff',
						'user_email' => 'staff@10up.com',
					],
				],
				[]
			);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$plan = get_default_plan( [ 'users' ], [ '10up.com' ] );

		$wpdb->shouldHaveReceived( 'get_results' )->with( 'SELECT ID, user_login, user_email FROM wp_users WHERE ID > 0 ORDER BY ID LIMIT 1000', 'ARRAY_A' );
		$wpdb->shouldHaveReceived( 'get_results' )->with( 'SELECT ID, user_login, user_email FROM wp_users WHERE ID > 1000 ORDER BY ID LIMIT 1000', 'ARRAY_A' );
		$wpdb->shouldHaveReceived( 'get_results' )->with( 'SELECT ID, user_login, user_email FROM wp_users WHERE ID > 1001 ORDER BY ID LIMIT 1000', 'ARRAY_A' );

		$this->assertSame(
			[
				[ 'wp_users', 'user_pass', 'replace', 1000 ],
				[ 'wp_users', 'user_email', 'replace', 1000 ],
				[ 'wp_users', 'user_url', 'replace', 1000 ],
				[ 'wp_users', 'user_activation_key', 'replace', 1000 ],
				[ 'wp_users', 'user_login', 'replace', 1000 ],
				[ 'wp_users', 'user_nicename', 'replace', 1000 ],
				[ 'wp_users', 'display_name', 'replace', 1000 ],
				[ 'wp_usermeta', 'description', 'clear', 4 ],
				[ 'wp_usermeta', 'session_tokens', 'clear', 0 ],
				[ 'wp_usermeta', '_application_passwords', 'delete', 0 ],
				[ 'wp_usermeta', 'community-events-location', 'delete', 0 ],
				[ 'wp_usermeta', '_new_email', 'delete', 0 ],
				[ 'wp_usermeta', 'first_name', 'replace', 1001 ],
				[ 'wp_usermeta', 'last_name', 'replace', 0 ],
				[ 'wp_usermeta', 'nickname', 'replace', 0 ],
				[ 'wp_options', 'admin_email', 'replace', 1 ],
				[ 'wp_options', 'new_admin_email', 'delete', 0 ],
				[ 'wp_options', 'adminhash', 'delete', 0 ],
			],
			array_map( 'array_values', $plan )
		);
	}

	/**
	 * Test that the multisite plan lists the network rows and every site's options.
	 */
	public function test_get_default_plan_users_on_multisite() {
		global $wpdb;

		$this->mock_plan_wpdb( [ 'SELECT COUNT(*) FROM wp_signups' => '3' ] );

		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );
		$wpdb->shouldReceive( 'get_col' )->once()->with( 'SELECT blog_id FROM wp_blogs' )->andReturn( [ '1', '2' ] );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'switch_to_blog' )->twice();
		WP_Mock::userFunction( 'restore_current_blog' )->twice();

		$plan = array_slice( array_map( 'array_values', get_default_plan( [ 'users' ] ) ), 15 );

		$this->assertSame(
			[
				[ 'wp_sitemeta', 'admin_email', 'replace', 0 ],
				[ 'wp_sitemeta', 'network_admin_hash', 'delete', 0 ],
				[ 'wp_sitemeta', 'new_admin_email', 'delete', 0 ],
				[ 'wp_registration_log', '*', 'truncate', 0 ],
				[ 'wp_signups', '*', 'truncate', 3 ],
				[ 'wp_options', 'admin_email', 'replace', 0 ],
				[ 'wp_options', 'new_admin_email', 'delete', 0 ],
				[ 'wp_options', 'adminhash', 'delete', 0 ],
				[ 'wp_options', 'admin_email', 'replace', 0 ],
				[ 'wp_options', 'new_admin_email', 'delete', 0 ],
				[ 'wp_options', 'adminhash', 'delete', 0 ],
			],
			$plan
		);
		$this->assertConditionsMet();
	}

	/**
	 * Test that verify counts only users, meta and options that still hold unscrubbed data, and keeps allowed users.
	 */
	public function test_get_default_plan_verify() {
		global $wpdb;

		$dummy = get_dummy_users();

		$this->mock_plan_wpdb(
			[
				"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'description' AND meta_value <> ''" => '2',
				"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = '_new_email'" => '1',
				"SELECT COUNT(*) FROM wp_options WHERE option_name = 'admin_email' AND option_value <> 'admin@example.com'" => '1',
			]
		);

		$users = [
			[
				'ID'         => '1',
				'user_login' => $dummy[1]['username'],
				'user_email' => $dummy[1]['email'],
			],
			[
				'ID'         => '2',
				'user_login' => 'jane',
				'user_email' => 'jane@gmail.com',
			],
			[
				'ID'         => '3',
				'user_login' => 'staff',
				'user_email' => 'staff@10up.com',
			],
		];

		$meta = [
			'first_name' => [
				[
					'umeta_id'   => '1',
					'user_id'    => '1',
					'meta_value' => $dummy[1]['first_name'],
				],
				[
					'umeta_id'   => '2',
					'user_id'    => '2',
					'meta_value' => 'Jane',
				],
			],
			'nickname'   => [
				[
					'umeta_id'   => '3',
					'user_id'    => '1002',
					'meta_value' => $dummy[2]['first_name'],
				],
			],
		];

		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) use ( $users, $meta ) {
				if ( preg_match( "/meta_key = '(\\w+)'/", $query, $match ) ) {
					return str_contains( $query, 'umeta_id > 0 ' ) ? $meta[ $match[1] ] ?? [] : [];
				}

				return str_contains( $query, 'ID > 0 ' ) ? $users : [];
			}
		);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$this->assertSame(
			[
				[ 'wp_users', 'user_email', 'replace', 1 ],
				[ 'wp_usermeta', 'description', 'clear', 2 ],
				[ 'wp_usermeta', 'session_tokens', 'clear', 0 ],
				[ 'wp_usermeta', '_application_passwords', 'delete', 0 ],
				[ 'wp_usermeta', 'community-events-location', 'delete', 0 ],
				[ 'wp_usermeta', '_new_email', 'delete', 1 ],
				[ 'wp_usermeta', 'first_name', 'replace', 1 ],
				[ 'wp_usermeta', 'last_name', 'replace', 0 ],
				[ 'wp_usermeta', 'nickname', 'replace', 0 ],
				[ 'wp_options', 'admin_email', 'replace', 1 ],
				[ 'wp_options', 'new_admin_email', 'delete', 0 ],
				[ 'wp_options', 'adminhash', 'delete', 0 ],
			],
			array_map( 'array_values', get_default_plan( [ 'users' ], [ '10up.com' ], [], true ) )
		);
	}

	/**
	 * Test that verify leaves out the users columns and user meta keys that config user_data rules also write.
	 */
	public function test_get_default_plan_verify_skips_config_user_data() {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) {
				if ( str_contains( $query, "meta_key = 'first_name'" ) || str_contains( $query, "meta_key = 'nickname'" ) ) {
					$this->fail( 'A meta key the config writes must not be checked.' );
				}

				return str_contains( $query, 'ID > 0 ' ) ? [
					[
						'ID'         => '2',
						'user_login' => 'jane',
						'user_email' => 'jane@gmail.com',
					],
				] : [];
			}
		);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$user_data = json_decode( '{"fields":[{"name":"user_email","action":"faker","faker_type":"email"},{"name":"display_name","action":"faker","faker_type":"name"}],"meta_fields":[{"name":"first_name","action":"replace","value":"Jane"},{"name":"nickname","action":"remove"},{"name":"description","action":"replace","value":"x"}]}' );

		$this->assertSame(
			[
				[ 'wp_users', 'user_email', 'replace', 'not checked' ],
				[ 'wp_usermeta', 'session_tokens', 'clear', 0 ],
				[ 'wp_usermeta', '_application_passwords', 'delete', 0 ],
				[ 'wp_usermeta', 'community-events-location', 'delete', 0 ],
				[ 'wp_usermeta', '_new_email', 'delete', 0 ],
				[ 'wp_usermeta', 'last_name', 'replace', 0 ],
				[ 'wp_options', 'admin_email', 'replace', 0 ],
				[ 'wp_options', 'new_admin_email', 'delete', 0 ],
				[ 'wp_options', 'adminhash', 'delete', 0 ],
			],
			array_map( 'array_values', get_default_plan( [ 'users' ], [], [], true, $user_data ) )
		);
	}

	/**
	 * Test that verify leaves out the default option checks that config options rules also write.
	 */
	public function test_get_default_plan_verify_skips_config_options() {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$plan = get_default_plan( [ 'users' ], [], [], true, null, [ 'admin_email', 'adminhash' ] );
		$rows = array_map( 'array_values', array_slice( $plan, -1 ) );

		$this->assertSame( [ [ 'wp_options', 'new_admin_email', 'delete', 0 ] ], $rows );
	}

	/**
	 * Test that verify keeps the network admin_email row when a config options rule names admin_email.
	 */
	public function test_get_default_plan_verify_skip_options_keeps_network_meta() {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$wpdb->shouldReceive( 'get_results' )->andReturn( [] );
		$wpdb->shouldReceive( 'get_col' )->once()->with( 'SELECT blog_id FROM wp_blogs' )->andReturn( [ '1' ] );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'switch_to_blog' )->once();
		WP_Mock::userFunction( 'restore_current_blog' )->once();

		$plan = array_map( 'array_values', get_default_plan( [ 'users' ], [], [], true, null, [ 'admin_email' ] ) );

		$this->assertContains( [ 'wp_sitemeta', 'admin_email', 'replace', 0 ], $plan );
		$this->assertNotContains( [ 'wp_options', 'admin_email', 'replace', 0 ], $plan );
		$this->assertContains( [ 'wp_options', 'new_admin_email', 'delete', 0 ], $plan );
	}

	/**
	 * Get the users columns a config overrides and the users row verify reports.
	 *
	 * @return array
	 */
	public function users_check_provider() {
		return [
			'no override'    => [ [], [ 'wp_users', 'user_email', 'replace', 2 ] ],
			'other column'   => [ [ 'display_name' ], [ 'wp_users', 'user_email', 'replace', 2 ] ],
			'email override' => [ [ 'user_email' ], [ 'wp_users', 'user_email', 'replace', 'not checked' ] ],
		];
	}

	/**
	 * Test that verify checks user_email and keeps allowed users, unless the config overrides user_email.
	 *
	 * @dataProvider users_check_provider
	 *
	 * @param array $fields   Users columns the config overrides.
	 * @param array $expected Users row verify reports.
	 */
	public function test_get_default_plan_verify_users_check_with_config( $fields, $expected ) {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$users = [
			[
				'ID'         => '2',
				'user_login' => 'jane',
				'user_email' => 'jane@gmail.com',
			],
			[
				'ID'         => '3',
				'user_login' => 'jreal',
				'user_email' => 'jane.real@gmail.com',
			],
			[
				'ID'         => '4',
				'user_login' => 'staff',
				'user_email' => 'staff@10up.com',
			],
		];

		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) use ( $users ) {
				return str_contains( $query, 'ID > 0 ' ) ? $users : [];
			}
		);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$user_data = (object) [
			'fields' => array_map(
				fn( $name ) => (object) [
					'name'       => $name,
					'action'     => 'faker',
					'faker_type' => 'word',
				],
				$fields
			),
		];

		$this->assertSame( $expected, array_values( get_default_plan( [ 'users' ], [ '10up.com' ], [], true, $user_data )[0] ) );
	}

	/**
	 * Test that verify checks replaced user meta only for users that exist.
	 */
	public function test_get_default_plan_verify_skips_orphan_user_meta() {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) {
				if ( str_contains( $query, "meta_key = 'first_name' AND user_id IN (SELECT ID FROM wp_users) AND umeta_id > 0 " ) ) {
					return [];
				}

				if ( str_contains( $query, "meta_key = 'first_name'" ) && ! str_contains( $query, 'user_id IN (SELECT ID FROM wp_users)' ) ) {
					return [
						[
							'umeta_id'   => '9',
							'user_id'    => '987654',
							'meta_value' => 'Orphan',
						],
					];
				}

				return [];
			}
		);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$this->assertContains( [ 'wp_usermeta', 'first_name', 'replace', 0 ], array_map( 'array_values', get_default_plan( [ 'users' ], [], [], true ) ) );
	}

	/**
	 * Test that verify reads the replaced user meta 1,000 rows at a time, paged by umeta_id.
	 */
	public function test_get_default_plan_verify_reads_user_meta_in_batches() {
		global $wpdb;

		$this->mock_plan_wpdb( [] );

		$dummy = get_dummy_users();
		$batch = [];
		for ( $i = 1; $i <= 1000; $i++ ) {
			$batch[] = [
				'umeta_id'   => (string) $i,
				'user_id'    => (string) $i,
				'meta_value' => 1 === $i ? 'Jane' : $dummy[ $i % 1000 ]['last_name'],
			];
		}

		$queries = [];

		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $query ) use ( $batch, &$queries ) {
				if ( ! str_contains( $query, "meta_key = 'last_name'" ) ) {
					return [];
				}

				$queries[] = $query;

				if ( str_contains( $query, 'umeta_id > 0 ' ) ) {
					return $batch;
				}

				return str_contains( $query, 'umeta_id > 1000 ' ) ? [
					[
						'umeta_id'   => '1500',
						'user_id'    => '5',
						'meta_value' => 'Smith',
					],
				] : [];
			}
		);

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$plan = array_map( 'array_values', get_default_plan( [ 'users' ], [], [], true ) );

		$this->assertSame(
			[
				"SELECT umeta_id, user_id, meta_value FROM wp_usermeta WHERE meta_key = 'last_name' AND user_id IN (SELECT ID FROM wp_users) AND umeta_id > 0 ORDER BY umeta_id LIMIT 1000",
				"SELECT umeta_id, user_id, meta_value FROM wp_usermeta WHERE meta_key = 'last_name' AND user_id IN (SELECT ID FROM wp_users) AND umeta_id > 1000 ORDER BY umeta_id LIMIT 1000",
				"SELECT umeta_id, user_id, meta_value FROM wp_usermeta WHERE meta_key = 'last_name' AND user_id IN (SELECT ID FROM wp_users) AND umeta_id > 1500 ORDER BY umeta_id LIMIT 1000",
			],
			$queries
		);
		$this->assertContains( [ 'wp_usermeta', 'last_name', 'replace', 2 ], $plan );
	}

	/**
	 * Test that a failed count query is reported as an error, not as 0.
	 */
	public function test_get_default_plan_reports_failed_count_as_error() {
		$this->mock_plan_wpdb( [ 'SELECT COUNT(*) FROM wp_comments' => '2' ], [ 'SELECT COUNT(*) FROM wp_commentmeta' ] );

		$this->assertSame(
			[
				[ 'wp_comments', '*', 'truncate', 2 ],
				[ 'wp_commentmeta', '*', 'truncate', 'error' ],
			],
			array_map( 'array_values', get_default_plan( [ 'comments' ], [], [], true ) )
		);
	}

	/**
	 * Test that the comments plan lists the comment tables.
	 */
	public function test_get_default_plan_comments() {
		$this->mock_plan_wpdb(
			[
				'SELECT COUNT(*) FROM wp_comments'    => '3',
				'SELECT COUNT(*) FROM wp_commentmeta' => '8',
			]
		);

		$this->assertSame(
			[
				[ 'wp_comments', '*', 'truncate', 3 ],
				[ 'wp_commentmeta', '*', 'truncate', 8 ],
			],
			array_map( 'array_values', get_default_plan( [ 'comments' ] ) )
		);
	}

	/**
	 * Test that scrub_comments copies, truncates and swaps both comment tables.
	 */
	public function test_scrub_comments() {
		global $wpdb;

		$wpdb              = Mockery::mock( 'wpdb' );
		$wpdb->comments    = 'wp_comments';
		$wpdb->commentmeta = 'wp_commentmeta';

		$queries = [];
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $query ) use ( &$queries ) {
				$queries[] = $query;
			}
		);

		scrub_comments();

		$this->assertSame(
			[
				'DROP TABLE IF EXISTS wp_comments_temp',
				'DROP TABLE IF EXISTS wp_commentmeta_temp',
				'CREATE TABLE wp_comments_temp LIKE wp_comments',
				'INSERT INTO wp_comments_temp SELECT * FROM wp_comments',
				'CREATE TABLE wp_commentmeta_temp LIKE wp_commentmeta',
				'INSERT INTO wp_commentmeta_temp SELECT * FROM wp_commentmeta',
				'TRUNCATE TABLE wp_comments_temp',
				'TRUNCATE TABLE wp_commentmeta_temp',
				'DROP TABLE wp_comments',
				'DROP TABLE wp_commentmeta',
				'RENAME TABLE wp_comments_temp TO wp_comments',
				'RENAME TABLE wp_commentmeta_temp TO wp_commentmeta',
			],
			$queries
		);
	}

	/**
	 * Test that scrub_user writes the user columns and scrub_users replaces the user meta keys.
	 */
	public function test_scrub_users_writes_columns_and_meta() {
		global $wpdb;

		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->users    = 'wp_users';
		$wpdb->usermeta = 'wp_usermeta';

		$wpdb->shouldReceive( 'query' );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '1' );
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'prepared' );
		$wpdb->shouldReceive( 'get_results' )->andReturn(
			[
				[
					'ID'         => 1,
					'user_login' => 'one',
					'user_email' => 'one@example.org',
				],
			],
			[]
		);
		$wpdb->shouldReceive( 'update' )->once()->with(
			'wp_users_temp',
			[
				'user_pass'           => 'hash',
				'user_email'          => 'gcumpton1@example.com',
				'user_url'            => '',
				'user_activation_key' => '',
				'user_login'          => 'gcumpton1',
				'user_nicename'       => 'gcumpton1',
				'display_name'        => 'Grata Cumpton',
			],
			[ 'ID' => 1 ]
		)->andReturn( 1 );

		WP_Mock::onFilter( 'wp_scrubber_scrubbed_password' )->with( false )->reply( 'hash' );

		$progress = Mockery::mock();
		$progress->shouldReceive( 'tick', 'finish' );
		WP_Mock::userFunction( 'WP_CLI\\Utils\\make_progress_bar' )->andReturn( $progress );

		scrub_users( [], [], null, false );

		$sql = 'UPDATE %i SET meta_value=%s WHERE meta_key=%s AND user_id=%d';
		$wpdb->shouldHaveReceived( 'prepare' )->with( $sql, 'wp_usermeta_temp', 'Grata', 'first_name', 1 );
		$wpdb->shouldHaveReceived( 'prepare' )->with( $sql, 'wp_usermeta_temp', 'Cumpton', 'last_name', 1 );
		$wpdb->shouldHaveReceived( 'prepare' )->with( $sql, 'wp_usermeta_temp', 'Grata', 'nickname', 1 );
		$this->assertConditionsMet();
	}

	/**
	 * Test that revision IDs are read from the current site's posts table.
	 */
	public function test_get_all_revision_ids_from_post_ids() {
		global $wpdb;

		$wpdb        = Mockery::mock( 'wpdb' );
		$wpdb->posts = 'wp_2_posts';
		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( Mockery::pattern( "/^SELECT ID\\s+FROM wp_2_posts\\s+WHERE post_type = 'revision'\\s+AND post_parent IN \\(1,2\\);$/" ) )
			->andReturn( [ '3' ] );

		$this->assertSame( [ 3 ], get_all_revision_ids_from_post_ids( [ 1, 2 ] ) );
	}

	/**
	 * Test that no query runs when there are no post IDs.
	 */
	public function test_get_all_revision_ids_from_post_ids_empty() {
		global $wpdb;

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->shouldNotReceive( 'get_col' );

		$this->assertSame( [], get_all_revision_ids_from_post_ids( [] ) );
	}

	/**
	 * Test that allowed domains and emails are matched exactly and case-insensitively.
	 *
	 * @dataProvider should_scrub_user_provider
	 *
	 * @param string   $email           User email.
	 * @param string[] $allowed_domains Allowed domains.
	 * @param string[] $allowed_emails  Allowed emails.
	 * @param bool     $expected        Whether the user is scrubbed.
	 */
	public function test_should_scrub_user( $email, $allowed_domains, $allowed_emails, $expected ) {
		$user = [
			'user_login' => 'user',
			'user_email' => $email,
		];

		$this->assertSame( $expected, should_scrub_user( $user, $allowed_domains, $allowed_emails ) );
	}

	/**
	 * Data provider for test_should_scrub_user.
	 *
	 * @return array<string, array{string, string[], string[], bool}>
	 */
	public function should_scrub_user_provider() {
		return [
			'trailing comma entries are ignored' => [ 'someone@example.com', [ '10up.com', '' ], [ '' ], true ],
			'spaces are trimmed'                 => [ 'dev@10up.com', [ ' 10up.com ' ], [], false ],
			'spaces are trimmed for emails'      => [ 'dev@example.com', [], [ ' dev@example.com ' ], false ],
			'uppercase email is kept'            => [ 'UPPER@10UP.COM', [ '10up.com' ], [], false ],
			'uppercase allowed email is kept'    => [ 'dev@example.com', [], [ 'DEV@Example.com' ], false ],
			'lookalike domain is scrubbed'       => [ 'spoof@10up.com.attacker.net', [ '10up.com' ], [], true ],
			'subdomain is scrubbed'              => [ 'x@mail.fueled.com', [ 'fueled.com' ], [], true ],
			'at prefixed domain is kept'         => [ 'dev@fueled.com', [ '@fueled.com' ], [], false ],
			'email must match exactly'           => [ 'xdev@example.com', [], [ 'dev@example.com' ], true ],
		];
	}
}
