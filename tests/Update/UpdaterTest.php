<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Update;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Plugin;
use Netivo\ActionLoggerMU\Tests\TestCase;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\DeliveryResult;
use Netivo\ActionLoggerMU\Transport\Queue;
use Netivo\ActionLoggerMU\Update\ReleaseClient;
use Netivo\ActionLoggerMU\Update\Updater;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class UpdaterTest extends TestCase {
	/**
	 * Directories created on disk for a test, removed again in tearDown().
	 *
	 * @var string[]
	 */
	private array $temp_dirs = [];

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( true );
		Functions\when( 'add_option' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( static fn ( string $url, int $component = -1 ) => parse_url( $url, $component ) );
		unset( $GLOBALS['wp_version'] );
	}

	protected function tearDown(): void {
		foreach ( $this->temp_dirs as $dir ) {
			$this->delete_tree( $dir );
		}
		$this->temp_dirs = [];
		parent::tearDown();
	}

	public function test_check_uses_the_cache_unless_forced(): void {
		$config   = Config::from_array( [] );
		$client   = Mockery::mock( Client::class );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[ 'version' => '9.9.9', 'tag' => 'v9.9.9', 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => '' ]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$updater = new Updater( $config, $client, $releases );

		$first  = $updater->check();
		Functions\when( 'get_transient' )->justReturn( $first );
		$second = $updater->check();

		self::assertTrue( $first['update_available'] );
		self::assertSame( '9.9.9', $second['latest_version'] );
	}

	/**
	 * Regression: the request that applied an update re-cached the check with
	 * the old Plugin::VERSION still in memory, so after reloading, the new
	 * version was shown alongside "update available: <same version>".
	 */
	public function test_cached_check_is_re_evaluated_against_the_running_version(): void {
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->never();

		Functions\when( 'get_transient' )->justReturn(
			[
				'checked_at'       => time(),
				'current_version'  => '0.0.1',
				'latest_version'   => Plugin::VERSION,
				'update_available' => true,
				'release'          => [ 'version' => Plugin::VERSION, 'tag' => 'v' . Plugin::VERSION, 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => '' ],
			]
		);

		$result = ( new Updater( Config::from_array( [] ), Mockery::mock( Client::class ), $releases ) )->check();

		self::assertFalse( $result['update_available'] );
		self::assertSame( Plugin::VERSION, $result['current_version'] );
		self::assertSame( Plugin::VERSION, $result['latest_version'] );
	}

	public function test_check_reports_no_update_when_already_current(): void {
		$config   = Config::from_array( [] );
		$client   = Mockery::mock( Client::class );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[ 'version' => Plugin::VERSION, 'tag' => 'v' . Plugin::VERSION, 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => '' ]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$result = ( new Updater( $config, $client, $releases ) )->check( true );

		self::assertFalse( $result['update_available'] );
	}

	public function test_apply_reports_failure_when_no_update_is_available(): void {
		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[ 'version' => Plugin::VERSION, 'tag' => 'v' . Plugin::VERSION, 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => '' ]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->withArgs(
			static function ( array $events ): bool {
				return 'mu_plugin_update_failed' === $events[0]['action'] && 'warning' === $events[0]['severity'];
			}
		)->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$result = ( new Updater( $config, $client, $releases ) )->apply();

		self::assertFalse( $result['success'] );
		self::assertSame( 'No newer release is available.', $result['error'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_apply_swaps_the_plugin_directory_and_loader_file(): void {
		$current_dir    = $this->make_temp_dir( 'current' );
		$plugin_dir     = $current_dir . '/netivo-action-logger-mu';
		$loader_file    = $current_dir . '/netivo-action-logger-mu-loader.php';
		mkdir( $plugin_dir );
		file_put_contents( $plugin_dir . '/netivo-action-logger-mu.php', 'old-bootstrap' );
		file_put_contents( $loader_file, 'old-loader' );

		define( 'NETIVO_ACTION_LOGGER_MU_DIR', $plugin_dir );
		define( 'NETIVO_ACTION_LOGGER_MU_LOADER_FILE', $loader_file );

		$extracted = $this->make_temp_dir( 'extracted' );
		mkdir( $extracted . '/netivo-action-logger-mu' );
		file_put_contents( $extracted . '/netivo-action-logger-mu/netivo-action-logger-mu.php', 'new-bootstrap' );
		file_put_contents( $extracted . '/netivo-action-logger-mu-loader.php', 'new-loader' );
		file_put_contents( $extracted . '/unused.zip', 'zip' );

		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[ 'version' => '9.9.9', 'tag' => 'v9.9.9', 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => 'https://github.com/netivo/releases/v9.9.9', 'sha256' => hash( 'sha256', 'zip' ) ]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->withArgs(
			static function ( array $events ): bool {
				return 'mu_plugin_updated' === $events[0]['action']
					&& 'warning' === $events[0]['severity']
					&& '9.9.9' === $events[0]['changes']['version']['new'];
			}
		)->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$updater = new UpdaterUsingFixedExtraction( $config, $client, $releases, $extracted );
		$result  = $updater->apply();

		self::assertTrue( $result['success'] );
		self::assertSame( '9.9.9', $result['new_version'] );
		self::assertSame( 'new-bootstrap', file_get_contents( $plugin_dir . '/netivo-action-logger-mu.php' ) );
		self::assertSame( 'new-loader', file_get_contents( $loader_file ) );
		self::assertFileDoesNotExist( $extracted );
	}

	public function test_apply_fails_and_never_extracts_when_the_checksum_does_not_match(): void {
		$zip_dir  = $this->make_temp_dir( 'zip' );
		$zip_path = $zip_dir . '/release.zip';
		file_put_contents( $zip_path, 'zip-bytes' );

		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[
				'version'      => '9.9.9',
				'tag'          => 'v9.9.9',
				'zip_url'      => 'https://github.com/netivo/a.zip',
				'html_url'     => '',
				'checksum_url' => 'https://github.com/netivo/a.zip.sha256',
			]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		// A well-formed but wrong digest: real content hashes to something else.
		Functions\when( 'wp_remote_get' )->justReturn( [ 'body' => str_repeat( '0', 64 ) ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->withArgs(
			static function ( array $events ): bool {
				return 'mu_plugin_update_failed' === $events[0]['action'] && 'critical' === $events[0]['severity'];
			}
		)->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$updater = new UpdaterUsingFixedDownload( $config, $client, $releases, $zip_path );
		$result  = $updater->apply();

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'checksum', $result['error'] );
		self::assertFalse( $updater->extract_was_called, 'extract() must not run once checksum verification fails.' );
	}

	public function test_apply_proceeds_past_verification_when_the_checksum_matches(): void {
		$zip_dir  = $this->make_temp_dir( 'zip' );
		$zip_path = $zip_dir . '/release.zip';
		file_put_contents( $zip_path, 'zip-bytes' );
		$digest = hash_file( 'sha256', $zip_path );

		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[
				'version'      => '9.9.9',
				'tag'          => 'v9.9.9',
				'zip_url'      => 'https://github.com/netivo/a.zip',
				'html_url'     => '',
				'checksum_url' => 'https://github.com/netivo/a.zip.sha256',
			]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		Functions\when( 'wp_remote_get' )->justReturn( [ 'body' => $digest ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		// extract() throws by default once reached (no real zip), so a failure
		// here (rather than the checksum error) proves verification passed.
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->withArgs(
			static function ( array $events ): bool {
				return 'mu_plugin_update_failed' === $events[0]['action'] && 'critical' === $events[0]['severity'];
			}
		)->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$updater = new UpdaterUsingFixedDownload( $config, $client, $releases, $zip_path );
		$updater->apply();

		self::assertTrue( $updater->extract_was_called, 'extract() must run once checksum verification passes.' );
	}

	public function test_apply_verifies_checksum_directly_from_manifest_sha256(): void {
		$zip_dir  = $this->make_temp_dir( 'zip-sha' );
		$zip_path = $zip_dir . '/release.zip';
		file_put_contents( $zip_path, 'direct-sha256-bytes' );
		$digest = hash_file( 'sha256', $zip_path );

		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[
				'version'  => '9.9.9',
				'tag'      => 'v9.9.9',
				'zip_url'  => 'https://github.com/netivo/a.zip',
				'html_url' => '',
				'sha256'   => $digest,
			]
		);

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$updater = new UpdaterUsingFixedDownload( $config, $client, $releases, $zip_path );
		$updater->apply();

		self::assertTrue( $updater->extract_was_called, 'extract() must run directly when manifest sha256 matches.' );
	}

	/**
	 * Regression: staging in get_temp_dir() made swap()'s rename() fail with
	 * "Invalid cross-device link" on hosts where /tmp is a separate mount.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_extract_stages_next_to_the_plugin_directory_not_in_the_temp_dir(): void {
		$mu_plugins = $this->make_temp_dir( 'mu-plugins' );
		define( 'NETIVO_ACTION_LOGGER_MU_DIR', $mu_plugins . '/netivo-action-logger-mu' );

		Functions\when( 'WP_Filesystem' )->justReturn( true );
		Functions\when( 'wp_generate_password' )->justReturn( 'abc123def456' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn ( string $dir ): bool => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		Functions\expect( 'get_temp_dir' )->never();
		Functions\when( 'unzip_file' )->justReturn( true );

		$destination = ( new UpdaterExposingExtract( Config::from_array( [] ), Mockery::mock( Client::class ), Mockery::mock( ReleaseClient::class ) ) )->run_extract( '/irrelevant.zip' );

		self::assertSame( $mu_plugins . '/.netivo-action-logger-mu-update-abc123def456', $destination );
		self::assertDirectoryExists( $destination );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_extract_removes_the_staging_directory_when_unzipping_fails(): void {
		$mu_plugins = $this->make_temp_dir( 'mu-plugins' );
		define( 'NETIVO_ACTION_LOGGER_MU_DIR', $mu_plugins . '/netivo-action-logger-mu' );

		Functions\when( 'WP_Filesystem' )->justReturn( true );
		Functions\when( 'wp_generate_password' )->justReturn( 'abc123def456' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn ( string $dir ): bool => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		Functions\when( 'unzip_file' )->justReturn( new \WP_Error( 'incompatible_archive', 'Incompatible Archive.' ) );

		$updater = new UpdaterExposingExtract( Config::from_array( [] ), Mockery::mock( Client::class ), Mockery::mock( ReleaseClient::class ) );

		try {
			$updater->run_extract( '/irrelevant.zip' );
			self::fail( 'extract() must throw when unzip_file() fails.' );
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'Incompatible Archive.', $e->getMessage() );
		}

		self::assertDirectoryDoesNotExist( $mu_plugins . '/.netivo-action-logger-mu-update-abc123def456' );
	}

	/**
	 * Runs apply() against a fixed local zip and a mocked release, returning the result and the double.
	 *
	 * @param array<string, mixed> $release Release metadata (merged over safe defaults).
	 * @param Config|null          $config  Config override.
	 * @param Client|null          $client  Client override.
	 * @param Queue|null           $queue   Queue override.
	 *
	 * @return array{0: array<string, mixed>, 1: UpdaterUsingFixedDownload}
	 */
	private function run_apply( array $release, ?Config $config = null, ?Client $client = null, ?Queue $queue = null ): array {
		$zip_dir  = $this->make_temp_dir( 'zip-run' );
		$zip_path = $zip_dir . '/release.zip';
		file_put_contents( $zip_path, 'zip-bytes' );

		$release = array_merge(
			[
				'version'  => '9.9.9',
				'tag'      => 'v9.9.9',
				'zip_url'  => 'https://github.com/netivo/a.zip',
				'html_url' => '',
				'sha256'   => hash( 'sha256', 'zip-bytes' ),
			],
			$release
		);

		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->andReturn( $release );

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		if ( null === $client ) {
			$client = Mockery::mock( Client::class );
			$client->shouldReceive( 'send' )->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );
		}

		$updater = new UpdaterUsingFixedDownload( $config ?? Config::from_array( [] ), $client, $releases, $zip_path, $queue );

		return [ $updater->apply(), $updater ];
	}

	public function test_apply_fails_closed_when_release_has_no_checksum(): void {
		[ $result, $updater ] = $this->run_apply( [ 'sha256' => null, 'checksum_url' => null ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'checksum', $result['error'] );
		self::assertFalse( $updater->extract_was_called );
	}

	public function test_apply_rejects_http_zip_url(): void {
		[ $result, $updater ] = $this->run_apply( [ 'zip_url' => 'http://github.com/netivo/a.zip' ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'untrusted', $result['error'] );
		self::assertFalse( $updater->extract_was_called );
	}

	public function test_apply_rejects_unlisted_host(): void {
		[ $result ] = $this->run_apply( [ 'zip_url' => 'https://evil.example.net/a.zip' ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'untrusted', $result['error'] );
	}

	public function test_apply_rejects_unlisted_checksum_host(): void {
		[ $result ] = $this->run_apply( [ 'sha256' => null, 'checksum_url' => 'https://evil.example.net/a.zip.sha256' ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'untrusted', $result['error'] );
	}

	public function test_apply_allows_the_update_url_host(): void {
		[ $result, $updater ] = $this->run_apply(
			[ 'zip_url' => 'https://cdn.example.org/a.zip' ],
			Config::from_array( [ 'update_url' => 'https://cdn.example.org' ] )
		);

		self::assertFalse( $result['success'], 'The extract() double throws, so the run still ends in failure.' );
		self::assertTrue( $updater->extract_was_called );
	}

	public function test_apply_is_refused_without_the_update_plugins_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		[ $result, $updater ] = $this->run_apply( [] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'not allowed', $result['error'] );
		self::assertFalse( $updater->extract_was_called );
	}

	public function test_apply_is_refused_when_file_mods_are_disallowed(): void {
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		[ $result ] = $this->run_apply( [] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'not allowed', $result['error'] );
	}

	public function test_apply_is_refused_on_multisite_for_non_super_admins(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( false );

		[ $result ] = $this->run_apply( [] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'not allowed', $result['error'] );
	}

	public function test_apply_is_allowed_on_multisite_for_super_admins(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( true );

		[ , $updater ] = $this->run_apply( [] );

		self::assertTrue( $updater->extract_was_called );
	}

	public function test_can_apply_remote_checks_active_config_and_file_mods(): void {
		$active = Config::from_array( [ 'api_url' => 'https://logger.example', 'api_key' => 'nt_live_0123456789abcdef0123456789abcdef' ] );
		$disabled = Config::from_array( [ 'api_url' => 'https://logger.example', 'api_key' => 'nt_live_0123456789abcdef0123456789abcdef', 'remote_update' => false ] );
		$releases = Mockery::mock( ReleaseClient::class );
		$client   = Mockery::mock( Client::class );

		self::assertTrue( ( new Updater( $active, $client, $releases ) )->can_apply_remote() );
		self::assertFalse( ( new Updater( $disabled, $client, $releases ) )->can_apply_remote() );

		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );
		self::assertFalse( ( new Updater( $active, $client, $releases ) )->can_apply_remote() );
	}

	public function test_apply_remote_records_dashboard_actor_and_refuses_when_locked(): void {
		$config   = Config::from_array( [ 'api_url' => 'https://logger.example', 'api_key' => 'nt_live_0123456789abcdef0123456789abcdef' ] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->andReturn( null );

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'add_option' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( time() );

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->withArgs(
			static function ( array $events ): bool {
				return 'admin@netivo.pl' === $events[0]['actor']['email']
					&& 'remote_panel' === $events[0]['metadata']['trigger'];
			}
		)->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$result = ( new Updater( $config, $client, $releases ) )->apply_remote( 'admin@netivo.pl' );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'already in progress', $result['error'] );
	}

	public function test_apply_refuses_a_release_requiring_a_newer_php(): void {
		[ $result, $updater ] = $this->run_apply( [ 'requires_php' => '99.0' ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'requires PHP 99.0', $result['error'] );
		self::assertFalse( $updater->extract_was_called );
	}

	public function test_apply_refuses_a_release_requiring_a_newer_wordpress(): void {
		$GLOBALS['wp_version'] = '5.0';

		[ $result, $updater ] = $this->run_apply( [ 'requires_wp' => '6.3' ] );

		self::assertFalse( $result['success'] );
		self::assertStringContainsString( 'requires WordPress 6.3', $result['error'] );
		self::assertFalse( $updater->extract_was_called );
	}

	public function test_apply_queues_the_outcome_event_when_delivery_fails(): void {
		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->andReturn( new DeliveryResult( DeliveryResult::RETRY, 503, 'HTTP 503' ) );
		$queue = Mockery::mock( Queue::class );
		$queue->shouldReceive( 'push' )->once()->withArgs(
			static fn ( array $events, string $error ): bool => 'mu_plugin_update_failed' === $events[0]['action'] && 'HTTP 503' === $error
		)->andReturn( 1 );

		$this->run_apply( [ 'sha256' => null, 'checksum_url' => null ], null, $client, $queue );
	}

	public function test_apply_does_not_queue_when_delivery_succeeds(): void {
		$queue = Mockery::mock( Queue::class );
		$queue->shouldNotReceive( 'push' );

		$this->run_apply( [ 'sha256' => null, 'checksum_url' => null ], null, null, $queue );
	}

	public function test_signature_is_skipped_when_no_key_is_configured(): void {
		$zip = $this->make_temp_dir( 'sig' ) . '/z.zip';
		file_put_contents( $zip, 'zip-bytes' );

		( new UpdaterExposingExtract( Config::from_array( [] ), Mockery::mock( Client::class ), Mockery::mock( ReleaseClient::class ) ) )->run_verify_signature( $zip, null, null );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Builds a key pair and a zip, defines the signing-key constant, and returns pieces for the signature tests.
	 *
	 * @return array{0: UpdaterExposingExtract, 1: string, 2: string}
	 */
	private function signing_fixture(): array {
		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			$this->markTestSkipped( 'The sodium extension is not available.' );
		}

		$pair = sodium_crypto_sign_keypair();
		define( 'NETIVO_ACTION_LOGGER_MU_SIGNING_KEY', base64_encode( sodium_crypto_sign_publickey( $pair ) ) );
		$zip = $this->make_temp_dir( 'sig' ) . '/z.zip';
		file_put_contents( $zip, 'zip-bytes' );
		$signature = base64_encode( sodium_crypto_sign_detached( 'zip-bytes', sodium_crypto_sign_secretkey( $pair ) ) );

		return [
			new UpdaterExposingExtract( Config::from_array( [] ), Mockery::mock( Client::class ), Mockery::mock( ReleaseClient::class ) ),
			$zip,
			$signature,
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_valid_signature_passes(): void {
		[ $updater, $zip, $signature ] = $this->signing_fixture();

		$updater->run_verify_signature( $zip, $signature, null );

		$this->addToAssertionCount( 1 );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signature_is_required_when_a_key_is_configured(): void {
		[ $updater, $zip ] = $this->signing_fixture();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'not signed' );
		$updater->run_verify_signature( $zip, null, null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signature_over_other_bytes_is_rejected(): void {
		[ $updater, $zip, $signature ] = $this->signing_fixture();
		file_put_contents( $zip, 'tampered' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'invalid' );
		$updater->run_verify_signature( $zip, $signature, null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_malformed_signature_is_rejected(): void {
		[ $updater, $zip ] = $this->signing_fixture();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'malformed' );
		$updater->run_verify_signature( $zip, base64_encode( 'short' ), null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signature_is_fetched_from_the_sig_asset(): void {
		[ $updater, $zip, $signature ] = $this->signing_fixture();
		Functions\expect( 'wp_remote_get' )
			->once()
			->with( 'https://github.com/netivo/a.zip.sig', \Mockery::type( 'array' ) )
			->andReturn( [ 'body' => $signature . "\n" ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );

		$updater->run_verify_signature( $zip, null, 'https://github.com/netivo/a.zip.sig' );
	}

	public function test_fetch_trusted_remote_rejects_untrusted_redirect_target(): void {
		$updater = new UpdaterExposingExtract( Config::from_array( [] ), Mockery::mock( Client::class ), Mockery::mock( ReleaseClient::class ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_remote_get' )->justReturn(
			[
				'response' => [ 'code' => 302 ],
				'headers'  => [ 'location' => 'https://evil.example/payload.zip' ],
				'body'     => '',
			]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 302 );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( 'https://evil.example/payload.zip' );

		$result = $updater->run_fetch_trusted_remote( 'https://github.com/netivo/a.zip' );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'untrusted_redirect', $result->get_error_code() );
	}

	public function test_check_rejects_downgrade_versions_and_uses_site_transients_on_multisite(): void {
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[
				'version'  => '0.0.1',
				'tag'      => 'v0.0.1',
				'zip_url'  => 'https://github.com/netivo/a.zip',
				'html_url' => 'https://github.com/netivo/r',
			]
		);
		$releases->shouldReceive( 'last_error' )->once()->andReturn( '' );

		$check_transient = (string) ( new \ReflectionClassConstant( Updater::class, 'CHECK_TRANSIENT' ) )->getValue();
		$check_interval  = (int) ( new \ReflectionClassConstant( Updater::class, 'CHECK_INTERVAL' ) )->getValue();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\expect( 'get_site_transient' )->once()->with( $check_transient )->andReturn( false );
		Functions\expect( 'set_site_transient' )->once()->with( $check_transient, \Mockery::type( 'array' ), $check_interval );

		$updater = new Updater( Config::from_array( [] ), Mockery::mock( Client::class ), $releases );
		$result  = $updater->check( false );

		self::assertFalse( $result['update_available'] );
		self::assertSame( '0.0.1', $result['latest_version'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_apply_on_multisite_uses_site_options_for_lock_and_deletes_site_transient(): void {
		$mu_dir      = $this->make_temp_dir( 'ms-mu-plugins' );
		$plugin_dir  = $mu_dir . '/netivo-action-logger-mu';
		$loader_file = $mu_dir . '/netivo-action-logger-mu-loader.php';
		$extracted   = $this->make_temp_dir( 'ms-extracted' );
		mkdir( $plugin_dir, 0777, true );
		file_put_contents( $plugin_dir . '/netivo-action-logger-mu.php', 'old-bootstrap' );
		file_put_contents( $loader_file, 'old-loader' );

		define( 'NETIVO_ACTION_LOGGER_MU_DIR', $plugin_dir );
		define( 'NETIVO_ACTION_LOGGER_MU_LOADER_FILE', $loader_file );

		mkdir( $extracted . '/netivo-action-logger-mu', 0777, true );
		file_put_contents( $extracted . '/netivo-action-logger-mu/netivo-action-logger-mu.php', 'new-bootstrap' );
		file_put_contents( $extracted . '/netivo-action-logger-mu-loader.php', 'new-loader' );
		file_put_contents( $extracted . '/unused.zip', 'zip' );

		$config   = Config::from_array( [] );
		$releases = Mockery::mock( ReleaseClient::class );
		$releases->shouldReceive( 'last_error' )->andReturn( '' );
		$releases->shouldReceive( 'latest_release' )->once()->andReturn(
			[ 'version' => '9.9.9', 'tag' => 'v9.9.9', 'zip_url' => 'https://github.com/netivo/a.zip', 'html_url' => 'https://github.com/netivo/releases/v9.9.9', 'sha256' => hash( 'sha256', 'zip' ) ]
		);

		$check_transient = (string) ( new \ReflectionClassConstant( Updater::class, 'CHECK_TRANSIENT' ) )->getValue();
		$update_lock     = (string) ( new \ReflectionClassConstant( Updater::class, 'UPDATE_LOCK' ) )->getValue();

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( true );
		Functions\when( 'get_site_transient' )->justReturn( false );
		Functions\when( 'set_site_transient' )->justReturn( true );
		Functions\expect( 'add_site_option' )->once()->with( $update_lock, \Mockery::type( 'int' ) )->andReturn( true );
		Functions\expect( 'delete_site_transient' )->once()->with( $check_transient )->andReturn( true );
		Functions\expect( 'delete_site_option' )->once()->with( $update_lock )->andReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User() );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'send' )->once()->andReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$updater = new UpdaterUsingFixedExtraction( $config, $client, $releases, $extracted );
		$result  = $updater->apply();

		self::assertTrue( $result['success'] );
	}

	/**
	 * Creates a fresh temporary directory, tracked for removal in tearDown().
	 *
	 * @param string $suffix Distinguishes directories within one test.
	 *
	 * @return string
	 */
	private function make_temp_dir( string $suffix ): string {
		$dir = sys_get_temp_dir() . '/nt-al-mu-test-' . $suffix . '-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		$this->temp_dirs[] = $dir;

		return $dir;
	}

	/**
	 * Recursively removes a directory, if it still exists.
	 *
	 * @param string $dir Directory to remove.
	 *
	 * @return void
	 */
	private function delete_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		foreach ( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) as $item ) {
			$path = $dir . '/' . $item;
			is_dir( $path ) ? $this->delete_tree( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}
}

/**
 * Test double that skips the real download/unzip and hands apply() a
 * ready-made extracted directory instead, so the swap/rollback logic runs
 * against real files on disk without touching the network or WP_Filesystem.
 */
final class UpdaterUsingFixedExtraction extends Updater {
	/**
	 * @param Config        $config              Module configuration.
	 * @param Client        $client              Ingestion API client.
	 * @param ReleaseClient $releases             Release lookup.
	 * @param string        $fixed_extracted_dir Directory apply() should treat as the unzip result.
	 */
	public function __construct(
		Config $config,
		Client $client,
		ReleaseClient $releases,
		private readonly string $fixed_extracted_dir
	) {
		parent::__construct( $config, $client, $releases );
	}

	protected function download( string $url ): string {
		unset( $url );

		return $this->fixed_extracted_dir . '/unused.zip';
	}

	protected function extract( string $zip_file ): string {
		unset( $zip_file );

		return $this->fixed_extracted_dir;
	}
}

/**
 * Test double exposing the real extract() so its staging location can be asserted.
 */
final class UpdaterExposingExtract extends Updater {
	public function run_verify_signature( string $zip_file, ?string $signature, ?string $signature_url ): void {
		$this->verify_signature( $zip_file, $signature, $signature_url );
	}

	public function run_extract( string $zip_file ): string {
		return $this->extract( $zip_file );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run_fetch_trusted_remote( string $url ): array|\WP_Error {
		return $this->fetch_trusted_remote( $url, 10 );
	}
}

/**
 * Test double that hands apply() a real, fixed file as the "download"
 * result, so verify_checksum() can hash real bytes, and records whether
 * extract() was reached afterward.
 */
final class UpdaterUsingFixedDownload extends Updater {
	public bool $extract_was_called = false;

	/**
	 * @param Config        $config         Module configuration.
	 * @param Client        $client         Ingestion API client.
	 * @param ReleaseClient $releases       Release lookup.
	 * @param string        $fixed_zip_path Real file on disk apply() should treat as the downloaded zip.
	 * @param Queue|null    $queue          Fallback queue.
	 */
	public function __construct(
		Config $config,
		Client $client,
		ReleaseClient $releases,
		private readonly string $fixed_zip_path,
		?Queue $queue = null
	) {
		parent::__construct( $config, $client, $releases, $queue );
	}

	protected function download( string $url ): string {
		unset( $url );

		return $this->fixed_zip_path;
	}

	protected function extract( string $zip_file ): string {
		unset( $zip_file );
		$this->extract_was_called = true;

		throw new \RuntimeException( 'stop before the real unzip_file()/swap() machinery; this test only exercises verify_checksum().' );
	}
}
