<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Listeners\SystemListener;
use Plugin_Upgrader;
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

	public function test_logs_zip_overwrite_as_update_and_captures_install_source(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->fire( 'upgrader_pre_download', false, '/tmp/woocommerce-9.5.0.zip' );
		$this->fire( 'upgrader_pre_install', true, [ 'action' => 'install', 'type' => 'plugin' ] );

		$upgrader                  = new Plugin_Upgrader();
		$upgrader->new_plugin_data = [ 'Name' => 'WooCommerce', 'Version' => '9.5.0' ];
		$upgrader->result          = [ 'destination_name' => 'woocommerce' ];
		$this->fire( 'upgrader_process_complete', $upgrader, [ 'type' => 'plugin', 'action' => 'install' ] );

		$overwrite = $this->last();
		self::assertSame( 'plugin_updated', $overwrite['action'] );
		self::assertSame( [ 'version' => [ 'old' => '9.4.0', 'new' => '9.5.0' ] ], $overwrite['changes'] );
		self::assertSame( 'upload', $overwrite['metadata']['source'] );

		$this->fire( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/plugin/akismet.5.3.zip' );
		$fresh                  = new Plugin_Upgrader();
		$fresh->new_plugin_data = [ 'Name' => 'Akismet', 'Version' => '5.3' ];
		$fresh->result          = [ 'destination_name' => 'akismet' ];
		$this->fire( 'upgrader_process_complete', $fresh, [ 'type' => 'plugin', 'action' => 'install' ] );

		self::assertSame( 'plugin_installed', $this->last()['action'] );
		self::assertSame( 'wporg', $this->last()['metadata']['source'] );
	}

	public function test_logs_customizer_saved_setting_ids_without_values(): void {
		$manager = new class() {
			/** @return array<string, string> */
			public function unsanitized_post_values(): array {
				return [
					'blogname'   => 'Secret Draft Title',
					'custom_css' => 'body { color: red; }',
				];
			}
		};

		$this->fire( 'customize_save_after', $manager );

		$event = $this->last();
		self::assertSame( 'settings', $event['category'] );
		self::assertSame( 'customizer_saved', $event['action'] );
		self::assertSame( [ 'blogname', 'custom_css' ], $event['metadata']['setting_ids'] );
		self::assertStringNotContainsString( 'Secret Draft Title', (string) json_encode( $event ) );
	}

	public function test_skips_failed_install_and_unchanged_version_updates(): void {
		$failed                  = new \Plugin_Upgrader();
		$failed->new_plugin_data = [ 'Name' => 'Broken', 'Version' => '1.0' ];
		$failed->result          = new \WP_Error( 'download_failed', 'Download failed' );
		$this->fire( 'upgrader_process_complete', $failed, [ 'type' => 'plugin', 'action' => 'install' ] );

		$same                  = new \Plugin_Upgrader();
		$same->new_plugin_data = [ 'Name' => 'Same', 'Version' => '2.0' ];
		$same->result          = [ 'destination_name' => 'same' ];
		$this->fire( 'upgrader_pre_install', true, [ 'plugin' => 'same/same.php' ] );
		Functions\when( 'get_plugins' )->justReturn( [ 'same/same.php' => [ 'Name' => 'Same', 'Version' => '2.0' ] ] );
		$this->fire( 'upgrader_process_complete', $same, [ 'type' => 'plugin', 'action' => 'update', 'plugins' => [ 'same/same.php' ] ] );

		self::assertSame( [], $this->sink->events );
	}
}
