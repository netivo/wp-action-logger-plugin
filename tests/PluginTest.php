<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Plugin;
use Netivo\ActionLoggerMU\Transport\ErrorQueue;
use Netivo\ActionLoggerMU\Transport\Queue;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use wpdb;

final class PluginTest extends TestCase {

	protected function tearDown(): void {
		Plugin::reset_active_runtime();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_does_not_define_mu_active_constant_when_filter_disables_plugin_after_early_handler(): void {
		define( 'NETIVO_ACTION_LOGGER_MU_API_URL', 'https://logger.example.com' );
		define( 'NETIVO_ACTION_LOGGER_MU_API_KEY', 'nt_live_' . str_repeat( 'a', 32 ) );
		$GLOBALS['wpdb'] = new wpdb();

		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->alias(
			static fn ( string $name ) => in_array( $name, [ Queue::VERSION_OPTION, ErrorQueue::VERSION_OPTION ], true ) ? Queue::DB_VERSION : false
		);
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'register_shutdown_function' )->justReturn( null );
		Functions\when( 'set_error_handler' )->justReturn( null );
		Actions\expectAdded( 'plugins_loaded' )->once();
		Actions\expectAdded( 'init' )->once();

		Filters\expectApplied( 'netivo_action_logger_mu_config' )
			->once()
			->andReturnUsing(
				static function ( array $config ): array {
					$config['enabled'] = false;

					return $config;
				}
			);

		$plugin = new Plugin();
		// Early handler set the mutable flag before filters were available, NOT the constant.
		self::assertTrue( Plugin::is_active_runtime() );
		self::assertFalse( defined( 'NETIVO_ACTION_LOGGER_MU_ACTIVE' ) );

		$plugin->boot();
		// After filter disables MU, both flag and constant remain inactive.
		self::assertFalse( Plugin::is_active_runtime() );
		self::assertFalse( defined( 'NETIVO_ACTION_LOGGER_MU_ACTIVE' ) );

		// boot() is idempotent.
		$plugin->boot();
		self::assertNull( $plugin->dispatcher() );
		self::assertNull( $plugin->error_dispatcher() );
	}
}
