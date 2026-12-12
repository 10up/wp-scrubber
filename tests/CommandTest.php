<?php
/**
 * PHPUnit tests for the TenUpWPScrubber\Command class.
 */

use TenUpWPScrubber\Command;
use WP_Mock\Tools\TestCase;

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
	 * Test that the config path comes from the --config value.
	 */
	public function test_get_config_path_resolves_config_value() {
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $value ) {
				return rtrim( $value, '/' ) . '/';
			}
		);

		$command = new Command();
		$method  = new ReflectionMethod( $command, 'get_config_path' );
		$method->setAccessible( true );

		$this->assertSame( WP_CONTENT_DIR . '/wp-scrubber.json', $method->invoke( $command, [] ) );
		$this->assertSame( WP_CONTENT_DIR . '/rules.json', $method->invoke( $command, [ 'config' => 'rules.json' ] ) );
		$this->assertSame( WP_CONTENT_DIR . '/rules/site.json', $method->invoke( $command, [ 'config' => 'rules/site.json' ] ) );
		$this->assertSame( '/etc/scrubber/rules.json', $method->invoke( $command, [ 'config' => '/etc/scrubber/rules.json' ] ) );
		$this->assertSame( '/srv/my%20site/rules.json', $method->invoke( $command, [ 'config' => ' /srv/my%20site/rules.json ' ] ) );
	}
}
