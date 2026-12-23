<?php
/**
 * Unit tests for Remote\CommandExecutor and Remote\CommandRunner.
 *
 * @package Netivo\ActionLoggerMU\Tests
 */

declare(strict_types=1);

namespace Netivo\ActionLoggerMU\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Payload\EventPayload;
use Netivo\ActionLoggerMU\Remote\CommandExecutor;
use Netivo\ActionLoggerMU\Remote\CommandRunner;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\EventSink;
use Netivo\ActionLoggerMU\Update\NonceStore;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

/**
 * Covers remote command execution, guardrails, HMAC verification, and claim/report flow.
 */
class RemoteCommandTest extends TestCase {
	use MockeryPHPUnitIntegration;

	/**
	 * Sets up Brain Monkey before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * Tears down Brain Monkey after each test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Builds a test Config instance.
	 *
	 * @param array<string, mixed> $overrides Config overrides.
	 *
	 * @return Config
	 */
	private function makeConfig( array $overrides = [] ): Config {
		return Config::from_array(
			array_merge(
				[
					'api_url'         => 'https://logger.example',
					'api_key'         => 'nt_live_' . str_repeat( 'a', 32 ),
					'enabled'         => true,
					'remote_update'   => true,
					'remote_commands' => true,
				],
				$overrides
			)
		);
	}

	/**
	 * Tests flush_cache, flush_rewrites, purge_transients, and run_cron execution and audit logging.
	 *
	 * @return void
	 */
	public function test_executes_safe_maintenance_actions_and_records_audit(): void {
		$recorded = [];
		$sink     = Mockery::mock( EventSink::class );
		$sink->shouldReceive( 'dispatch' )->times( 4 )->andReturnUsing(
			static function ( EventPayload $payload ) use ( &$recorded ): void {
				$recorded[] = $payload;
			}
		);

		Functions\when( 'wp_cache_flush' )->justReturn( true );
		Functions\when( 'has_action' )->justReturn( false );
		Functions\when( 'flush_rewrite_rules' )->justReturn( null );
		Functions\when( 'delete_expired_transients' )->justReturn( null );
		Functions\when( 'spawn_cron' )->justReturn( true );

		$executor = new CommandExecutor( $this->makeConfig(), $sink );

		$cache = $executor->execute( 'flush_cache' );
		$this->assertTrue( $cache['success'] );
		$this->assertSame( [ 'object_cache' ], $cache['result']['flushed'] );

		$rewrites = $executor->execute( 'flush_rewrites' );
		$this->assertTrue( $rewrites['success'] );

		$transients = $executor->execute( 'purge_transients' );
		$this->assertTrue( $transients['success'] );

		$cron = $executor->execute( 'run_cron' );
		$this->assertTrue( $cron['success'] );
		$this->assertTrue( $cron['result']['spawned'] );

		$this->assertCount( 4, $recorded );
	}

	/**
	 * Tests update_wp_plugin rejects disabled remote updates and invalid plugin paths.
	 *
	 * @return void
	 */
	public function test_update_wp_plugin_enforces_guardrails(): void {
		$sink = Mockery::mock( EventSink::class );
		$sink->shouldReceive( 'dispatch' )->twice();

		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( true );

		$disabled = new CommandExecutor( $this->makeConfig( [ 'remote_update' => false ] ), $sink );
		$res1     = $disabled->execute( 'update_wp_plugin', [ 'plugin' => 'akismet/akismet.php' ] );
		$this->assertFalse( $res1['success'] );
		$this->assertStringContainsString( 'disabled', $res1['error'] );

		$enabled = new CommandExecutor( $this->makeConfig(), $sink );
		$res2    = $enabled->execute( 'update_wp_plugin', [ 'plugin' => '../wp-config.php' ] );
		$this->assertFalse( $res2['success'] );
		$this->assertStringContainsString( 'Invalid', $res2['error'] );
	}

	/**
	 * Tests unknown actions fail gracefully without throwing.
	 *
	 * @return void
	 */
	public function test_unknown_action_returns_failure(): void {
		$sink = Mockery::mock( EventSink::class );
		$sink->shouldReceive( 'dispatch' )->once();

		$executor = new CommandExecutor( $this->makeConfig(), $sink );
		$outcome  = $executor->execute( 'rm_rf_everything' );

		$this->assertFalse( $outcome['success'] );
		$this->assertStringContainsString( 'Unsupported', $outcome['error'] );
	}

	/**
	 * Tests CommandRunner verifies HMAC signature, rejects bad signatures and replays, and runs claimed commands.
	 *
	 * @return void
	 */
	public function test_runner_verifies_hmac_and_claims_and_reports(): void {
		$config     = $this->makeConfig();
		$request_id = '11111111-2222-4333-8444-555555555555';
		$valid_sig  = hash_hmac( 'sha256', $request_id, hash( 'sha256', $config->api_key() ) );

		$nonce_store = Mockery::mock( NonceStore::class );
		$nonce_store->shouldReceive( 'is_available' )->andReturn( true );
		$nonce_store->shouldReceive( 'claim' )->once()->with( 'cmd_wake', $request_id, DAY_IN_SECONDS )->andReturn( true );
		$nonce_store->shouldReceive( 'claim' )->once()->with( 'cmd_wake', $request_id, DAY_IN_SECONDS )->andReturn( false );

		$client = Mockery::mock( Client::class );
		$client->shouldReceive( 'claim_remote_command' )->once()->andReturn(
			[
				'status' => 200,
				'body'   => [
					'data' => [
						'command' => [
							'id'     => $request_id,
							'action' => 'flush_cache',
							'params' => [],
						],
					],
				],
				'error'  => '',
			]
		);
		$client->shouldReceive( 'report_remote_command' )->once()->with(
			$request_id,
			true,
			Mockery::type( 'array' ),
			''
		)->andReturn( true );

		$executor = Mockery::mock( CommandExecutor::class );
		$executor->shouldReceive( 'execute' )->once()->with( 'flush_cache', [] )->andReturn(
			[
				'success' => true,
				'result'  => [ 'flushed' => [ 'object_cache' ] ],
				'error'   => '',
			]
		);

		$runner = new CommandRunner( $config, $client, $executor, $nonce_store );

		$bad_req = Mockery::mock( WP_REST_Request::class );
		$bad_req->shouldReceive( 'get_header' )->with( 'X-Netivo-Command-Request' )->andReturn( $request_id );
		$bad_req->shouldReceive( 'get_header' )->with( 'X-Netivo-Wake-Signature' )->andReturn( 'deadbeef' );
		$this->assertFalse( $runner->verify_wake_request( $bad_req ) );

		$ok_req = Mockery::mock( WP_REST_Request::class );
		$ok_req->shouldReceive( 'get_header' )->with( 'X-Netivo-Command-Request' )->andReturn( $request_id );
		$ok_req->shouldReceive( 'get_header' )->with( 'X-Netivo-Wake-Signature' )->andReturn( $valid_sig );
		$this->assertTrue( $runner->verify_wake_request( $ok_req ) );
		// Second attempt with same UUID is rejected as replay.
		$this->assertFalse( $runner->verify_wake_request( $ok_req ) );

		$this->assertTrue( $runner->run() );
	}
}
