<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Update;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Tests\TestCase;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Update\NonceStore;
use Netivo\ActionLoggerMU\Update\RemoteUpdater;
use Netivo\ActionLoggerMU\Update\Updater;
use WP_REST_Request;

final class RemoteUpdaterTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	private Config $config;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( false );
		$this->config = Config::from_array(
			[
				'api_url' => 'https://logger.example',
				'api_key' => self::KEY,
			]
		);
	}

	public function test_verify_wake_request_validates_hmac_signatures(): void {
		$request_id = '550e8400-e29b-41d4-a716-446655440000';
		$token_hash = hash( 'sha256', self::KEY );
		$valid_sig  = hash_hmac( 'sha256', $request_id, $token_hash );

		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		$remote = new RemoteUpdater( $this->config, Mockery::mock( Client::class ), $updater );

		$valid_req = new WP_REST_Request(
			[
				'X-Netivo-Update-Request' => $request_id,
				'X-Netivo-Wake-Signature' => 'deadbeef,' . $valid_sig,
			]
		);
		self::assertTrue( $remote->verify_wake_request( $valid_req ) );

		$bad_sig = new WP_REST_Request(
			[
				'X-Netivo-Update-Request' => $request_id,
				'X-Netivo-Wake-Signature' => str_repeat( '0', 64 ),
			]
		);
		self::assertFalse( $remote->verify_wake_request( $bad_sig ) );

		$bad_uuid = new WP_REST_Request(
			[
				'X-Netivo-Update-Request' => 'not-a-uuid',
				'X-Netivo-Wake-Signature' => $valid_sig,
			]
		);
		self::assertFalse( $remote->verify_wake_request( $bad_uuid ) );
	}

	public function test_handle_wake_returns_202_and_respects_cooldown(): void {
		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->once()->andReturn( true );

		$remote   = new RemoteUpdater( $this->config, Mockery::mock( Client::class ), $updater );
		$response = $remote->handle_wake( new WP_REST_Request() );
		self::assertSame( 202, $response->get_status() );
		self::assertSame( [ 'accepted' => true ], $response->get_data() );

		Functions\when( 'get_transient' )->justReturn( time() );
		$throttled = $remote->handle_wake( new WP_REST_Request() );
		self::assertSame( 202, $throttled->get_status() );
		self::assertSame( [ 'accepted' => true, 'throttled' => true ], $throttled->get_data() );
	}

	public function test_run_claims_applies_and_reports_remote_update(): void {
		$client  = Mockery::mock( Client::class );
		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		$client->shouldReceive( 'fetch_plugin_update_command' )->once()->andReturn(
			[
				'status' => 200,
				'body'   => [
					'update_requested'   => true,
					'request_id'         => 'req-123',
					'requested_by_email' => 'admin@netivo.pl',
				],
				'error'  => '',
			]
		);
		$updater->shouldReceive( 'apply_remote' )->once()->with( 'admin@netivo.pl' )->andReturn(
			[
				'success'     => true,
				'old_version' => '1.1.2',
				'new_version' => '1.2.0',
				'error'       => '',
			]
		);
		$client->shouldReceive( 'report_plugin_update' )->once()->with( 'req-123', true, '1.1.2', '1.2.0', '' )->andReturn( true );

		$remote = new RemoteUpdater( $this->config, $client, $updater );
		self::assertTrue( $remote->run() );
	}

	public function test_run_is_noop_when_no_update_is_requested(): void {
		$client  = Mockery::mock( Client::class );
		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );
		$updater->shouldNotReceive( 'apply_remote' );

		$client->shouldReceive( 'fetch_plugin_update_command' )->once()->andReturn(
			[
				'status' => 200,
				'body'   => [ 'update_requested' => false ],
				'error'  => '',
			]
		);

		$remote = new RemoteUpdater( $this->config, $client, $updater );
		self::assertFalse( $remote->run() );
	}

	public function test_verify_wake_request_rejects_replayed_request_id(): void {
		$request_id = '550e8400-e29b-41d4-a716-446655440000';
		$token_hash = hash( 'sha256', self::KEY );
		$valid_sig  = hash_hmac( 'sha256', $request_id, $token_hash );

		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		Functions\when( 'get_transient' )->justReturn( [ $request_id ] );

		$remote = new RemoteUpdater( $this->config, Mockery::mock( Client::class ), $updater );
		$req    = new WP_REST_Request(
			[
				'X-Netivo-Update-Request' => $request_id,
				'X-Netivo-Wake-Signature' => $valid_sig,
			]
		);

		self::assertFalse( $remote->verify_wake_request( $req ) );
	}

	public function test_handle_wake_records_seen_request_id_to_prevent_replay(): void {
		$request_id = '550e8400-e29b-41d4-a716-446655440000';
		$updater    = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		$stored = [];
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, mixed $value, int $ttl ) use ( &$stored ): bool {
				$stored[ $key ] = [ 'value' => $value, 'ttl' => $ttl ];

				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->once()->andReturn( true );

		$remote   = new RemoteUpdater( $this->config, Mockery::mock( Client::class ), $updater );
		$response = $remote->handle_wake(
			new WP_REST_Request( [ 'X-Netivo-Update-Request' => $request_id ] )
		);

		self::assertSame( 202, $response->get_status() );
		self::assertArrayHasKey( 'nt_mu_action_logger_seen_wakes', $stored );
		self::assertSame( [ $request_id ], $stored['nt_mu_action_logger_seen_wakes']['value'] );
		self::assertSame( DAY_IN_SECONDS, $stored['nt_mu_action_logger_seen_wakes']['ttl'] );
		self::assertArrayHasKey( 'nt_mu_action_logger_wake_lock', $stored );
	}

	public function test_verify_wake_request_uses_durable_nonce_store_only_after_hmac_passes(): void {
		$request_id = '550e8400-e29b-41d4-a716-446655440000';
		$valid_sig  = hash_hmac( 'sha256', $request_id, hash( 'sha256', self::KEY ) );

		$updater = Mockery::mock( Updater::class );
		$updater->shouldReceive( 'can_apply_remote' )->andReturn( true );

		$store = Mockery::mock( NonceStore::class );
		$store->shouldReceive( 'is_available' )->andReturn( true );
		$store->shouldReceive( 'claim' )->once()->with( 'wake', $request_id, RemoteUpdater::SEEN_WAKES_TTL )->andReturn( true );
		$store->shouldReceive( 'claim' )->once()->with( 'wake', $request_id, RemoteUpdater::SEEN_WAKES_TTL )->andReturn( false );

		$remote = new RemoteUpdater( $this->config, Mockery::mock( Client::class ), $updater, $store );

		// Bad HMAC must never call claim().
		self::assertFalse(
			$remote->verify_wake_request(
				new WP_REST_Request(
					[
						'X-Netivo-Update-Request' => $request_id,
						'X-Netivo-Wake-Signature' => str_repeat( '0', 64 ),
					]
				)
			)
		);

		$valid_req = new WP_REST_Request(
			[
				'X-Netivo-Update-Request' => $request_id,
				'X-Netivo-Wake-Signature' => $valid_sig,
			]
		);
		self::assertTrue( $remote->verify_wake_request( $valid_req ) );
		self::assertFalse( $remote->verify_wake_request( $valid_req ) );
	}
}
