<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Listeners\SystemListener;
use WP_Theme;

final class SystemListenerTest extends ListenerTestCase {
	/** @var array<string, array<string, string>> */
	private array $plugins = [
		'woocommerce/woocommerce.php' => [ 'Name' => 'WooCommerce', 'Version' => '9.4.0' ],
	];

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wp_version'] = '6.8.3';
		Functions\when( 'get_plugins' )->alias( fn () => $this->plugins );
		Functions\when( 'get_plugin_data' )->justReturn( [ 'Name' => 'WooCommerce', 'Version' => '9.5.1' ] );
		$this->listen( SystemListener::class );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_version'] );
		parent::tearDown();
	}

	public function test_logs_plugin_activation_and_theme_switch(): void {
		$this->fire( 'activated_plugin', 'woocommerce/woocommerce.php', false );
		$this->fire( 'switch_theme', 'Netivo', new WP_Theme( 'netivo-theme', [ 'Name' => 'Netivo' ] ), new WP_Theme( 'twentytwentyfive' ) );

		self::assertSame( [ 'plugin_activated', 'theme_switched' ], $this->sink->actions() );
	}

	public function test_logs_file_edited_in_admin_without_exposing_file_contents(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$post_backup = $_POST;

		try {
			$_POST = [
				'file'       => 'functions.php',
				'theme'      => 'netivo-theme',
				'newcontent' => '<?php secret_payload();',
			];

			$this->fire( 'wp_ajax_edit-theme-plugin-file' );

			$event = $this->last();
			self::assertSame( 'file_edited_in_admin', $event['action'] );
			self::assertSame( 'critical', $event['severity'] );
			self::assertSame( 'file', $event['entity']['type'] );
			self::assertSame( 'functions.php', $event['entity']['title'] );
			self::assertSame( 'netivo-theme', $event['entity']['slug'] );
			self::assertSame( 'theme', $event['metadata']['editor_type'] );
			self::assertArrayNotHasKey( 'changes', $event );
			self::assertArrayNotHasKey( 'newcontent', $event['metadata'] );
		} finally {
			$_POST = $post_backup;
		}
	}

	public function test_ignores_file_editor_ajax_for_unauthorized_users(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$post_backup = $_POST;

		try {
			$_POST = [
				'file'   => 'plugin.php',
				'plugin' => 'sample/plugin.php',
			];

			$this->fire( 'wp_ajax_edit-theme-plugin-file' );

		self::assertSame( [], $this->sink->events );
		} finally {
			$_POST = $post_backup;
		}
	}

	public function test_logs_wordpress_database_upgrade(): void {
		$this->fire( 'wp_upgrade', 58975, 57155 );

		$event = $this->last();
		self::assertSame( 'system', $event['category'] );
		self::assertSame( 'db_upgraded', $event['action'] );
		self::assertSame( 'info', $event['severity'] );
		self::assertSame( [ 'type' => 'database', 'title' => 'WordPress Database' ], $event['entity'] );
		self::assertSame( [ 'db_version' => [ 'old' => '57155', 'new' => '58975' ] ], $event['changes'] );
	}
}
