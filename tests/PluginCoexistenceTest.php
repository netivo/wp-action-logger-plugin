<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Plugin;
use Netivo\ActionLoggerMU\Transport\ErrorQueue;
use Netivo\ActionLoggerMU\Transport\Queue;
use wpdb;

final class PluginCoexistenceTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Plugin::reset_active_runtime();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		$GLOBALS['wpdb'] = new wpdb();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias(
			static fn ( string $name ) => in_array( $name, [ Queue::VERSION_OPTION, ErrorQueue::VERSION_OPTION ], true ) ? Queue::DB_VERSION : false
		);
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'register_shutdown_function' )->justReturn( null );
		Functions\when( 'set_error_handler' )->justReturn( null );
		Functions\when( 'set_exception_handler' )->justReturn( null );
	}

	protected function tearDown(): void {
		Plugin::reset_active_runtime();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_inactive_plugin_does_not_mark_runtime_active(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );

		new Plugin();

		self::assertFalse( Plugin::is_active_runtime() );
	}
}
