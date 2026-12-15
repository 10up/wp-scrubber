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

		WP_Mock::userFunction( 'esc_sql' )
			->twice();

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
				'DELETE FROM wp_term_relationships WHERE object_id IN (123,124,125) AND term_taxonomy_id IN (7)',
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

		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'test_cpt', 0 )->once();
		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'test_cpt', 1000 )->once();
		$wpdb->shouldHaveReceived( 'prepare' )->with( Mockery::pattern( '/LIMIT 1000$/' ), 'test_cpt', 1001 )->once();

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
			function ( $query ) {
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
	 * Test case for the `scrub_custom_tables` method.
	 * Tests results for main custom table scrubbing method.
	 *
	 * Uses TestScrubber class to override the scrub_object_by_type method
	 * this allows us to test the main scrubbing method in isolation.
	 */
	public function test_scrub_custom_tables() {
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

		$wpdb->prefix = 'wp_1_';

		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( 'SELECT id FROM custom_table_name' )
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
			->with( 'SELECT id FROM wp_1_custom_table_name' )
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

		$wpdb = Mockery::mock( 'WPDB' );
		$wpdb->prefix = 'wp_1_';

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
