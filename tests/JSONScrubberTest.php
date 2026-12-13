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
	 * Test that get_plan reports tables, names and row counts without writing or exposing values.
	 */
	public function test_get_plan() {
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
					'meta_fields' => [],
				],
			],
			'options'         => [
				[
					'name'   => 'api_key',
					'action' => 'replace',
					'value'  => 'secret-key',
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

		$counts = [
			'SELECT COUNT(*) FROM wp_users'  => '7',
			"SELECT COUNT(*) FROM wp_usermeta WHERE meta_key = 'billing_phone'" => '5',
			"SELECT COUNT(*) FROM wp_posts WHERE post_type = 'book'" => '10',
			"SELECT COUNT(*) FROM wp_posts r JOIN wp_posts p ON r.post_parent = p.ID WHERE r.post_type = 'revision' AND p.post_type = 'book'" => '4',
			"SELECT COUNT(*) FROM wp_postmeta m JOIN wp_posts p ON p.ID = m.post_id WHERE p.post_type = 'book' AND m.meta_key = 'isbn'" => '9',
			"SELECT COUNT(*) FROM wp_term_taxonomy WHERE taxonomy = 'genre'" => '3',
			"SELECT COUNT(*) FROM wp_options WHERE option_name = 'api_key'" => '1',
			'SELECT COUNT(*) FROM wp_orders' => '12',
			'SELECT COUNT(*) FROM wp_logs'   => '40',
		];

		$wpdb                = Mockery::mock( 'WPDB' );
		$wpdb->prefix        = 'wp_';
		$wpdb->users         = 'wp_users';
		$wpdb->usermeta      = 'wp_usermeta';
		$wpdb->posts         = 'wp_posts';
		$wpdb->postmeta      = 'wp_postmeta';
		$wpdb->terms         = 'wp_terms';
		$wpdb->termmeta      = 'wp_termmeta';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';
		$wpdb->options       = 'wp_options';

		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $query, ...$args ) {
					return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
				}
			);

		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function ( $query ) use ( $counts ) {
					return $counts[ $query ];
				}
			);

		$wpdb->shouldNotReceive( 'update', 'delete', 'query', 'insert' );

		$plan = ( new JSONScrubber( $config ) )->get_plan();

		$this->assertSame(
			[
				[
					'table'  => 'wp_users',
					'name'   => 'user_email',
					'action' => 'replace',
					'rows'   => 7,
				],
				[
					'table'  => 'wp_usermeta',
					'name'   => 'billing_phone',
					'action' => 'remove',
					'rows'   => 5,
				],
				[
					'table'  => 'wp_posts',
					'name'   => 'post_title',
					'action' => 'faker',
					'rows'   => 14,
				],
				[
					'table'  => 'wp_postmeta',
					'name'   => 'isbn',
					'action' => 'remove',
					'rows'   => 9,
				],
				[
					'table'  => 'wp_term_taxonomy',
					'name'   => 'description',
					'action' => 'remove',
					'rows'   => 3,
				],
				[
					'table'  => 'wp_options',
					'name'   => 'api_key',
					'action' => 'replace',
					'rows'   => 1,
				],
				[
					'table'  => 'wp_orders',
					'name'   => 'email',
					'action' => 'remove',
					'rows'   => 12,
				],
				[
					'table'  => 'wp_logs',
					'name'   => '*',
					'action' => 'truncate',
					'rows'   => 40,
				],
			],
			$plan
		);

		$this->assertStringNotContainsString( 'secret', json_encode( $plan ) );
	}

	/**
	 * Test that get_plan is empty for an empty config.
	 */
	public function test_get_plan_no_config() {
		$this->assertSame( [], ( new JSONScrubber( new stdClass() ) )->get_plan() );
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
