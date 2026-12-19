<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Update;

use Throwable;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class NonceStore
 *
 * Durable, cache-independent replay protection for signed wake requests.
 * Stores SHA-256 hashed nonce keys as non-autoloaded `wp_options` rows using
 * an atomic `INSERT IGNORE`, verifying that `option_name` carries a single-
 * column `UNIQUE` index so duplicate concurrent claims fail closed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- Atomic replay claims must bypass the object cache.
 */
class NonceStore {

	/**
	 * Option-name prefix for stored nonce digests.
	 */
	public const PREFIX = 'nt_mu_al_nonce_';

	/**
	 * Non-autoloaded option caching the `wp_options` unique-index verification result.
	 */
	public const INDEX_OPTION = 'nt_mu_action_logger_nonce_index';

	/**
	 * Seconds between routine unique-index rechecks (24 hours).
	 */
	public const INDEX_RECHECK = 86400;

	/**
	 * Seconds before retrying an inconclusive unique-index check (5 minutes).
	 */
	public const INDEX_RECHECK_AFTER_ERROR = 300;

	/**
	 * Maximum expired nonce rows deleted per opportunistic purge.
	 */
	public const PURGE_BATCH = 200;

	/**
	 * Opportunistic purge denominator (1 in N successful claims).
	 */
	public const PURGE_ONE_IN = 20;

	/**
	 * NonceStore constructor.
	 *
	 * @param wpdb|null $db Optional database handle; falls back to `$GLOBALS['wpdb']`.
	 */
	public function __construct(
		private readonly ?wpdb $db = null
	) {
	}

	/**
	 * Whether a database handle is currently available for durable claims.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return null !== $this->resolve_db();
	}

	/**
	 * Checks whether `wp_options.option_name` enforces uniqueness (cached in `INDEX_OPTION`).
	 * Fails closed (`false`) when the index is missing or cannot be verified.
	 *
	 * @param int|null $now Optional Unix timestamp override for tests.
	 *
	 * @return bool
	 */
	public function durable( ?int $now = null ): bool {
		$db = $this->resolve_db();
		if ( null === $db ) {
			return false;
		}

		$now    = $now ?? time();
		$cached = function_exists( 'get_option' ) ? get_option( self::INDEX_OPTION, null ) : null;
		if ( is_array( $cached ) && isset( $cached['checked'] ) && array_key_exists( 'unique', $cached ) ) {
			$ttl     = null === $cached['unique'] ? self::INDEX_RECHECK_AFTER_ERROR : self::INDEX_RECHECK;
			$elapsed = $now - (int) $cached['checked'];
			if ( $elapsed >= 0 && $elapsed <= $ttl ) {
				return true === $cached['unique'];
			}
		}

		$check = $this->check_index( $db, $now );
		if ( function_exists( 'update_option' ) ) {
			update_option(
				self::INDEX_OPTION,
				[
					'unique'  => $check['unique'],
					'checked' => $now,
					'method'  => $check['method'],
				],
				false
			);
		}

		return true === $check['unique'];
	}

	/**
	 * Atomically claims a nonce within `$scope` for `$ttl` seconds.
	 * Returns true only for the first live claim; fails closed on DB errors.
	 *
	 * @param string   $scope Logical channel scope (e.g. `wake`).
	 * @param string   $nonce Raw nonce or request UUID (stored only as a SHA-256 prefix).
	 * @param int      $ttl   Lifetime in seconds.
	 * @param int|null $now   Optional Unix timestamp override for tests.
	 *
	 * @return bool
	 */
	public function claim( string $scope, string $nonce, int $ttl, ?int $now = null ): bool {
		$db = $this->resolve_db();
		if ( null === $db || '' === $nonce ) {
			return false;
		}

		$now = $now ?? time();
		if ( ! $this->durable( $now ) ) {
			return false;
		}

		$name    = self::PREFIX . substr( hash( 'sha256', $scope . '|' . $nonce ), 0, 40 );
		$expires = (string) ( $now + max( 1, $ttl ) );
		$table   = $db->options;

		$inserted = $db->query(
			$db->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$table,
				$name,
				$expires
			)
		);

		if ( 1 === $inserted ) {
			try {
				if ( 1 === random_int( 1, self::PURGE_ONE_IN ) ) {
					$this->purge_expired( $now );
				}
			} catch ( Throwable $e ) {
				unset( $e );
			}

			return true;
		}

		if ( 0 !== $inserted ) {
			return false;
		}

		// Row exists: atomically take it over only if its previous expiry has already elapsed.
		$taken = $db->query(
			$db->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d',
				$table,
				$expires,
				$name,
				$now
			)
		);

		return 1 === $taken;
	}

	/**
	 * Deletes up to `$limit` expired nonce rows from `wp_options`.
	 *
	 * @param int|null $now   Optional Unix timestamp override.
	 * @param int      $limit Maximum rows deleted.
	 *
	 * @return int Number of deleted rows.
	 */
	public function purge_expired( ?int $now = null, int $limit = self::PURGE_BATCH ): int {
		$db = $this->resolve_db();
		if ( null === $db ) {
			return 0;
		}

		$now   = $now ?? time();
		$table = $db->options;
		$like  = $db->esc_like( self::PREFIX ) . '%';

		$deleted = $db->query(
			$db->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT %d',
				$table,
				$like,
				$now,
				max( 1, $limit )
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Resolves the active `wpdb` instance, or null when unavailable.
	 *
	 * @return wpdb|null
	 */
	private function resolve_db(): ?wpdb {
		if ( $this->db instanceof wpdb ) {
			return $this->db;
		}

		$global = $GLOBALS['wpdb'] ?? null;

		return $global instanceof wpdb ? $global : null;
	}

	/**
	 * Verifies that `wp_options.option_name` has a single-column UNIQUE index.
	 *
	 * @param wpdb $db  Database handle.
	 * @param int  $now Current Unix timestamp.
	 *
	 * @return array{unique: bool|null, method: string}
	 */
	private function check_index( wpdb $db, int $now ): array {
		$table   = $db->options;
		$array_a = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- `$wpdb->options` is a core table name.
		$rows = $db->get_results( "SHOW INDEX FROM {$table}", $array_a );
		if ( [] !== $rows ) {
			return [
				'unique' => self::has_unique_option_name( $rows ),
				'method' => 'show_index',
			];
		}

		$rows = $db->get_results(
			$db->prepare(
				'SELECT INDEX_NAME AS Key_name, COLUMN_NAME AS Column_name, NON_UNIQUE AS Non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			),
			$array_a
		);
		if ( [] !== $rows ) {
			return [
				'unique' => self::has_unique_option_name( $rows ),
				'method' => 'information_schema',
			];
		}

		return [
			'unique' => $this->probe_uniqueness( $db, $now ),
			'method' => 'probe',
		];
	}

	/**
	 * Inspects index metadata rows for a single-column unique key on `option_name`.
	 *
	 * @param array<int, array<string, mixed>|object> $rows Index rows.
	 *
	 * @return bool
	 */
	private static function has_unique_option_name( array $rows ): bool {
		$keys = [];
		foreach ( $rows as $row ) {
			$row = (array) $row;
			$key = (string) ( $row['Key_name'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$keys[ $key ][] = $row;
		}

		foreach ( $keys as $columns ) {
			if (
				1 === count( $columns )
				&& 'option_name' === ( $columns[0]['Column_name'] ?? '' )
				&& '0' === (string) ( $columns[0]['Non_unique'] ?? '1' )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Behavioural fallback when index introspection is forbidden by the host.
	 *
	 * @param wpdb $db  Database handle.
	 * @param int  $now Current Unix timestamp.
	 *
	 * @return bool|null True when duplicates are rejected, false when allowed, null on DB error.
	 */
	private function probe_uniqueness( wpdb $db, int $now ): ?bool {
		$table = $db->options;
		try {
			$name = self::PREFIX . 'probe_' . bin2hex( random_bytes( 8 ) );
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}

		$insert = $db->prepare(
			"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$table,
			$name,
			(string) ( $now - 1 )
		);
		$first  = $db->query( $insert ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared directly above.
		$second = 1 === $first ? $db->query( $insert ) : false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared directly above.
		$db->query(
			$db->prepare(
				'DELETE FROM %i WHERE option_name = %s',
				$table,
				$name
			)
		);

		if ( 1 !== $first || ! is_int( $second ) ) {
			return null;
		}

		return 0 === $second;
	}
}
