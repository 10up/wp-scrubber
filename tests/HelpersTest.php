<?php
/**
 * PHPUnit tests for the TenUpWPScrubber helpers.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;

use function TenUpWPScrubber\Helpers\get_all_revision_ids_from_post_ids;
use function TenUpWPScrubber\Helpers\scrub_sensitive_data;
use function TenUpWPScrubber\Helpers\scrub_users;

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

		$this->assertSame( [ '3' ], get_all_revision_ids_from_post_ids( [ 1, 2 ] ) );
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
}
