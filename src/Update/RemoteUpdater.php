<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Update;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\PendingReportBuffer;
use Netivo\ActionLoggerMU\Transport\QueueWorker;
use Netivo\ActionLoggerMU\Transport\RequestFinisher;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class RemoteUpdater
 *
 * Handles dashboard-triggered remote updates via a pull-verified flow:
 * 1. Polls GET /api/v1/ingest/plugin-update on a WP-Cron schedule, or immediately
 *    when any API response carries `X-Netivo-Update-Requested: 1` or when the
 *    API sends a signed wake nudge to `/wp-json/netivo-action-logger-mu/v1/remote-update/wake`.
 * 2. Executes Updater::apply_remote() and reports the outcome back to the API.
 */
class RemoteUpdater {

	/**
	 * WP-Cron hook polling for and applying remote update requests.
	 */
	public const HOOK = 'nt_mu_action_logger_remote_update';

	/**
	 * Transient enforcing a short cooldown on incoming wake requests.
	 */
	public const WAKE_LOCK_TRANSIENT = 'nt_mu_action_logger_wake_lock';

	/**
	 * Minimum seconds between accepted wake requests.
	 */
	public const WAKE_COOLDOWN = 30;

	/**
	 * Transient tracking recently accepted wake request UUIDs to block replays.
	 */
	public const SEEN_WAKES_TRANSIENT = 'nt_mu_action_logger_seen_wakes';

	/**
	 * Retention window (seconds) for seen wake request IDs.
	 */
	public const SEEN_WAKES_TTL = DAY_IN_SECONDS;

	/**
	 * REST API namespace for the wake endpoint.
	 */
	public const REST_NAMESPACE = 'netivo-action-logger-mu/v1';

	/**
	 * REST API route for the wake endpoint.
	 */
	public const REST_ROUTE = '/remote-update/wake';

	/**
	 * Durable database nonce store for wake replay protection.
	 *
	 * @var NonceStore
	 */
	private readonly NonceStore $nonce_store;

	/**
	 * RemoteUpdater constructor.
	 *
	 * @param Config          $config      Module configuration.
	 * @param Client          $client      Ingestion API client.
	 * @param Updater         $updater     Self-updater instance.
	 * @param NonceStore|null $nonce_store Optional durable nonce store (defaults to a new instance).
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Client $client,
		private readonly Updater $updater,
		?NonceStore $nonce_store = null
	) {
		$this->nonce_store = $nonce_store ?? new NonceStore();
	}

	/**
	 * Registers cron, ingest-header signal, and REST wake hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'run_cron' ] );
		add_action( 'netivo_action_logger_mu_remote_update_requested', [ $this, 'schedule_immediate' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_route' ] );
	}

	/**
	 * WP-Cron action callback wrapper (void return for WordPress hooks).
	 *
	 * @return void
	 */
	public function run_cron(): void {
		$this->run();
	}

	/**
	 * Schedules the recurring poll when remote updates are permitted.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( ! $this->updater->can_apply_remote() ) {
			$this->unschedule();

			return;
		}

		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, QueueWorker::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Clears the scheduled poll hook.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Schedules an immediate one-shot poll when the API signals a pending update.
	 *
	 * @return void
	 */
	public function schedule_immediate(): void {
		if ( ! $this->updater->can_apply_remote() ) {
			return;
		}

		$next = wp_next_scheduled( self::HOOK );
		if ( false === $next || $next > time() + 60 ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Registers the unauthenticated-by-WP, HMAC-signed REST wake endpoint.
	 *
	 * @return void
	 */
	public function register_rest_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_wake' ],
				'permission_callback' => [ $this, 'verify_wake_request' ],
			]
		);
	}

	/**
	 * Validates the HMAC signature on an incoming wake request against SHA-256(api_key).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 *
	 * @return bool
	 */
	public function verify_wake_request( WP_REST_Request $request ): bool {
		if ( ! $this->updater->can_apply_remote() ) {
			return false;
		}

		$request_id = $request->get_header( 'X-Netivo-Update-Request' );
		$signature  = $request->get_header( 'X-Netivo-Wake-Signature' );

		if ( ! is_string( $request_id ) || ! is_string( $signature ) ) {
			return false;
		}

		$request_id = strtolower( trim( $request_id ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $request_id ) ) {
			return false;
		}

		$api_key = $this->config->api_key();
		if ( '' === $api_key ) {
			return false;
		}

		// Verify HMAC before touching storage so unauthenticated requests never write to the DB.
		$expected   = hash_hmac( 'sha256', $request_id, hash( 'sha256', $api_key ) );
		$candidates = array_slice( explode( ',', $signature ), 0, 10 );
		$matched    = false;

		foreach ( $candidates as $candidate ) {
			$trimmed = strtolower( trim( $candidate ) );
			if ( '' !== $trimmed && hash_equals( $expected, $trimmed ) ) {
				$matched = true;
				break;
			}
		}

		if ( ! $matched ) {
			return false;
		}

		if ( $this->nonce_store->is_available() ) {
			return $this->nonce_store->claim( 'wake', $request_id, self::SEEN_WAKES_TTL );
		}

		if ( function_exists( 'get_transient' ) ) {
			$seen = get_transient( self::SEEN_WAKES_TRANSIENT );
			if ( is_array( $seen ) && in_array( $request_id, $seen, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Handles a verified wake nudge: enforces a short cooldown, returns 202
	 * immediately, and runs the pull-verified update on shutdown (or cron).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_wake( WP_REST_Request $request ): WP_REST_Response {
		$raw_id     = $request->get_header( 'X-Netivo-Update-Request' );
		$request_id = is_string( $raw_id ) ? strtolower( trim( $raw_id ) ) : '';
		if ( ! $this->nonce_store->is_available() && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $request_id ) && function_exists( 'get_transient' ) ) {
			$seen = get_transient( self::SEEN_WAKES_TRANSIENT );
			$seen = is_array( $seen ) ? array_values( array_filter( $seen, 'is_string' ) ) : [];
			if ( ! in_array( $request_id, $seen, true ) ) {
				$seen[] = $request_id;
				if ( count( $seen ) > 50 ) {
					$seen = array_slice( $seen, -50 );
				}
				set_transient( self::SEEN_WAKES_TRANSIENT, $seen, self::SEEN_WAKES_TTL );
			}
		}

		if ( false !== get_transient( self::WAKE_LOCK_TRANSIENT ) ) {
			return new WP_REST_Response( [ 'accepted' => true, 'throttled' => true ], 202 );
		}

		set_transient( self::WAKE_LOCK_TRANSIENT, time(), self::WAKE_COOLDOWN );
		$this->schedule_immediate();

		add_action(
			'shutdown',
			function (): void {
				if ( RequestFinisher::finish() ) {
					$this->run();
				} elseif ( function_exists( 'spawn_cron' ) ) {
					spawn_cron();
				}
			},
			PHP_INT_MAX
		);

		return new WP_REST_Response( [ 'accepted' => true ], 202 );
	}

	/**
	 * Shared bounded option buffer for failed plugin-update and remote-command reports.
	 */
	public const PENDING_REPORTS_OPTION = 'nt_mu_action_logger_pending_reports';

	/**
	 * Maximum pending reports retained across plugin updates and remote commands.
	 */
	public const PENDING_REPORTS_CAP = 20;

	/**
	 * Polls the central API for a queued update, applies it, and reports the result.
	 * Never throws.
	 *
	 * @return bool True when an update attempt was executed and succeeded.
	 */
	public function run(): bool {
		try {
			$this->flush_pending_reports();
			if ( ! $this->updater->can_apply_remote() ) {
				return false;
			}

			$response = $this->client->fetch_plugin_update_command();
			if ( 200 !== $response['status'] || ! is_array( $response['body'] ) ) {
				return false;
			}

			$body = $response['body'];
			if ( empty( $body['update_requested'] ) ) {
				return false;
			}

			$request_id = isset( $body['request_id'] ) && is_string( $body['request_id'] ) ? trim( $body['request_id'] ) : '';
			if ( '' === $request_id ) {
				return false;
			}

			$requested_by = isset( $body['requested_by_email'] ) && is_string( $body['requested_by_email'] ) ? $body['requested_by_email'] : '';

			$result = $this->updater->apply_remote( $requested_by );
			$report = [
				'request_id'  => $request_id,
				'success'     => $result['success'],
				'old_version' => $result['old_version'],
				'new_version' => $result['new_version'],
				'error'       => $result['error'],
			];
			$sent   = $this->client->report_plugin_update(
				$report['request_id'],
				$report['success'],
				$report['old_version'],
				$report['new_version'],
				$report['error']
			);
			if ( ! $sent ) {
				( new PendingReportBuffer( self::PENDING_REPORTS_OPTION, self::PENDING_REPORTS_CAP ) )->push( $report, 'plugin_update' );
			}

			return $result['success'];
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Retries buffered plugin-update completion reports. Never throws.
	 *
	 * @return int Number of reports cleared.
	 */
	public function flush_pending_reports(): int {
		$buffer = new PendingReportBuffer( self::PENDING_REPORTS_OPTION, self::PENDING_REPORTS_CAP );

		return $buffer->flush(
			fn ( array $payload ): bool => $this->client->report_plugin_update(
				is_string( $payload['request_id'] ?? null ) ? $payload['request_id'] : '',
				(bool) ( $payload['success'] ?? false ),
				is_string( $payload['old_version'] ?? null ) ? $payload['old_version'] : '',
				is_string( $payload['new_version'] ?? null ) ? $payload['new_version'] : '',
				is_string( $payload['error'] ?? null ) ? $payload['error'] : ''
			),
			'plugin_update'
		);
	}
}
