<?php
/**
 * Class file for JSONScrubberInternalTests class.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;
use TenUpWPScrubber\JSONScrubber;

/**
 * Class JSONScrubberInternalTests
 *
 * This class contains unit tests for the JSONScrubber class.
 */
final class JSONScrubberInternalTest extends TestCase {

	/**
	 * Test case for the `get_field_data_by_action` method.
	 * Tests the `replace` action.
	 */
	public function test_get_field_data_by_action_replace() {
		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'get_field_data_by_action' );
		$_field   = [
			'name'   => 'display_name',
			'action' => 'replace',
			'value'  => 'Jane Doe',
		];

		$field  = json_decode( json_encode( $_field ) );
		$result = $method->invokeArgs( $scrubber, [ $field ] );

		$this->assertEquals( 'Jane Doe', $result );
	}

	/**
	 * Test case for the `get_field_data_by_action` method.
	 * Tests the `remove` action.
	 */
	public function test_get_field_data_by_action_remove() {
		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'get_field_data_by_action' );
		$_field   = [
			'name'   => 'display_name',
			'action' => 'remove',
		];

		$field  = json_decode( json_encode( $_field ) );
		$result = $method->invokeArgs( $scrubber, [ $field ] );

		$this->assertEquals( '', $result );
	}

	/**
	 * Test case for the `get_field_data_by_action` method.
	 * Tests the `faker` action.
	 */
	public function test_get_field_data_by_action_faker() {
		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'get_field_data_by_action' );
		$_field   = [
			'name'       => 'display_name',
			'action'     => 'faker',
			'faker_type' => 'randomDigit',
		];

		$field  = json_decode( json_encode( $_field ) );
		$result = $method->invokeArgs( $scrubber, [ $field ] );

		$this->assertIsInt( $result );
	}

	/**
	 * Test case for the `get_field_data_by_action` method.
	 * Tests the `faker` action.
	 */
	public function test_get_field_data_by_action_faker_error() {
		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'get_field_data_by_action' );
		$_field   = [
			'name'       => 'display_name',
			'action'     => 'faker',
			'faker_type' => 'thisIsNotAValidFakerType',
		];

		Mockery::mock( '\WP_Error' );

		$field  = json_decode( json_encode( $_field ) );
		$result = $method->invokeArgs( $scrubber, [ $field ] );

		$this->assertInstanceOf( '\WP_Error', $result );
	}

	/**
	 * Test case for the `scrub_meta_field` method.
	 * Tests the `user` object type.
	 */
	public function test_scrub_meta_field_user() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_meta_field' );
		$_config  = [
			'name'   => 'meta_field',
			'action' => 'replace',
			'value'  => 'foobar',
		];

		$wpdb           = Mockery::mock( 'WPDB' );
		$wpdb->usermeta = 'wp_usermeta';

		WP_Mock::userFunction( 'is_wp_error' )
			->once()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_usermeta',
				[ 'meta_value' => 'foobar' ],
				[
					'user_id'  => 123,
					'meta_key' => 'meta_field',
				]
			)
			->andReturn( true );

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'user' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_meta_field` method.
	 * Tests the `term` object type.
	 */
	public function test_scrub_meta_field_term() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_meta_field' );
		$_config  = [
			'name'   => 'meta_field',
			'action' => 'replace',
			'value'  => 'foobar',
		];

		$wpdb           = Mockery::mock( 'WPDB' );
		$wpdb->termmeta = 'wp_termmeta';

		WP_Mock::userFunction( 'is_wp_error' )
			->once()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_termmeta',
				[ 'meta_value' => 'foobar' ],
				[
					'term_id'  => 123,
					'meta_key' => 'meta_field',
				]
			)
			->andReturn( true );

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'term' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_meta_field` method.
	 * Tests the `post` object type.
	 */
	public function test_scrub_meta_field_post() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_meta_field' );
		$_config  = [
			'name'   => 'meta_field',
			'action' => 'replace',
			'value'  => 'foobar',
		];

		$wpdb           = Mockery::mock( 'WPDB' );
		$wpdb->postmeta = 'wp_postmeta';

		WP_Mock::userFunction( 'is_wp_error' )
			->once()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_postmeta',
				[ 'meta_value' => 'foobar' ],
				[
					'post_id'  => 123,
					'meta_key' => 'meta_field',
				]
			)
			->andReturn( true );

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'post' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_meta_field` method.
	 * Tests the `remove` action.
	 */
	public function test_scrub_meta_field_remove() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_meta_field' );
		$_config  = [
			'name'   => 'meta_field',
			'action' => 'remove',
		];

		$wpdb           = Mockery::mock( 'WPDB' );
		$wpdb->termmeta = 'wp_termmeta';

		$wpdb->shouldReceive( 'delete' )
			->once()
			->with(
				'wp_termmeta',
				[
					'term_id'  => 123,
					'meta_key' => 'meta_field',
				]
			)
			->andReturn( true );

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'term' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_object_by_type` method.
	 * Tests the `user` type.
	 */
	public function test_scrub_object_by_type_user() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_object_by_type' );
		$_config  = [
			'fields' => [
				[
					'name'   => 'display_name',
					'action' => 'replace',
					'value'  => 'Jane Doe',
				],
			],
		];

		$wpdb        = Mockery::mock( 'WPDB' );
		$wpdb->users = 'wp_users';

		WP_Mock::userFunction( 'is_wp_error' )
			->once()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_users',
				[ 'display_name' => 'Jane Doe' ],
				[ 'ID' => 123 ]
			);

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'user' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test that a failed post field update stops the run unless database errors are ignored.
	 *
	 * @dataProvider show_errors_provider
	 *
	 * @param bool $show_errors Whether database errors stop the run.
	 * @param bool $stops       Whether the run is expected to stop.
	 */
	public function test_scrub_object_by_type_update_error( $show_errors, $stops ) {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), $show_errors );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_object_by_type' );
		$config   = json_decode( '{"fields":[{"name":"post_titel","action":"replace","value":"x"}]}' );

		$wpdb             = Mockery::mock( 'WPDB' );
		$wpdb->posts      = 'wp_posts';
		$wpdb->last_error = 'Unknown column post_titel';

		WP_Mock::userFunction( 'is_wp_error' )->andReturn( false );

		$wpdb->shouldReceive( 'update' )->once()->andReturn( false );

		$result  = null;
		$stopped = $this->stops_with_error(
			function () use ( $method, $scrubber, $config, &$result ) {
				$result = $method->invokeArgs( $scrubber, [ 123, $config, 'post' ] );
			},
			$stops ? '/Database error on wp_posts: Unknown column post_titel/' : ''
		);

		$this->assertSame( $stops, $stopped );
		$this->assertSame( $stops ? null : true, $result );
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
	 * Test case for the `scrub_object_by_type` method.
	 * Tests the `post` type.
	 */
	public function test_scrub_object_by_type_post() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_object_by_type' );
		$_config  = [
			'fields'      => [
				[
					'name'   => 'post_title',
					'action' => 'replace',
					'value'  => 'Lorem Ipsum',
				],
			],
			'meta_fields' => [
				[
					'name'   => 'meta_field',
					'action' => 'replace',
					'value'  => 'foobar',
				],
			],
		];

		$wpdb           = Mockery::mock( 'WPDB' );
		$wpdb->posts    = 'wp_posts';
		$wpdb->postmeta = 'wp_postmeta';

		WP_Mock::userFunction( 'is_wp_error' )
			->atLeast()
			->once()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_posts',
				[ 'post_title' => 'Lorem Ipsum' ],
				[ 'ID' => 123 ]
			);

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_postmeta',
				[ 'meta_value' => 'foobar' ],
				[
					'post_id'  => 123,
					'meta_key' => 'meta_field',
				]
			);

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'post' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}

	/**
	 * Test case for the `scrub_object_by_type` method.
	 * Tests the `term` type.
	 */
	public function test_scrub_object_by_type_term() {
		global $wpdb;

		$scrubber = new JSONScrubber( new stdClass(), false );
		$method   = $this->getInaccessibleMethod( $scrubber, 'scrub_object_by_type' );
		$_config  = [
			'name'   => 'text_tax',
			'fields' => [
				[
					'name'   => 'slug',
					'action' => 'replace',
					'value'  => 'foobar',
				],
				[
					'name'   => 'description',
					'action' => 'replace',
					'value'  => 'Lorem Ipsum',
				],
			],
		];

		$wpdb                = Mockery::mock( 'WPDB' );
		$wpdb->terms         = 'wp_terms';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';

		WP_Mock::userFunction( 'is_wp_error' )
			->twice()
			->andReturn( false );

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_term_taxonomy',
				[ 'description' => 'Lorem Ipsum' ],
				[
					'term_id'  => 123,
					'taxonomy' => 'text_tax',
				],
			);

		$wpdb->shouldReceive( 'update' )
			->once()
			->with(
				'wp_terms',
				[ 'slug' => 'foobar' ],
				[ 'term_id' => 123 ],
			);

		$config = json_decode( json_encode( $_config ) );
		$result = $method->invokeArgs( $scrubber, [ 123, $config, 'term' ] );

		$this->assertTrue( $result );
		$this->assertConditionsMet();
	}
}
