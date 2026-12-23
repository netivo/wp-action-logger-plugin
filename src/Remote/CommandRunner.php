<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Remote;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\PendingReportBuffer;
use Netivo\ActionLoggerMU\Transport\QueueWorker;
use Netivo\ActionLoggerMU\Transport\RequestFinisher;
use Netivo\ActionLoggerMU\Update\NonceStore;
use Netivo\ActionLoggerMU\Update\RemoteUpdater;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class CommandRunner
 *
 * Handles dashboard-triggered remote maintenance commands via a pull-verified flow:
 * 1. Polls GET /api/v1/ingest/remote-command on WP-Cron, immediately when any API
 *    response carries `X-Netivo-Remote-Command-Requested: 1`, or when the API sends
 *    a signed wake nudge to `/wp-json/netivo-action-logger-mu/v1/remote-command/wake`.
 * 2. Executes the action via CommandExecutor and reports the outcome back to the API.
 */
class CommandRunner {

	/**
	 * WP-Cron hook polling for and executing remote maintenance commands.
	 */
	public const HOOK = 'nt_mu_action_logger_remote_command';

	/**
	 * Signal action fired by Client when the API advertises a pending command.
	 */
	public const REQUESTED_SIGNAL_HOOK = 'netivo_action_logger_mu_remote_command_requested';

	/**
	 * Transient enforcing a short cooldown on incoming wake requests.
	 */
	public const WAKE_LOCK_TRANSIENT = 'nt_mu_action_logger_cmd_wake_lock';

	/**
	 * Minimum seconds between accepted wake requests.
	 */
	public const WAKE_COOLDOWN = 15;

	/**
	 * Transient tracking recently accepted wake request UUIDs when NonceStore is unavailable.
	 */
	public const SEEN_WAKES_TRANSIENT = 'nt_mu_action_logger_cmd_seen_wakes';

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
	public const REST_ROUTE = '/remote-command/wake';

	/**
	 * Durable database nonce store for wake replay protection.
	 *
	 * @var NonceStore
	 */
	private readonly NonceStore $nonce_store;

	/**
	 * CommandRunner constructor.
	 *
	 * @param Config          $config      Module configuration.
	 * @param Client          $client      Ingestion API client.
	 * @param CommandExecutor $executor    Command executor instance.
	 * @param NonceStore|null $nonce_store Optional durable nonce store.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Client $client,
		private readonly CommandExecutor $executor,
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
		add_action( self::REQUESTED_SIGNAL_HOOK, [ $this, 'schedule_immediate' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_route' ] );
	}

	/**
	 * WP-Cron action callback wrapper.
	 *
	 * @return void
	 */
	public function run_cron(): void {
		$this->run();
	}

	/**
	 * Schedules the recurring poll when remote commands are enabled.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( ! $this->config->is_active() || ! $this->config->remote_commands_enabled() ) {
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
	 * Schedules an immediate one-shot poll when the API signals a pending command.
	 *
	 * @return void
	 */
	public function schedule_immediate(): void {
		if ( ! $this->config->is_active() || ! $this->config->remote_commands_enabled() ) {
			return;
		}

		$next = wp_next_scheduled( self::HOOK );
		if ( false === $next || $next > time() + 30 ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Registers the HMAC-signed REST wake endpoint.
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
		if ( ! $this->config->is_active() || ! $this->config->remote_commands_enabled() ) {
			return false;
		}

		$request_id = $request->get_header( 'X-Netivo-Command-Request' );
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
			return $this->nonce_store->claim( 'cmd_wake', $request_id, self::SEEN_WAKES_TTL );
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
	 * Handles a verified wake nudge: returns 202 and executes after finishing the response.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_wake( WP_REST_Request $request ): WP_REST_Response {
		$raw_id     = $request->get_header( 'X-Netivo-Command-Request' );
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

		if ( function_exists( 'get_transient' ) && false !== get_transient( self::WAKE_LOCK_TRANSIENT ) ) {
			$this->schedule_immediate();

			return new WP_REST_Response( [ 'accepted' => true, 'queued' => true ], 202 );
		}

		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::WAKE_LOCK_TRANSIENT, 1, self::WAKE_COOLDOWN );
		}

		add_action(
			'shutdown',
			function (): void {
				if ( RequestFinisher::finish() ) {
					$this->run();
				} else {
					$this->schedule_immediate();
				}
			},
			99
		);

		return new WP_REST_Response( [ 'accepted' => true ], 202 );
	}

	/**
	 * Claims, executes, and reports one pending remote command. Never throws.
	 *
	 * @return bool True when a command was claimed and processed.
	 */
	public function run(): bool {
		if ( ! $this->config->is_active() || ! $this->config->remote_commands_enabled() ) {
			return false;
		}

		try {
			$this->flush_pending_reports();
			$response = $this->client->claim_remote_command();
			if ( $response['status'] < 200 || $response['status'] >= 300 || ! is_array( $response['body'] ) ) {
				return false;
			}

			$data    = isset( $response['body']['data'] ) && is_array( $response['body']['data'] ) ? $response['body']['data'] : [];
			$command = isset( $data['command'] ) && is_array( $data['command'] ) ? $data['command'] : null;
			if ( null === $command ) {
				return false;
			}

			$request_id = isset( $command['id'] ) && is_string( $command['id'] ) ? $command['id'] : '';
			$action     = isset( $command['action'] ) && is_string( $command['action'] ) ? $command['action'] : '';
			$params     = isset( $command['params'] ) && is_array( $command['params'] ) ? $command['params'] : [];
			if ( '' === $request_id || '' === $action ) {
				return false;
			}

			$outcome = $this->executor->execute( $action, $params );
			$report  = [
				'request_id' => $request_id,
				'success'    => $outcome['success'],
				'result'     => $outcome['result'],
				'error'      => $outcome['error'],
			];
			$sent    = $this->client->report_remote_command(
				$report['request_id'],
				$report['success'],
				$report['result'],
				$report['error']
			);
			if ( ! $sent ) {
				( new PendingReportBuffer( RemoteUpdater::PENDING_REPORTS_OPTION, RemoteUpdater::PENDING_REPORTS_CAP ) )->push( $report, 'remote_command' );
			}

			return true;
		} catch ( Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Retries buffered remote-command completion reports. Never throws.
	 *
	 * @return int Number of reports cleared.
	 */
	public function flush_pending_reports(): int {
		$buffer = new PendingReportBuffer( RemoteUpdater::PENDING_REPORTS_OPTION, RemoteUpdater::PENDING_REPORTS_CAP );

		return $buffer->flush(
			fn ( array $payload ): bool => $this->client->report_remote_command(
				is_string( $payload['request_id'] ?? null ) ? $payload['request_id'] : '',
				(bool) ( $payload['success'] ?? false ),
				is_array( $payload['result'] ?? null ) ? $payload['result'] : [],
				is_string( $payload['error'] ?? null ) ? $payload['error'] : ''
			),
			'remote_command'
		);
	}
}
