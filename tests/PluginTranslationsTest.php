<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Plugin;
use Netivo\ActionLoggerMU\Transport\ErrorQueue;
use Netivo\ActionLoggerMU\Transport\Queue;
use wpdb;

final class PluginTranslationsTest extends TestCase {

	protected function tearDown(): void {
		Plugin::reset_active_runtime();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_boots_init_hook_for_translations_and_has_valid_mo_binary(): void {
		$mo_path = dirname( __DIR__ ) . '/languages/netivo-pl_PL.mo';
		self::assertFileExists( $mo_path );
		self::assertSame( "\xde\x12\x04\x95", substr( (string) file_get_contents( $mo_path ), 0, 4 ) );

		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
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
		Actions\expectAdded( 'init' )->once()->with( [ Plugin::class, 'load_translations' ], 1 );

		$plugin = new Plugin();
		$plugin->boot();

		Functions\when( 'determine_locale' )->justReturn( 'pl_PL' );
		Functions\expect( 'load_textdomain' )
			->once()
			->with( 'netivo', \Mockery::on( static fn ( string $file ): bool => str_ends_with( $file, '/languages/netivo-pl_PL.mo' ) && is_readable( $file ) ) )
			->andReturn( true );

		Plugin::load_translations();

		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		Functions\expect( 'load_textdomain' )->never();

		Plugin::load_translations();
	}
}
