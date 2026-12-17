<?php // phpcs:ignore
/**
 * Class file for JSONScrubberTests.
 *
 * @package TenUpWPScrubber
 */

require_once __DIR__ . '/classes/TestScrubber.php';

use WP_Mock\Tools\TestCase;
use TenUpWPScrubber\JSONScrubber;

/**
 * Class JSONScrubberTests
 *
 * This class contains unit tests for the JSONScrubber class.
 */
final class JSONScrubberTest extends TestCase {

	/**
	 * Test the instance creation of JSONScrubber.
	 */
	public function test_instance() {
		$config      = new stdClass();
		$config->foo = 'bar';

		$instance    = new JSONScrubber( $config, false );
		$config_prop = $this->getInaccessibleProperty( $instance, 'config' )->getValue( $instance );
		$show_errors = $this->getInaccessibleProperty( $instance, 'show_errors' )->getValue( $instance );

		$this->assertEquals( $config->foo, $config_prop->foo );
		$this->assertFalse( $show_errors );
	}

	/**
	 * Tests case for all scrub methods with empty config.
	 */
	public function test_scrub_no_config() {
		$scrubber = new JSONScrubber( new stdClass(), false );

		$user_scrub     = $scrubber->scrub_users();
		$post_scrub     = $scrubber->scrub_post_types();
		$tax_scrub      = $scrubber->scrub_taxonomies();
		$options_scrub  = $scrubber->scrub_options();
		$custom_scrub   = $scrubber->scrub_custom_tables();
		$truncate_scrub = $scrubber->truncate_tables();

		$this->assertNull( $user_scrub );
		$this->assertNull( $post_scrub );
		$this->assertNull( $tax_scrub );
		$this->assertNull( $options_scrub );
		$this->assertNull( $custom_scrub );
		$this->assertNull( $truncate_scrub );
	}

	/**
	 * Test case for the `scrub_users` method.
	 * Tests results for main user scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_users() {
		global $wpdb;

		$_config  = [
			'user_data' => [
				'fields' => [],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb        = Mockery::mock( 'WPDB' );
		$wpdb->users = 'wp_users';

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->andReturns( [ 123, 124 ] );

		$this->assert_progress( 2 );

		$result = $scrubber->scrub_users();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_post_types` method.
	 * Tests results for main post type scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_post_types() {
		global $wpdb;

		$_config  = [
			'post_types' => [
				[
					'name'   => 'test_cpt',
					'fields' => [],
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb        = Mockery::mock( 'WPDB' );
		$wpdb->posts = 'wp_posts';

		$wpdb->shouldReceive( 'prepare' )
			->once()
			->andReturns( 'SELECT ID FROM wp_posts WHERE post_type = \'test_cpt\'' );

		$wpdb->shouldReceive( 'get_col' )
			->twice()
			->andReturns( [ 123, 124 ] );

		$this->assert_progress( 2 );
		$this->assert_progress( 2 );

		$result = $scrubber->scrub_post_types();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for deleting every post of a post type with SQL.
	 */
	public function test_scrub_post_types_delete_action() {
		$scrubber = new JSONScrubber( $this->delete_config(), true );
		$queries  = $this->mock_delete_wpdb( [ [ 123, 124 ], [ 125 ], [] ] );

		$this->assert_delete_progress( [ 2 ] );

		WP_Mock::userFunction( 'wp_delete_post' )->never();

		$this->assertNull( $scrubber->scrub_post_types() );
		$this->assertEquals(
			[
				"UPDATE wp_posts SET post_parent = 0 WHERE post_type = 'attachment' AND post_parent IN (123,124)",
				'DELETE FROM wp_commentmeta WHERE comment_id IN (SELECT comment_ID FROM wp_comments WHERE comment_post_ID IN (123,124,125))',
				'DELETE FROM wp_comments WHERE comment_post_ID IN (123,124,125)',
				'DELETE FROM wp_postmeta WHERE post_id IN (123,124,125)',
				"DELETE tr FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN (123,124,125) AND tt.taxonomy <> 'link_category'",
				'DELETE FROM wp_posts WHERE ID IN (123,124,125)',
				"UPDATE wp_term_taxonomy tt SET tt.count = (SELECT COUNT(*) FROM wp_term_relationships tr INNER JOIN wp_posts p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = tt.term_taxonomy_id AND p.post_status = 'publish' AND p.post_type IN (%s)) + (SELECT COUNT(*) FROM wp_term_relationships tr INNER JOIN wp_posts p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = tt.term_taxonomy_id AND p.post_type = 'attachment' AND ( p.post_status = 'publish' OR ( p.post_status = 'inherit' AND p.post_parent > 0 AND ( SELECT p2.post_status FROM wp_posts p2 WHERE p2.ID = p.post_parent ) = 'publish' ) )) WHERE tt.term_taxonomy_id IN (7)",
			],
			$queries->getArrayCopy()
		);
		$this->assertConditionsMet();
	}

	/**
	 * Test that the delete action works through the posts in batches of 1000.
	 */
	public function test_scrub_post_types_delete_action_batches() {
		global $wpdb;

		$scrubber = new JSONScrubber( $this->delete_config(), true );
		$first    = range( 1, 1000 );
		$queries  = $this->mock_delete_wpdb( [ $first, [], [ 1001 ], [], [] ], 1001 );

		$this->assert_delete_progress( [ 1000, 1 ] );

		WP_Mock::userFunction( 'wp_delete_post' )->never();

		$this->assertNull( $scrubber->scrub_post_types() );

		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'wp_posts', 'test_cpt', 0 )->once();
		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'wp_posts', 'test_cpt', 1000 )->once();
		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'wp_posts', 'test_cpt', 1001 )->once();

		$deletes = preg_grep( '/^DELETE FROM wp_posts /', $queries->getArrayCopy() );

		$this->assertEquals(
			[
				'DELETE FROM wp_posts WHERE ID IN (' . implode( ',', $first ) . ')',
				'DELETE FROM wp_posts WHERE ID IN (1001)',
			],
			array_values( $deletes )
		);
		$this->assertConditionsMet();
	}

	/**
	 * Test that an unregistered post type warns once and is still deleted.
	 */
	public function test_scrub_post_types_delete_action_unregistered_warns() {
		$scrubber = new JSONScrubber( $this->delete_config(), true );
		$queries  = $this->mock_delete_wpdb( [ [ 123 ], [], [] ], 1, 1, false );

		$this->assert_delete_progress( [ 1 ] );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'warning' )->with( Mockery::pattern( '/Post type test_cpt is not registered\./' ) )->once();

		WP_CLI::set_logger( $logger );

		$this->assertNull( $scrubber->scrub_post_types() );
		$this->assertContains( 'DELETE FROM wp_posts WHERE ID IN (123)', $queries->getArrayCopy() );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a registered post type does not warn.
	 */
	public function test_scrub_post_types_delete_action_registered_no_warning() {
		$scrubber = new JSONScrubber( $this->delete_config(), true );

		$this->mock_delete_wpdb( [ [ 123 ], [], [] ], 1 );
		$this->assert_delete_progress( [ 1 ] );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'warning' )->never();

		WP_CLI::set_logger( $logger );

		$this->assertNull( $scrubber->scrub_post_types() );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a failed delete query stops the run only when errors are shown.
	 *
	 * @dataProvider show_errors_provider
	 *
	 * @param bool $show_errors Whether database errors stop the run.
	 * @param bool $stops       Whether the run is expected to stop.
	 */
	public function test_scrub_post_types_delete_action_query_error( $show_errors, $stops ) {
		$scrubber = new JSONScrubber( $this->delete_config(), $show_errors );

		$this->mock_delete_wpdb( $stops ? [ [ 123 ], [] ] : [ [ 123 ], [], [] ], 1, false );

		WP_Mock::userFunction( 'wp_delete_post' )->never();

		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$progress->shouldReceive( 'tick' )->with( 1 )->times( $stops ? 0 : 1 );
		$progress->shouldReceive( 'finish' )->times( $stops ? 0 : 1 );

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->once()->andReturns( $progress );

		$logger = Mockery::mock();
		$logger->shouldReceive( 'error' )->with( Mockery::pattern( '/Unable to delete test_cpt posts\./' ) )->times( $stops ? 1 : 0 );

		$capture_exit = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		$capture_exit->setAccessible( true );
		$capture_exit->setValue( null, true );

		WP_CLI::set_logger( $logger );

		try {
			$scrubber->scrub_post_types();
			$stopped = false;
		} catch ( WP_CLI\ExitException $e ) {
			$stopped = true;
		} finally {
			$capture_exit->setValue( null, false );
		}

		$this->assertSame( $stops, $stopped );
		$this->assertConditionsMet();
	}

	/**
	 * Data provider for the `show_errors` setting.
	 *
	 * @return array
	 */
	public function show_errors_provider() {
		return [
			'errors shown'   => [ true, true ],
			'errors ignored' => [ false, false ],
		];
	}

	/**
	 * Config with one post type to delete.
	 *
	 * @return object
	 */
	private function delete_config() {
		return json_decode(
			json_encode(
				[
					'post_types' => [
						[
							'name'   => 'test_cpt',
							'action' => 'delete',
						],
					],
				]
			)
		);
	}

	/**
	 * Mock $wpdb for the delete action and record the queries it runs.
	 *
	 * @param array $columns      Results of each get_col call, in order.
	 * @param int   $total        Number of posts to delete.
	 * @param mixed $query_result Result of each query call.
	 * @param bool  $registered   Whether the post type is registered.
	 * @return ArrayObject The queries run.
	 */
	private function mock_delete_wpdb( $columns, $total = 2, $query_result = 1, $registered = true ) {
		global $wpdb;

		$queries = new ArrayObject();

		$wpdb                     = Mockery::mock( 'WPDB' );
		$wpdb->posts              = 'wp_posts';
		$wpdb->postmeta           = 'wp_postmeta';
		$wpdb->comments           = 'wp_comments';
		$wpdb->commentmeta        = 'wp_commentmeta';
		$wpdb->term_relationships = 'wp_term_relationships';
		$wpdb->term_taxonomy      = 'wp_term_taxonomy';

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $query, ...$args ) {
				foreach ( array_slice( $args, 0, substr_count( $query, '%i' ) ) as $table ) {
					$query = preg_replace( '/%i/', $table, $query, 1 );
				}
				return $query;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->once()->andReturn( $total );
		$wpdb->shouldReceive( 'get_col' )->times( count( $columns ) )->andReturn( ...$columns );
		$wpdb->shouldReceive( 'get_results' )->andReturn(
			[
				(object) [
					'term_taxonomy_id' => '7',
					'taxonomy'         => 'category',
				],
			]
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $query ) use ( $queries, $query_result ) {
				$queries[] = $query;
				return $query_result;
			}
		);

		WP_Mock::userFunction( 'get_object_taxonomies' )->with( 'test_cpt' )->andReturn( [ 'category' ] );
		WP_Mock::userFunction( 'get_taxonomy' )->with( 'category' )->andReturn(
			(object) [
				'object_type'           => [ 'test_cpt', 'attachment:image' ],
				'update_count_callback' => '',
			]
		);
		WP_Mock::userFunction( 'post_type_exists' )->andReturnUsing(
			function ( $name ) use ( $registered ) {
				return 'test_cpt' === $name ? $registered : true;
			}
		);

		return $queries;
	}

	/**
	 * Expect one progress bar ticked once per batch.
	 *
	 * @param array $ticks Size of each batch.
	 * @return void
	 */
	private function assert_delete_progress( $ticks ) {
		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );

		foreach ( $ticks as $tick ) {
			$progress->shouldReceive( 'tick' )->with( $tick )->once();
		}

		$progress->shouldReceive( 'finish' )->once();

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->with( 'Deleting test_cpt posts', array_sum( $ticks ) )->once()->andReturns( $progress );
	}

	/**
	 * Test case for the `scrub_taxonomies` method.
	 * Tests results for main taxonomy scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_taxonomies() {
		global $wpdb;

		$_config  = [
			'taxonomies' => [
				[
					'name'   => 'test_tax',
					'fields' => [],
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb                = Mockery::mock( 'WPDB' );
		$wpdb->term_taxonomy = 'wp_term_taxonomy';

		$wpdb->shouldReceive( 'prepare' )
			->once()
			->andReturns( 'SELECT term_id FROM wp_term_taxonomy WHERE taxonomy = \'test_tax\'' );

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->andReturns( [ 123, 124 ] );

		$this->assert_progress( 2 );

		$result = $scrubber->scrub_taxonomies();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_options` method with removals.
	 * Tests results for main options scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_options_remove() {
		global $wpdb;

		$_config  = [
			'options' => [
				[
					'name'   => 'test_option',
					'action' => 'remove',
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'delete' )
			->once()
			->with(
				'wp_options',
				[ 'option_name' => 'test_option' ]
			);

		$this->assert_progress();

		$result = $scrubber->scrub_options();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_options` method with updates.
	 * Tests results for main options scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_options_update() {
		global $wpdb;

		$_config  = [
			'options' => [
				[
					'name'   => 'test_option',
					'action' => 'replace',
					'value'  => 'new_value',
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_options',
				[ 'option_value' => 'new_value' ],
				[ 'option_name' => 'test_option' ]
			);

		$this->assert_progress();

		$result = $scrubber->scrub_options();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test that an option name with a percent sign matches with LIKE.
	 */
	public function test_scrub_options_like_pattern() {
		global $wpdb;

		$_config  = [
			'options' => [
				[
					'name'   => '%api_key%',
					'action' => 'remove',
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$this->mock_esc_like( $wpdb );

		$wpdb->shouldReceive( 'prepare' )
			->once()
			->with( 'SELECT option_name FROM %i WHERE option_name LIKE %s', 'wp_options', '%api\\_key%' )
			->andReturns( 'prepared' );

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( 'prepared' )
			->andReturns( [ 'test_api_key', 'other_api_key_2' ] );

		$wpdb->shouldReceive( 'delete' )
			->once()
			->with( 'wp_options', [ 'option_name' => 'test_api_key' ] );

		$wpdb->shouldReceive( 'delete' )
			->once()
			->with( 'wp_options', [ 'option_name' => 'other_api_key_2' ] );

		$this->assert_progress();

		$result = $scrubber->scrub_options();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test that an underscore in a pattern is matched literally.
	 */
	public function test_scrub_options_like_pattern_escapes_underscore() {
		global $wpdb;

		$_config  = [
			'options' => [
				[
					'name'   => 'my_%_key',
					'action' => 'remove',
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$this->mock_esc_like( $wpdb );

		$wpdb->shouldReceive( 'prepare' )
			->once()
			->with( 'SELECT option_name FROM %i WHERE option_name LIKE %s', 'wp_options', 'my\\_%\\_key' )
			->andReturns( 'prepared' );

		$wpdb->shouldReceive( 'get_col' )->once()->with( 'prepared' )->andReturns( [ 'my_a_key' ] );
		$wpdb->shouldReceive( 'delete' )->once()->with( 'wp_options', [ 'option_name' => 'my_a_key' ] );

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Test that a name without a percent sign matches exactly and runs no query.
	 */
	public function test_scrub_options_exact_name_with_underscore() {
		global $wpdb;

		$_config  = [
			'options' => [
				[
					'name'   => 'my_option',
					'action' => 'remove',
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldNotReceive( 'esc_like' );
		$wpdb->shouldNotReceive( 'get_col' );
		$wpdb->shouldReceive( 'delete' )->once()->with( 'wp_options', [ 'option_name' => 'my_option' ] );

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Mock esc_like the way WordPress escapes LIKE wildcards.
	 *
	 * @param \Mockery\MockInterface $wpdb Mocked database.
	 */
	private function mock_esc_like( $wpdb ): void {
		$wpdb->shouldReceive( 'esc_like' )
			->andReturnUsing(
				function ( $text ) {
					return addcslashes( $text, '_%\\' );
				}
			);
	}

	/**
	 * Test that a field inside a serialized option value is cleared and the rest is kept.
	 */
	public function test_scrub_options_fields_serialized() {
		$this->assert_option_fields_update(
			'a:2:{s:6:"secret";s:3:"abc";s:4:"keep";s:3:"yes";}',
			'a:2:{s:6:"secret";s:0:"";s:4:"keep";s:3:"yes";}',
			[ 'secret' ],
			true
		);
	}

	/**
	 * Test that a field inside a JSON option value is cleared and the rest is kept.
	 */
	public function test_scrub_options_fields_json() {
		$this->assert_option_fields_update(
			'{"secret":"abc","keep":"yes"}',
			'{"secret":"","keep":"yes"}',
			[ 'secret' ],
			false
		);
	}

	/**
	 * Test that a nested field is cleared at any depth.
	 */
	public function test_scrub_options_fields_nested() {
		$this->assert_option_fields_update(
			'{"keep":"yes","group":{"deep":{"secret":"abc"},"secret":"def"}}',
			'{"keep":"yes","group":{"deep":{"secret":""},"secret":""}}',
			[ 'secret' ],
			false
		);
	}

	/**
	 * Test that empty JSON objects stay objects.
	 */
	public function test_scrub_options_fields_json_keeps_objects() {
		$this->assert_option_fields_update(
			'{"empty":{},"list":[],"secret":"abc"}',
			'{"empty":{},"list":[],"secret":""}',
			[ 'secret' ],
			false
		);
	}

	/**
	 * Test that a top-level serialized stdClass is cleared.
	 */
	public function test_scrub_options_fields_serialized_stdclass() {
		$this->assert_option_fields_update(
			'O:8:"stdClass":2:{s:6:"secret";s:3:"abc";s:4:"keep";s:3:"yes";}',
			'O:8:"stdClass":2:{s:6:"secret";s:0:"";s:4:"keep";s:3:"yes";}',
			[ 'secret' ],
			true
		);
	}

	/**
	 * Test that a stdClass nested in an array is cleared.
	 */
	public function test_scrub_options_fields_serialized_nested_stdclass() {
		$this->assert_option_fields_update(
			'a:1:{s:5:"group";O:8:"stdClass":2:{s:6:"secret";s:3:"abc";s:4:"keep";s:3:"yes";}}',
			'a:1:{s:5:"group";O:8:"stdClass":2:{s:6:"secret";s:0:"";s:4:"keep";s:3:"yes";}}',
			[ 'secret' ],
			true
		);
	}

	/**
	 * Test that an unreadable object warns and keeps its bytes when another key is cleared.
	 */
	public function test_scrub_options_fields_incomplete_object_keeps_bytes() {
		$object = str_replace( '~', "\0", 'O:8:"Some_Cls":3:{s:3:"foo";s:3:"bar";s:6:"~*~pro";i:1;s:12:"~Some_Cls~pv";a:1:{s:6:"secret";d:1.5;}}' );

		$this->assert_option_fields_update(
			'a:2:{s:6:"secret";s:3:"abc";s:3:"obj";' . $object . '}',
			'a:2:{s:6:"secret";s:0:"";s:3:"obj";' . $object . '}',
			[ 'secret' ],
			true
		);

		$this->assertSame( [ 'test_option' ], TestScrubber::$warned );
	}

	/**
	 * Test that a top-level unreadable object warns and is not written.
	 */
	public function test_scrub_options_fields_top_level_incomplete_object() {
		$this->assert_option_fields_unchanged( 'O:11:"ArrayObject":4:{i:0;i:0;i:1;a:0:{}i:2;a:0:{}i:3;N;}', [ 'secret' ], true );

		$this->assertSame( [ 'test_option' ], TestScrubber::$warned );
	}

	/**
	 * Test that an unreadable object nested in an option with no match warns and is not written.
	 */
	public function test_scrub_options_fields_incomplete_object_no_write() {
		$this->assert_option_fields_unchanged( 'a:1:{s:3:"obj";O:11:"ArrayObject":4:{i:0;i:0;i:1;a:0:{}i:2;a:0:{}i:3;N;}}', [ 'secret' ], true );

		$this->assertSame( [ 'test_option' ], TestScrubber::$warned );
	}

	/**
	 * Test that an option with no matching key is not written.
	 */
	public function test_scrub_options_fields_no_match_no_update() {
		$this->assert_option_fields_unchanged( '{"keep":"yes"}', [ 'secret' ], false );
	}

	/**
	 * Test that an already empty matching key is not written.
	 */
	public function test_scrub_options_fields_already_empty_no_update() {
		$this->assert_option_fields_unchanged( 'a:1:{s:6:"secret";s:0:"";}', [ 'secret' ], true );
	}

	/**
	 * Test that JSON values keep their form when one key is cleared.
	 */
	public function test_scrub_options_fields_json_keeps_values() {
		$this->assert_option_fields_update(
			'{"url":"https://example.com/x","a":1.5,"b":1.0,"name":"café","secret":"abc"}',
			'{"url":"https://example.com/x","a":1.5,"b":1.0,"name":"café","secret":""}',
			[ 'secret' ],
			false
		);
	}

	/**
	 * Test that an option value that is not an array is left alone.
	 */
	public function test_scrub_options_fields_scalar_value() {
		global $wpdb;

		$config   = json_decode(
			json_encode(
				[
					'options' => [
						[
							'name'   => 'test_option',
							'action' => 'clear_fields',
							'fields' => [ 'secret' ],
						],
					],
				]
			)
		);
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'prepare' )->once()->andReturns( 'prepared' );
		$wpdb->shouldReceive( 'get_var' )->once()->andReturns( 'plain text' );
		$wpdb->shouldNotReceive( 'update' );
		$wpdb->shouldNotReceive( 'delete' );

		WP_Mock::userFunction( 'is_serialized' )->once()->andReturn( false );

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Test that a missing option is left alone.
	 */
	public function test_scrub_options_fields_missing_option() {
		global $wpdb;

		$config   = json_decode(
			json_encode(
				[
					'options' => [
						[
							'name'   => 'test_option',
							'action' => 'clear_fields',
							'fields' => [ 'secret' ],
						],
					],
				]
			)
		);
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'prepare' )->once()->andReturns( 'prepared' );
		$wpdb->shouldReceive( 'get_var' )->once()->andReturns( null );
		$wpdb->shouldNotReceive( 'update' );
		$wpdb->shouldNotReceive( 'delete' );

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Reset recorded warnings.
	 */
	public function setUp(): void {
		parent::setUp();

		TestScrubber::$warned = [];
	}

	/**
	 * Helper method that runs an option rule with fields and asserts nothing is written.
	 *
	 * @param string $stored     Stored option value.
	 * @param array  $fields     Fields to clear.
	 * @param bool   $serialized Whether the stored value is serialized.
	 */
	private function assert_option_fields_unchanged( $stored, $fields, $serialized ): void {
		global $wpdb;

		$config   = json_decode(
			json_encode(
				[
					'options' => [
						[
							'name'   => 'test_option',
							'action' => 'clear_fields',
							'fields' => $fields,
						],
					],
				]
			)
		);
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'prepare' )->once()->andReturns( 'prepared' );
		$wpdb->shouldReceive( 'get_var' )->once()->andReturns( $stored );
		$wpdb->shouldNotReceive( 'update' );
		$wpdb->shouldNotReceive( 'delete' );

		WP_Mock::userFunction( 'is_serialized' )->once()->andReturn( $serialized );

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Helper method that runs an option rule with fields and asserts the saved value.
	 *
	 * @param string $stored     Stored option value.
	 * @param string $expected   Expected saved value.
	 * @param array  $fields     Fields to clear.
	 * @param bool   $serialized Whether the stored value is serialized.
	 */
	private function assert_option_fields_update( $stored, $expected, $fields, $serialized ): void {
		global $wpdb;

		$config   = json_decode(
			json_encode(
				[
					'options' => [
						[
							'name'   => 'test_option',
							'action' => 'clear_fields',
							'fields' => $fields,
						],
					],
				]
			)
		);
		$scrubber = new TestScrubber( $config, false );

		$wpdb          = Mockery::mock( 'WPDB' );
		$wpdb->options = 'wp_options';

		$wpdb->shouldReceive( 'prepare' )
			->once()
			->with( 'SELECT option_value FROM %i WHERE option_name = %s', 'wp_options', 'test_option' )
			->andReturns( 'prepared' );

		$wpdb->shouldReceive( 'get_var' )
			->once()
			->with( 'prepared' )
			->andReturns( $stored );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_options', [ 'option_value' => $expected ], [ 'option_name' => 'test_option' ] );

		$wpdb->shouldNotReceive( 'delete' );

		WP_Mock::userFunction( 'is_serialized' )->once()->andReturn( $serialized );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);

		$this->assert_progress();

		$scrubber->scrub_options();

		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_custom_tables` method.
	 * Tests results for main custom table scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_custom_tables() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		global $wpdb;

		$_config  = [
			'custom_tables' => [
				[
					'name'        => 'custom_table_name',
					'primary_key' => 'id',
					'columns'     => [],
				],
				[
					'name'        => 'wp_custom_table_name',
					'primary_key' => 'id',
					'columns'     => [],
				],
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb = Mockery::mock( 'WPDB' );

		$wpdb->prefix      = 'wp_1_';
		$wpdb->base_prefix = 'wp_';

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( 'SELECT `id` FROM custom_table_name' )
			->andReturns( [ 123, 124 ] );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'custom_table_name',
				[],
				[ 'id' => 123 ]
			);

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'custom_table_name',
				[],
				[ 'id' => 124 ]
			);

		$this->assert_progress( 2 );

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( 'SELECT `id` FROM wp_1_custom_table_name' )
			->andReturns( [ 123, 124 ] );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_1_custom_table_name',
				[],
				[ 'id' => 123 ]
			);

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_1_custom_table_name',
				[],
				[ 'id' => 124 ]
			);

		$this->assert_progress( 2 );

		$result = $scrubber->scrub_custom_tables();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `truncate_tables` method.
	 * Tests results for main table truncation method.
	 */
	public function test_truncate_tables() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		global $wpdb;

		$_config  = [
			'truncate_tables' => [
				'custom_table_one',
				'custom_table_two',
				'wp_comments',
			],
		];
		$config   = json_decode( json_encode( $_config ) );
		$scrubber = new TestScrubber( $config, false );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_1_';
		$wpdb->base_prefix = 'wp_';

		$wpdb->shouldReceive( 'query' )
			->once()
			->with( 'TRUNCATE TABLE custom_table_one' )
			->andReturn( true );

		$wpdb->shouldReceive( 'query' )
			->once()
			->with( 'TRUNCATE TABLE custom_table_two' )
			->andReturn( true );

		$wpdb->shouldReceive( 'query' )
			->once()
			->with( 'TRUNCATE TABLE wp_1_comments' )
			->andReturn( true );

		$this->assert_progress( 3 );

		$result = $scrubber->truncate_tables();

		$this->assertNull( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a dry run walks every rule, counts the rows it would change and writes nothing.
	 */
	public function test_dry_run_plan() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		global $wpdb;

		$_config = [
			'user_data'       => [
				'fields'      => [
					[
						'name'   => 'user_email',
						'action' => 'replace',
						'value'  => 'secret@example.org',
					],
				],
				'meta_fields' => [
					[
						'name'   => 'billing_phone',
						'action' => 'remove',
					],
				],
			],
			'post_types'      => [
				[
					'name'        => 'book',
					'fields'      => [
						[
							'name'       => 'post_title',
							'action'     => 'faker',
							'faker_type' => 'sentence',
						],
					],
					'meta_fields' => [
						[
							'name'   => 'isbn',
							'action' => 'remove',
						],
					],
				],
			],
			'taxonomies'      => [
				[
					'name'        => 'genre',
					'fields'      => [
						[
							'name'   => 'description',
							'action' => 'remove',
						],
					],
					'meta_fields' => [
						[
							'name'   => 'color',
							'action' => 'remove',
						],
					],
				],
			],
			'options'         => [
				[
					'name'   => 'api_key',
					'action' => 'replace',
					'value'  => 'secret-key',
				],
				[
					'name'   => '%_token',
					'action' => 'remove',
				],
				[
					'name'   => 'widget_settings',
					'action' => 'clear_fields',
					'fields' => [ 'secret' ],
				],
			],
			'custom_tables'   => [
				[
					'name'        => 'wp_orders',
					'primary_key' => 'id',
					'columns'     => [
						[
							'name'   => 'email',
							'action' => 'remove',
						],
					],
				],
			],
			'truncate_tables' => [ 'wp_logs' ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$book  = "SELECT ID FROM wp_posts WHERE post_type = 'book'";
		$genre = "SELECT term_id FROM wp_term_taxonomy WHERE taxonomy = 'genre'";

		$counts = [
			'SELECT COUNT(*) FROM wp_users WHERE ( ID IN (SELECT ID FROM wp_users) ) AND ( user_email IS NULL OR user_email IS NOT NULL )' => '7',
			"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'billing_phone' AND user_id IN (SELECT ID FROM wp_users)" => '5',
			"SELECT COUNT(*) FROM wp_posts WHERE ( ID IN ({$book}) OR ( post_type = 'revision' AND post_parent IN ({$book}) ) ) AND ( post_title IS NULL OR post_title IS NOT NULL )" => '14',
			"SELECT COUNT(*) FROM wp_postmeta WHERE meta_key = 'isbn' AND post_id IN ({$book})" => '9',
			"SELECT COUNT(*) FROM wp_term_taxonomy WHERE ( taxonomy = 'genre' ) AND ( description IS NULL OR description IS NOT NULL )" => '3',
			"SELECT COUNT(*) FROM wp_termmeta WHERE meta_key = 'color' AND term_id IN ({$genre})" => '2',
			"SELECT COUNT(*) FROM wp_options WHERE ( option_name = 'api_key' ) AND ( option_value IS NULL OR option_value IS NOT NULL )" => '1',
			"SELECT COUNT(*) FROM wp_options WHERE option_name = 'a_token'" => '1',
			"SELECT COUNT(*) FROM wp_options WHERE option_name = 'b_token'" => '1',
			"SELECT option_value FROM wp_options WHERE option_name = 'widget_settings'" => 'a:2:{s:6:"secret";s:3:"abc";s:4:"keep";s:3:"yes";}',
			'SELECT COUNT(*) FROM wp_orders WHERE ( ( id IS NULL OR id IS NOT NULL ) ) AND ( email IS NULL OR email IS NOT NULL )' => '12',
			'SELECT COUNT(*) FROM wp_logs' => '40',
		];

		$wpdb                = Mockery::mock( 'WPDB' );
		$wpdb->prefix        = 'wp_';
		$wpdb->base_prefix   = 'wp_';
		$wpdb->users         = 'wp_users';
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->posts         = 'wp_posts';
		$wpdb->postmeta      = 'wp_postmeta';
		$wpdb->terms         = 'wp_terms';
		$wpdb->termmeta      = 'wp_termmeta';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';
		$wpdb->options       = 'wp_options';

		$this->mock_esc_like( $wpdb );

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $counts ) {
					return $counts[ $query ];
				}
			);

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( "SELECT option_name FROM wp_options WHERE option_name LIKE '%\\_token'" )
			->andReturn( [ 'a_token', 'b_token' ] );

		$wpdb->shouldNotReceive( 'update', 'delete', 'query', 'insert' );

		WP_Mock::userFunction( 'is_serialized' )->andReturn( true );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->never();

		$scrubber = new JSONScrubber( $config, true, true );
		$scrubber->scrub_users();
		$scrubber->scrub_post_types();
		$scrubber->scrub_taxonomies();
		$scrubber->scrub_options();
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$plan = $scrubber->get_plan();

		$this->assertSame(
			[
				[ 'wp_users', 'user_email', 'replace', 7 ],
				[ 'wp_usermeta', 'billing_phone', 'remove', 5 ],
				[ 'wp_posts', 'post_title', 'faker', 14 ],
				[ 'wp_postmeta', 'isbn', 'remove', 9 ],
				[ 'wp_term_taxonomy', 'description', 'remove', 3 ],
				[ 'wp_termmeta', 'color', 'remove', 2 ],
				[ 'wp_options', 'api_key', 'replace', 1 ],
				[ 'wp_options', '%_token', 'remove', 2 ],
				[ 'wp_options', 'widget_settings', 'clear_fields', 1 ],
				[ 'wp_orders', 'email', 'remove', 12 ],
				[ 'wp_logs', '*', 'truncate', 40 ],
			],
			array_map( 'array_values', $plan )
		);

		$this->assertStringNotContainsString( 'secret', json_encode( $plan ) );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a dry run of a delete rule walks the same batches and counts every row the delete would touch.
	 */
	public function test_dry_run_plan_delete_action() {
		global $wpdb;

		$scrubber = new JSONScrubber( $this->delete_config(), true, true );
		$first    = range( 1, 1000 );
		$queries  = $this->mock_delete_wpdb( [ $first, [], [ 1001 ], [], [] ], 1001 );
		$counted  = [];

		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ) use ( &$counted ) {
				$counted[] = $query;
				return '1';
			}
		);

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->never();

		$scrubber->scrub_post_types();

		$this->assertSame( [], $queries->getArrayCopy() );
		$this->assertContains( 'SELECT COUNT(*) FROM wp_posts WHERE ID IN (1001)', $counted );
		$this->assertContains( "SELECT COUNT(*) FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN (1001) AND tt.taxonomy <> 'link_category'", $counted );
		$this->assertSame(
			[
				[ 'wp_posts', 'post_parent', 'replace', 2 ],
				[ 'wp_commentmeta', '*', 'delete', 2 ],
				[ 'wp_comments', '*', 'delete', 2 ],
				[ 'wp_postmeta', '*', 'delete', 2 ],
				[ 'wp_term_relationships', '*', 'delete', 2 ],
				[ 'wp_posts', '*', 'delete', 2 ],
				[ 'wp_term_taxonomy', 'count', 'replace', 1 ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that verify counts the rows that still hold unscrubbed data, lists faker rules as not checked and writes nothing.
	 */
	public function test_verify_plan() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		global $wpdb;

		$_config = [
			'user_data'       => [
				'fields'      => [
					[
						'name'   => 'user_url',
						'action' => 'remove',
					],
				],
				'meta_fields' => [
					[
						'name'   => 'billing_phone',
						'action' => 'remove',
					],
				],
			],
			'post_types'      => [
				[
					'name'   => 'lead',
					'action' => 'delete',
				],
				[
					'name'        => 'book',
					'fields'      => [
						[
							'name'       => 'post_title',
							'action'     => 'faker',
							'faker_type' => 'sentence',
						],
					],
					'meta_fields' => [
						[
							'name'   => 'isbn',
							'action' => 'replace',
							'value'  => '000',
						],
					],
				],
			],
			'options'         => [
				[
					'name'   => 'api_key',
					'action' => 'replace',
					'value'  => 'scrubbed',
				],
				[
					'name'   => '%_token',
					'action' => 'remove',
				],
				[
					'name'   => 'widget_settings',
					'action' => 'clear_fields',
					'fields' => [ 'secret' ],
				],
			],
			'custom_tables'   => [
				[
					'name'        => 'wp_orders',
					'primary_key' => 'id',
					'columns'     => [
						[
							'name'   => 'email',
							'action' => 'remove',
						],
					],
				],
			],
			'truncate_tables' => [ 'wp_logs' ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$book = "SELECT ID FROM wp_posts WHERE post_type = 'book'";

		$counts = [
			"SELECT COUNT(*) FROM wp_users WHERE ( ID IN (SELECT ID FROM wp_users) ) AND user_url <> ''" => '2',
			"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'billing_phone' AND user_id IN (SELECT ID FROM wp_users)" => '0',
			"SELECT COUNT(*) FROM wp_posts WHERE post_type = 'lead'" => '4',
			"SELECT COUNT(*) FROM wp_postmeta WHERE ( meta_key = 'isbn' AND post_id IN ({$book}) ) AND meta_value <> '000'" => '3',
			"SELECT COUNT(*) FROM wp_options WHERE ( option_name = 'api_key' ) AND option_value <> 'scrubbed'" => '0',
			"SELECT option_value FROM wp_options WHERE option_name = 'widget_settings'" => 'a:2:{s:6:"secret";s:0:"";s:4:"keep";s:3:"yes";}',
			"SELECT COUNT(*) FROM wp_orders WHERE ( ( id IS NULL OR id IS NOT NULL ) ) AND email <> ''" => '0',
			'SELECT COUNT(*) FROM wp_logs' => '5',
		];

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->users       = 'wp_users';
		$wpdb->usermeta    = 'wp_usermeta';
		$wpdb->posts       = 'wp_posts';
		$wpdb->postmeta    = 'wp_postmeta';
		$wpdb->options     = 'wp_options';

		$this->mock_esc_like( $wpdb );

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $counts ) {
					return $counts[ $query ];
				}
			);

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( "SELECT option_name FROM wp_options WHERE option_name LIKE '%\\_token'" )
			->andReturn( [] );

		$wpdb->shouldNotReceive( 'update', 'delete', 'query', 'insert' );

		WP_Mock::userFunction( 'is_serialized' )->andReturn( true );
		WP_Mock::userFunction( 'post_type_exists' )->never();
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->never();

		$scrubber = new JSONScrubber( $config, true, false, true );
		$scrubber->scrub_users();
		$scrubber->scrub_post_types();
		$scrubber->scrub_options();
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'wp_users', 'user_url', 'remove', 2 ],
				[ 'wp_usermeta', 'billing_phone', 'remove', 0 ],
				[ 'wp_posts', 'lead', 'delete', 4 ],
				[ 'wp_posts', 'post_title', 'faker', 'not checked' ],
				[ 'wp_postmeta', 'isbn', 'replace', 3 ],
				[ 'wp_options', 'api_key', 'replace', 0 ],
				[ 'wp_options', '%_token', 'remove', 0 ],
				[ 'wp_options', 'widget_settings', 'clear_fields', 0 ],
				[ 'wp_orders', 'email', 'remove', 0 ],
				[ 'wp_logs', '*', 'truncate', 5 ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
		$this->assertConditionsMet();
	}

	/**
	 * Test that verify reports a failed count, such as a missing table or column, as an error.
	 */
	public function test_verify_plan_reports_failed_count_as_error() {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		global $wpdb;

		$config = json_decode( '{"options":[{"name":"api_key","action":"remove"}],"custom_tables":[{"name":"wp_acme_contacts","primary_key":"id","columns":[{"name":"emial","action":"remove"}]}],"truncate_tables":["wp_missing"]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_2_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->options     = 'wp_2_options';

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $wpdb ) {
					$wpdb->last_error = str_contains( $query, 'wp_2_options' ) ? '' : 'Unknown column or table';

					return $wpdb->last_error ? null : '0';
				}
			);

		$wpdb->shouldNotReceive( 'update', 'delete', 'query', 'insert' );

		$scrubber = new JSONScrubber( $config, true, false, true );
		$scrubber->scrub_options();
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'wp_2_options', 'api_key', 'remove', 0 ],
				[ 'wp_2_acme_contacts', 'emial', 'remove', 'error' ],
				[ 'wp_2_missing', '*', 'truncate', 'error' ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that get_plan is empty for an empty config.
	 */
	public function test_get_plan_no_config() {
		$this->assertSame( [], ( new JSONScrubber( new stdClass() ) )->get_plan() );
	}

	/**
	 * Mock $wpdb for a config that scrubs wp_leads and truncates wp_logs, where only the given tables exist.
	 *
	 * @param string[] $existing    Tables that exist.
	 * @param string   $prefix      Prefix of the current site.
	 * @param string   $base_prefix Base prefix of the network.
	 * @return \Mockery\MockInterface
	 */
	private function mock_missing_table_wpdb( array $existing, string $prefix = 'wp_2_', string $base_prefix = 'wp_' ) {
		global $wpdb;

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = $prefix;
		$wpdb->base_prefix = $base_prefix;
		$this->mock_esc_like( $wpdb );

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $query, $table ) {
				return $table;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ) use ( $existing ) {
				$query = stripcslashes( $query );

				return in_array( $query, $existing, true ) ? $query : ( str_starts_with( $query, 'SELECT COUNT' ) ? '4' : null );
			}
		);
		$wpdb->last_error = '';

		return $wpdb;
	}

	/**
	 * Config with one custom table and one truncate table.
	 *
	 * @return object
	 */
	private function missing_table_config() {
		return json_decode(
			json_encode(
				[
					'custom_tables'   => [
						[
							'name'        => 'wp_leads',
							'primary_key' => 'id',
							'columns'     => [
								[
									'name'   => 'email',
									'action' => 'replace',
									'value'  => 'x',
								],
							],
						],
					],
					'truncate_tables' => [ 'wp_logs' ],
				]
			)
		);
	}

	/**
	 * Test that on multisite a table the site does not have is skipped without a write or a plan row.
	 */
	public function test_missing_tables_skipped_on_multisite() {
		$wpdb = $this->mock_missing_table_wpdb( [] );
		$wpdb->shouldNotReceive( 'get_col' );
		$wpdb->shouldNotReceive( 'update' );
		$wpdb->shouldNotReceive( 'query' );

		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$progress->shouldNotReceive( 'tick' );
		$progress->shouldReceive( 'finish' );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->andReturns( $progress );

		foreach ( [ [ false, false ], [ true, false ], [ true, true ] ] as [ $dry_run, $verify ] ) {
			$scrubber = new JSONScrubber( $this->missing_table_config(), false, $dry_run, $verify );
			$scrubber->scrub_custom_tables();
			$scrubber->truncate_tables();

			$this->assertSame( [], $scrubber->get_plan() );
		}
	}

	/**
	 * Test that on multisite a table the site has is still planned.
	 */
	public function test_existing_tables_planned_on_multisite() {
		$this->mock_missing_table_wpdb( [ 'wp_2_leads', 'wp_2_logs' ] );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );

		$scrubber = new JSONScrubber( $this->missing_table_config(), false, true );
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'wp_2_leads', 'email', 'replace', 4 ],
				[ 'wp_2_logs', '*', 'truncate', 4 ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that on a single site a missing table is not skipped and shows as an error.
	 */
	public function test_missing_tables_error_on_single_site() {
		$wpdb = $this->mock_missing_table_wpdb( [] );
		$wpdb->shouldReceive( 'get_var' )->with( 'SELECT COUNT(*) FROM wp_2_leads' )->andReturn( null );
		$wpdb->shouldReceive( 'get_var' )->with( 'SELECT COUNT(*) FROM wp_2_logs' )->andReturn( null );
		$wpdb->last_error = 'Table does not exist';

		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );

		$scrubber = new JSONScrubber( $this->missing_table_config(), false, true );
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'wp_2_leads', 'email', 'replace', 'error' ],
				[ 'wp_2_logs', '*', 'truncate', 'error' ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that a failed custom table update stops the run unless database errors are ignored.
	 *
	 * @dataProvider show_errors_provider
	 *
	 * @param bool $show_errors Whether database errors stop the run.
	 * @param bool $stops       Whether the run is expected to stop.
	 */
	public function test_scrub_custom_tables_update_error( $show_errors, $stops ) {
		global $wpdb;

		$config = json_decode( '{"custom_tables":[{"name":"wp_acme","primary_key":"id","columns":[{"name":"emial","action":"remove"}]}]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->last_error  = '';

		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( [ 1, 2 ] );
		$wpdb->shouldReceive( 'update' )
			->times( $stops ? 1 : 2 )
			->andReturnUsing(
				function () use ( $wpdb ) {
					$wpdb->last_error = 'Unknown column emial';

					return false;
				}
			);

		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$progress->shouldReceive( 'tick' )->times( $stops ? 0 : 2 );
		$progress->shouldReceive( 'finish' )->times( $stops ? 0 : 1 );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->once()->andReturns( $progress );

		$scrubber = new JSONScrubber( $config, $show_errors );
		$stopped  = $this->stops_with_error( [ $scrubber, 'scrub_custom_tables' ], $stops ? '/Database error on wp_acme: Unknown column emial/' : '' );

		$this->assertSame( $stops, $stopped );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a failed custom table read stops the run.
	 */
	public function test_scrub_custom_tables_read_error() {
		global $wpdb;

		$config = json_decode( '{"custom_tables":[{"name":"wp_missing","primary_key":"id","columns":[{"name":"email","action":"remove"}]}]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->last_error  = 'Table wp_missing does not exist';

		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( [] );
		$wpdb->shouldNotReceive( 'update' );

		$scrubber = new JSONScrubber( $config, true );
		$stopped  = $this->stops_with_error( [ $scrubber, 'scrub_custom_tables' ], '/Database error on wp_missing: Table wp_missing does not exist/' );

		$this->assertTrue( $stopped );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a failed truncate stops the run unless database errors are ignored.
	 *
	 * @dataProvider show_errors_provider
	 *
	 * @param bool $show_errors Whether database errors stop the run.
	 * @param bool $stops       Whether the run is expected to stop.
	 */
	public function test_truncate_tables_error( $show_errors, $stops ) {
		global $wpdb;

		$config = json_decode( '{"truncate_tables":["wp_missing","wp_logs"]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';
		$wpdb->last_error  = 'Table wp_missing does not exist';

		$wpdb->shouldReceive( 'query' )->with( 'TRUNCATE TABLE wp_missing' )->once()->andReturn( false );
		$wpdb->shouldReceive( 'query' )->with( 'TRUNCATE TABLE wp_logs' )->times( $stops ? 0 : 1 )->andReturn( true );

		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$progress->shouldReceive( 'tick' )->times( $stops ? 0 : 2 );
		$progress->shouldReceive( 'finish' )->times( $stops ? 0 : 1 );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->once()->andReturns( $progress );

		$scrubber = new JSONScrubber( $config, $show_errors );
		$stopped  = $this->stops_with_error( [ $scrubber, 'truncate_tables' ], $stops ? '/Database error on wp_missing: Table wp_missing does not exist/' : '' );

		$this->assertSame( $stops, $stopped );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a failed option update stops the run unless database errors are ignored.
	 *
	 * @dataProvider show_errors_provider
	 *
	 * @param bool $show_errors Whether database errors stop the run.
	 * @param bool $stops       Whether the run is expected to stop.
	 */
	public function test_scrub_options_update_error( $show_errors, $stops ) {
		global $wpdb;

		$config = json_decode( '{"options":[{"name":"api_key","action":"replace","value":"x"}]}' );

		$wpdb             = Mockery::mock( 'WPDB' );
		$wpdb->options    = 'wp_options';
		$wpdb->last_error = 'Deadlock found';

		$wpdb->shouldReceive( 'update' )->once()->andReturn( false );

		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );
		$progress->shouldReceive( 'tick' )->times( $stops ? 0 : 1 );
		$progress->shouldReceive( 'finish' )->times( $stops ? 0 : 1 );
		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )->once()->andReturns( $progress );

		$scrubber = new JSONScrubber( $config, $show_errors );
		$stopped  = $this->stops_with_error( [ $scrubber, 'scrub_options' ], $stops ? '/Database error on wp_options: Deadlock found/' : '' );

		$this->assertSame( $stops, $stopped );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a dry run reports a missing column as an error and counts a valid column as before.
	 */
	public function test_dry_run_missing_column_reports_error() {
		global $wpdb;

		$config = json_decode( '{"custom_tables":[{"name":"wp_acme","primary_key":"id","columns":[{"name":"email","action":"remove"},{"name":"emial","action":"remove"}]}]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $wpdb ) {
					$wpdb->last_error = str_contains( $query, 'emial' ) ? 'Unknown column emial' : '';

					return $wpdb->last_error ? null : '6';
				}
			);

		$wpdb->shouldNotReceive( 'update', 'delete', 'query', 'insert' );

		$scrubber = new JSONScrubber( $config, true, true );
		$scrubber->scrub_custom_tables();

		$this->assertSame(
			[
				[ 'wp_acme', 'email', 'remove', 6 ],
				[ 'wp_acme', 'emial', 'remove', 'error' ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that the base prefix of the network maps to the prefix of the current site.
	 */
	public function test_base_prefix_maps_to_site_prefix() {
		$this->mock_missing_table_wpdb( [ 'xyz_2_leads', 'xyz_2_logs' ], 'xyz_2_', 'xyz_' );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );

		$config                         = $this->missing_table_config();
		$config->custom_tables[0]->name = 'xyz_leads';
		$config->truncate_tables        = [ 'xyz_logs' ];

		$scrubber = new JSONScrubber( $config, false, true );
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'xyz_2_leads', 'email', 'replace', 4 ],
				[ 'xyz_2_logs', '*', 'truncate', 4 ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that a dry run and verify report a missing primary key as an error.
	 *
	 * @dataProvider plan_modes_provider
	 *
	 * @param bool $verify Whether the plan is a verify run.
	 */
	public function test_plan_missing_primary_key_reports_error( $verify ) {
		global $wpdb;

		$config = json_decode( '{"custom_tables":[{"name":"wp_acme","primary_key":"idd","columns":[{"name":"email","action":"remove"}]}]}' );

		$wpdb              = Mockery::mock( 'WPDB' );
		$wpdb->prefix      = 'wp_';
		$wpdb->base_prefix = 'wp_';

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( [ '%s', '%i' ], [ "'%s'", '%s' ], $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $wpdb ) {
					$wpdb->last_error = str_contains( $query, 'idd' ) ? "Unknown column 'idd'" : '';

					return $wpdb->last_error ? null : '6';
				}
			);

		$scrubber = new JSONScrubber( $config, true, ! $verify, $verify );
		$scrubber->scrub_custom_tables();

		$this->assertSame(
			[ [ 'wp_acme', 'email', 'remove', 'error' ] ],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Test that a literal wp_ prefix still maps to the site prefix when the base prefix is different.
	 */
	public function test_literal_wp_prefix_maps_to_site_prefix() {
		$this->mock_missing_table_wpdb( [ 'xyz_2_leads', 'xyz_2_logs' ], 'xyz_2_', 'xyz_' );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );

		$scrubber = new JSONScrubber( $this->missing_table_config(), false, true );
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		$this->assertSame(
			[
				[ 'xyz_2_leads', 'email', 'replace', 4 ],
				[ 'xyz_2_logs', '*', 'truncate', 4 ],
			],
			array_map( 'array_values', $scrubber->get_plan() )
		);
	}

	/**
	 * Data provider for dry run and verify.
	 *
	 * @return array
	 */
	public function plan_modes_provider() {
		return [
			'dry run' => [ false ],
			'verify'  => [ true ],
		];
	}

	/**
	 * Run a callback and return whether WP-CLI stopped it with an error that matches the pattern.
	 *
	 * @param callable $callback Callback to run.
	 * @param string   $pattern  Pattern the error message must match, or an empty string when no error is expected.
	 * @return bool
	 */
	private function stops_with_error( $callback, $pattern ) {
		$logger = Mockery::mock();
		$logger->shouldReceive( 'error' )->with( Mockery::pattern( $pattern ) )->times( '' === $pattern ? 0 : 1 );

		$capture_exit = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		$capture_exit->setAccessible( true );
		$capture_exit->setValue( null, true );

		WP_CLI::set_logger( $logger );

		try {
			$callback();
			$stopped = false;
		} catch ( WP_CLI\ExitException $e ) {
			$stopped = true;
		} finally {
			$capture_exit->setValue( null, false );
		}

		return $stopped;
	}

	/**
	 * Test that a table with no known prefix is left unchanged.
	 */
	public function test_unprefixed_table_name_unchanged() {
		$this->mock_missing_table_wpdb( [], 'xyz_2_', 'xyz_' );

		$this->assertSame( 'leads', ( new JSONScrubber( new stdClass() ) )->get_table_name( 'leads' ) );
	}

	/**
	 * Test that the longest matching prefix wins when the base prefix is a part of wp_.
	 */
	public function test_short_base_prefix_does_not_hide_wp_prefix() {
		$scrubber = new JSONScrubber( new stdClass() );

		$this->mock_missing_table_wpdb( [], 'wp2_', 'wp' );
		$this->assertSame( 'wp2_custom', $scrubber->get_table_name( 'wp_custom' ) );

		$this->mock_missing_table_wpdb( [], 'w2_', 'w' );
		$this->assertSame( 'w2_custom', $scrubber->get_table_name( 'wp_custom' ) );
	}

	/**
	 * Helper method for progress assertions to reduce code.
	 * This method will assert the progress bar is created and ticked.
	 *
	 * @param int $count Number of times to tick the progress bar.
	 * @return void
	 */
	private function assert_progress( $count = 1 ): void {
		$progress = Mockery::mock( 'WP_CLI\Utils\ProgressBar' );

		$progress->shouldReceive( 'tick' )
			->times( $count );

		$progress->shouldReceive( 'finish' )
			->once();

		WP_Mock::userFunction( 'WP_CLI\Utils\make_progress_bar' )
		->once()
		->andReturns( $progress );
	}
}
