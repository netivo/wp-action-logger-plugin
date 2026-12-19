<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Update;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Tests\TestCase;
use Netivo\ActionLoggerMU\Update\NonceStore;
use wpdb;

final class NonceStoreTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];

		Functions\when( 'get_option' )->alias(
			fn ( string $name, mixed $default = false ): mixed => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value, mixed $autoload = null ): bool {
				unset( $autoload );
				$this->options[ $name ] = $value;

				return true;
			}
		);
	}

	public function test_claim_inserts_hashed_row_and_rejects_duplicate_until_expired(): void {
		$db = new wpdb();
		// SHOW INDEX reports a single-column UNIQUE index on option_name.
		$db->results['get_results'] = [
			[
				[
					'Key_name'    => 'option_name',
					'Column_name' => 'option_name',
					'Non_unique'  => '0',
				],
			],
		];
		// First claim: INSERT succeeds (1). Second claim: duplicate (0), UPDATE finds unexpired row (0). Third claim after expiry: UPDATE takes over (1).
		$db->results['query'] = [ 1, 0, 0, 0, 1 ];

		$store = new NonceStore( $db );
		self::assertTrue( $store->claim( 'wake', '550e8400-e29b-41d4-a716-446655440000', 600, 1000 ) );
		self::assertFalse( $store->claim( 'wake', '550e8400-e29b-41d4-a716-446655440000', 600, 1100 ) );
		self::assertTrue( $store->claim( 'wake', '550e8400-e29b-41d4-a716-446655440000', 600, 2000 ) );

		// Raw nonce must never appear in SQL queries.
		foreach ( $db->queries as $sql ) {
			self::assertStringNotContainsString( '550e8400-e29b-41d4-a716-446655440000', $sql );
		}
		self::assertSame( 'show_index', $this->options[ NonceStore::INDEX_OPTION ]['method'] );
	}

	public function test_fails_closed_when_unique_index_is_missing(): void {
		$db                         = new wpdb();
		$db->results['get_results'] = [
			[
				[
					'Key_name'    => 'option_name',
					'Column_name' => 'option_name',
					'Non_unique'  => '1',
				],
			],
		];

		$store = new NonceStore( $db );
		self::assertFalse( $store->durable( 1000 ) );
		self::assertFalse( $store->claim( 'wake', 'abc', 600, 1000 ) );
		self::assertSame( [], $db->results['query'] );
	}

	public function test_falls_back_to_probe_when_introspection_is_unavailable(): void {
		$db                         = new wpdb();
		$db->results['get_results'] = [ [], [] ];
		// Probe: first INSERT = 1, second INSERT = 0 (unique enforced), DELETE = 1.
		$db->results['query'] = [ 1, 0, 1 ];

		$store = new NonceStore( $db );
		self::assertTrue( $store->durable( 1000 ) );
		self::assertSame( 'probe', $this->options[ NonceStore::INDEX_OPTION ]['method'] );
	}

	public function test_purge_expired_deletes_only_nonce_prefix_rows(): void {
		$db                   = new wpdb();
		$db->results['query'] = [ 4 ];

		$store = new NonceStore( $db );
		self::assertSame( 4, $store->purge_expired( 1000, 50 ) );
		self::assertStringContainsString( 'DELETE FROM `wp_options`', $db->queries[0] );
		self::assertStringContainsString( 'LIMIT 50', $db->queries[0] );
	}
}
