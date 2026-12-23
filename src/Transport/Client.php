<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Transport;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Performance\HookProfiler;
use Netivo\ActionLoggerMU\Performance\MemoryProfilerRemoteConfig;
use Netivo\ActionLoggerMU\Plugin;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Client
 *
 * Sends event batches to the ingestion API with blocking requests, so every
 * response code and transport error is observed. (Non-blocking requests in
 * WordPress return an empty response and hide all failures.)
 */
class Client {

	/**
	 * Most blocking ingestion requests one web request may make (bisection
	 * included). Events beyond it are returned as failed, so the caller queues
	 * them for the cron worker instead of keeping the process busy. WP-CLI and
	 * WP-Cron are not limited.
	 */
	public const WEB_REQUEST_BUDGET = 4;

	/**
	 * Ingestion requests sent by this instance during a web request.
	 *
	 * @var int
	 */
	private int $web_requests = 0;

	/**
	 * Client constructor.
	 *
	 * @param Config $config Module configuration.
	 */
	public function __construct( private readonly Config $config ) {
	}

	/**
	 * Sends one batch of audit events and classifies the outcome.
	 *
	 * @param array<int|string, array<string, mixed>|object> $events Serialized events.
	 *
	 * @return DeliveryResult
	 */
	public function send( array $events ): DeliveryResult {
		return $this->post( $this->config->endpoint(), 'events', $events );
	}

	/**
	 * Sends one batch of error-log events and classifies the outcome.
	 *
	 * @param array<int|string, array<string, mixed>|object> $errors Serialized error events.
	 *
	 * @return DeliveryResult
	 */
	public function send_errors( array $errors ): DeliveryResult {
		return $this->post( $this->config->errors_endpoint(), 'errors', $errors );
	}

	/**
	 * Sends one WP-Cron / Action Scheduler health snapshot to the API.
	 *
	 * @param array<string, mixed> $snapshot Serialized health snapshot payload.
	 *
	 * @return DeliveryResult
	 */
	public function send_health( array $snapshot ): DeliveryResult {
		return $this->post_json( $this->config->health_endpoint(), $snapshot );
	}

	/**
	 * Sends slow request diagnostics batches to the API.
	 *
	 * @param array<int, array<string, mixed>> $requests Slow request sample rows.
	 *
	 * @return DeliveryResult
	 */
	public function send_slow_requests( array $requests ): DeliveryResult {
		return $this->post_json(
			$this->config->slow_requests_endpoint(),
			[ 'requests' => array_values( $requests ) ]
		);
	}

	/**
	 * Sends memory profile breakdown snapshots to the API.
	 *
	 * @param array<int, array<string, mixed>> $profiles Memory profile snapshot rows.
	 *
	 * @return DeliveryResult
	 */
	public function send_memory_profiles( array $profiles ): DeliveryResult {
		return $this->post_json(
			$this->config->memory_profiles_endpoint(),
			[ 'profiles' => array_values( $profiles ) ]
		);
	}

	/**
	 * Sends audit events and sorts their keys by outcome. When the API rejects a
	 * batch, it is bisected so that only the events it actually refuses are given up.
	 *
	 * @param array<int|string, array<string, mixed>|object> $events   Serialized events keyed by caller ID.
	 * @param int|null                                       $deadline Optional Unix timestamp deadline for background bisection.
	 *
	 * @return array{delivered: array<int, int|string>, failed: array<int, int|string>, rejected: array<int, int|string>, result: DeliveryResult}
	 */
	public function deliver( array $events, ?int $deadline = null ): array {
		return $this->deliver_with( $events, [ $this, 'send' ], $deadline );
	}

	/**
	 * Fetches the site's Web Vitals settings (public key, sample rate, enabled
	 * flag) with a blocking GET. Only called from WP-Cron or WP-CLI, never while
	 * rendering a page.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function fetch_vitals_config(): array {
		return $this->get_json( $this->config->vitals_config_endpoint() );
	}

	/**
	 * Fetches the site's event collection granularity settings with a blocking GET.
	 * Only called from WP-Cron, never while rendering a page.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function fetch_collection_config(): array {
		return $this->get_json( $this->config->collection_config_endpoint() );
	}

	/**
	 * Fetches the site's memory profiler settings with a blocking GET.
	 * Only called from WP-Cron, never while rendering a page.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function fetch_memory_profiler_config(): array {
		return $this->get_json( $this->config->memory_profiler_config_endpoint() );
	}

	/**
	 * Claims a pending on-demand hook profile request from the API.
	 * Only called from WP-Cron, never while rendering a page.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function claim_hook_profile(): array {
		return $this->get_json( $this->config->hook_profile_endpoint() );
	}

	/**
	 * Reports the result of an on-demand loopback hook profile run back to the API.
	 *
	 * @param array<string, mixed> $payload Serialized hook profile report payload.
	 *
	 * @return DeliveryResult
	 */
	public function report_hook_profile( array $payload ): DeliveryResult {
		return $this->post_json( $this->config->hook_profile_report_endpoint(), $payload );
	}

	/**
	 * Claims a pending remote maintenance command from the API.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function claim_remote_command(): array {
		return $this->get_json( $this->config->remote_command_endpoint() );
	}

	/**
	 * Reports the outcome of a remote maintenance command back to the API.
	 *
	 * @param string               $request_id Command UUID.
	 * @param bool                 $success    Whether execution succeeded.
	 * @param array<string, mixed> $result     Structured result map.
	 * @param string               $error      Error message on failure.
	 *
	 * @return bool True when no retry is needed (accepted, or permanently rejected).
	 */
	public function report_remote_command( string $request_id, bool $success, array $result = [], string $error = '' ): bool {
		$payload = [
			'request_id' => $request_id,
			'status'     => $success ? 'succeeded' : 'failed',
		];
		if ( [] !== $result ) {
			$payload['result'] = $result;
		}
		if ( '' !== $error ) {
			$payload['error'] = substr( $error, 0, 2000 );
		}

		$delivery = $this->post_json( $this->config->remote_command_report_endpoint(), $payload );

		return self::is_terminal_report_code( $delivery->code() );
	}

	/**
	 * True when a report HTTP code means no retry is needed: 2xx, or any 4xx
	 * except transient/auth failures (401, 403, 408, 429).
	 *
	 * @param int|null $code HTTP status code, or null for transport failure.
	 *
	 * @return bool
	 */
	private static function is_terminal_report_code( ?int $code ): bool {
		if ( null === $code ) {
			return false;
		}
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		return $code >= 400 && $code < 500 && ! in_array( $code, [ 401, 403, 408, 429 ], true );
	}

	/**
	 * Issues an authenticated blocking GET returning a decoded JSON map.
	 *
	 * @param string $endpoint Target endpoint URL.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	private function get_json( string $endpoint ): array {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- small read-only settings call made from WP-Cron/WP-CLI only, never during a page load.
		$response = wp_remote_get(
			$endpoint,
			[
				'timeout'     => $this->config->timeout(),
				'redirection' => 0,
				'user-agent'  => 'netivo-action-logger-mu/' . Plugin::VERSION . '; WordPress/' . get_bloginfo( 'version' ),
				'headers'     => [
					'Authorization'          => 'Bearer ' . $this->config->api_key(),
					'Accept'                 => 'application/json',
					'X-Netivo-Remote-Update' => $this->remote_update_header(),
				],
			]
		);

		if ( $response instanceof WP_Error ) {
			return [
				'status' => 0,
				'body'   => null,
				'error'  => $response->get_error_message(),
			];
		}

		$this->maybe_signal_remote_update( $response );
		$this->maybe_signal_remote_command( $response );

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return [
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : null,
			'error'  => '',
		];
	}

	/**
	 * Polls the API for a queued remote MU plugin update command.
	 *
	 * @return array{status: int, body: array<mixed>|null, error: string}
	 */
	public function fetch_plugin_update_command(): array {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- called from WP-Cron or remote wake shutdown only, never during a page load.
		$response = wp_remote_get(
			$this->config->plugin_update_endpoint(),
			[
				'timeout'     => max( 5, $this->config->timeout() ),
				'redirection' => 0,
				'user-agent'  => 'netivo-action-logger-mu/' . Plugin::VERSION . '; WordPress/' . get_bloginfo( 'version' ),
				'headers'     => [
					'Authorization'          => 'Bearer ' . $this->config->api_key(),
					'Accept'                 => 'application/json',
					'X-Netivo-Remote-Update' => $this->remote_update_header(),
				],
			]
		);

		if ( $response instanceof WP_Error ) {
			return [
				'status' => 0,
				'body'   => null,
				'error'  => $response->get_error_message(),
			];
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return [
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : null,
			'error'  => '',
		];
	}

	/**
	 * Reports the outcome of a remote MU plugin update attempt back to the API.
	 *
	 * @param string $request_id  Update request UUID.
	 * @param bool   $success     Whether the update succeeded.
	 * @param string $old_version Version before the attempt.
	 * @param string $new_version Version installed or targeted.
	 * @param string $error       Failure reason, empty on success.
	 *
	 * @return bool True when no retry is needed (accepted, or permanently rejected).
	 */
	public function report_plugin_update( string $request_id, bool $success, string $old_version, string $new_version, string $error = '' ): bool {
		$body = wp_json_encode(
			[
				'request_id'  => $request_id,
				'success'     => $success,
				'old_version' => $old_version,
				'new_version' => $new_version,
				'error'       => $error,
			]
		);
		if ( false === $body ) {
			return false;
		}

		$response = wp_remote_post(
			$this->config->plugin_update_report_endpoint(),
			[
				'blocking'    => true,
				'timeout'     => max( 5, $this->config->timeout() ),
				'redirection' => 0,
				'user-agent'  => 'netivo-action-logger-mu/' . Plugin::VERSION . '; WordPress/' . get_bloginfo( 'version' ),
				'headers'     => [
					'Authorization'          => 'Bearer ' . $this->config->api_key(),
					'Content-Type'           => 'application/json',
					'Accept'                 => 'application/json',
					'X-Netivo-Remote-Update' => $this->remote_update_header(),
				],
				'body'        => $body,
				'data_format' => 'body',
			]
		);

		if ( $response instanceof WP_Error ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return self::is_terminal_report_code( $code );
	}

	/**
	 * Sends error events and sorts their keys by outcome, with the same bisection
	 * behaviour as deliver().
	 *
	 * @param array<int|string, array<string, mixed>|object> $errors   Serialized error events keyed by caller ID.
	 * @param int|null                                       $deadline Optional Unix timestamp deadline for background bisection.
	 *
	 * @return array{delivered: array<int, int|string>, failed: array<int, int|string>, rejected: array<int, int|string>, result: DeliveryResult}
	 */
	public function deliver_errors( array $errors, ?int $deadline = null ): array {
		return $this->deliver_with( $errors, [ $this, 'send_errors' ], $deadline );
	}

	/**
	 * POSTs one batch to an endpoint, wrapped under the given key, and classifies the outcome.
	 * Attaches a deterministic `Idempotency-Key` header so retries collapse cleanly on the API.
	 *
	 * @param string                                           $endpoint Full ingestion endpoint URL.
	 * @param string                                           $key      Wrapper key (`events` or `errors`).
	 * @param array<int|string, array<string, mixed>|object>   $items    Serialized items.
	 *
	 * @return DeliveryResult
	 */
	private function post( string $endpoint, string $key, array $items ): DeliveryResult {
		$normalized      = array_values( $items );
		$idempotency_key = $this->batch_idempotency_key( $key, $normalized );

		return $this->post_json(
			$endpoint,
			[
				'system_type' => 'wordpress',
				$key          => $normalized,
			],
			[ 'Idempotency-Key' => $idempotency_key ]
		);
	}

	/**
	 * Builds a deterministic `Idempotency-Key` header (<= 64 ASCII chars) from item IDs
	 * (`event_id` / `error_id`) when present on every item, falling back to a body hash.
	 *
	 * @param string                                         $key   Wrapper key (`events` or `errors`).
	 * @param array<int, array<string, mixed>|object>        $items Normalized batch items.
	 *
	 * @return string
	 */
	private function batch_idempotency_key( string $key, array $items ): string {
		$id_field = 'events' === $key ? 'event_id' : 'error_id';
		$ids      = [];
		$all_have = [] !== $items;

		foreach ( $items as $item ) {
			$val = null;
			if ( is_array( $item ) && isset( $item[ $id_field ] ) && is_string( $item[ $id_field ] ) ) {
				$val = $item[ $id_field ];
			} elseif ( is_object( $item ) && isset( $item->{$id_field} ) && is_string( $item->{$id_field} ) ) {
				$val = $item->{$id_field};
			}

			if ( null === $val || '' === $val ) {
				$all_have = false;
				break;
			}
			$ids[] = $val;
		}

		if ( $all_have ) {
			sort( $ids, SORT_STRING );
			$seed = $key . ':' . implode( ',', $ids );
		} else {
			$encoded = wp_json_encode( $items );
			$seed    = $key . ':' . ( false !== $encoded ? $encoded : '' );
		}

		return 'nt-' . substr( hash( 'sha256', $seed ), 0, 32 );
	}

	/**
	 * POSTs one JSON payload to an ingestion endpoint and classifies the HTTP outcome.
	 *
	 * @param string                $endpoint      Full ingestion endpoint URL.
	 * @param array<string, mixed>  $payload       Serializable JSON body.
	 * @param array<string, string> $extra_headers Optional additional HTTP headers.
	 *
	 * @return DeliveryResult
	 */
	private function post_json( string $endpoint, array $payload, array $extra_headers = [] ): DeliveryResult {
		$body = wp_json_encode( $payload );
		if ( false === $body ) {
			return new DeliveryResult( DeliveryResult::REJECTED, null, 'Events could not be encoded as JSON.' );
		}

		$headers = array_merge(
			[
				'Authorization'          => 'Bearer ' . $this->config->api_key(),
				'Content-Type'           => 'application/json',
				'Accept'                 => 'application/json',
				'X-Netivo-Remote-Update' => $this->remote_update_header(),
			],
			$extra_headers
		);

		$response = wp_remote_post(
			$endpoint,
			[
				'blocking'    => true,
				'timeout'     => $this->config->timeout(),
				'redirection' => 0,
				'user-agent'  => 'netivo-action-logger-mu/' . Plugin::VERSION . '; WordPress/' . get_bloginfo( 'version' ),
				'headers'     => $headers,
				'body'        => $body,
				'data_format' => 'body',
			]
		);

		if ( $response instanceof WP_Error ) {
			return new DeliveryResult( DeliveryResult::RETRY, null, $response->get_error_message() );
		}

		$this->maybe_signal_remote_update( $response );
		$this->maybe_signal_collection_config_version( $response );
		$this->maybe_signal_memory_config_version( $response );
		$this->maybe_signal_hook_profile( $response );
		$this->maybe_signal_remote_command( $response );

		$code  = (int) wp_remote_retrieve_response_code( $response );
		$error = '';
		if ( $code < 200 || $code >= 300 ) {
			$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $decoded ) && isset( $decoded['error']['message'] ) && is_string( $decoded['error']['message'] ) ) {
				$error = $decoded['error']['message'];
			}
		}

		$retry_after = null;
		if ( ( 429 === $code || 503 === $code ) && function_exists( 'wp_remote_retrieve_header' ) ) {
			$retry_after = self::parse_retry_after( wp_remote_retrieve_header( $response, 'retry-after' ) );
		}

		return DeliveryResult::from_status_code( $code, $error, $retry_after );
	}

	/**
	 * Parses an HTTP `Retry-After` header (integer seconds or HTTP-date), clamped to `[5, Queue::MAX_BACKOFF]`.
	 *
	 * @param mixed    $header Raw header value.
	 * @param int|null $now    Optional Unix timestamp override for deterministic tests.
	 *
	 * @return int|null Seconds to wait, or null when absent/invalid/past.
	 */
	public static function parse_retry_after( mixed $header, ?int $now = null ): ?int {
		if ( is_array( $header ) ) {
			$header = reset( $header );
		}
		if ( ! is_string( $header ) && ! is_int( $header ) ) {
			return null;
		}

		$trimmed = trim( (string) $header );
		if ( '' === $trimmed ) {
			return null;
		}

		if ( ctype_digit( $trimmed ) ) {
			$seconds = (int) $trimmed;

			return $seconds > 0 ? min( Queue::MAX_BACKOFF, max( 5, $seconds ) ) : null;
		}

		$target = strtotime( $trimmed );
		if ( false === $target ) {
			return null;
		}

		$delta = $target - ( $now ?? time() );

		return $delta > 0 ? min( Queue::MAX_BACKOFF, max( 5, $delta ) ) : null;
	}

	/**
	 * Returns `'1'` when remote panel updates are allowed on this site, `'0'` otherwise.
	 *
	 * @return string
	 */
	private function remote_update_header(): string {
		$file_mod_allowed = ! function_exists( 'wp_is_file_mod_allowed' ) || wp_is_file_mod_allowed( 'netivo_action_logger_mu_update' );

		return ( $this->config->remote_update_enabled() && $file_mod_allowed ) ? '1' : '0';
	}

	/**
	 * Notifies CollectionRemoteConfig when the API advertises a policy version hash on any response.
	 *
	 * @param array<mixed> $response Raw `wp_remote_*` response array.
	 *
	 * @return void
	 */
	private function maybe_signal_collection_config_version( array $response ): void {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			$version = wp_remote_retrieve_header( $response, 'x-netivo-collection-config-version' );
			if ( is_string( $version ) && '' !== trim( $version ) ) {
				do_action( CollectionRemoteConfig::VERSION_SIGNAL_HOOK, trim( $version ) );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Notifies MemoryProfilerRemoteConfig when the API advertises a memory config version hash.
	 *
	 * @param array<mixed> $response Raw `wp_remote_*` response array.
	 *
	 * @return void
	 */
	private function maybe_signal_memory_config_version( array $response ): void {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			$version = wp_remote_retrieve_header( $response, 'x-netivo-memory-config-version' );
			if ( is_string( $version ) && '' !== trim( $version ) ) {
				do_action( MemoryProfilerRemoteConfig::VERSION_SIGNAL_HOOK, trim( $version ) );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Notifies RemoteUpdater when the API flags a pending remote update on any response.
	 *
	 * @param array<mixed> $response Raw `wp_remote_*` response array.
	 *
	 * @return void
	 */
	private function maybe_signal_remote_update( array $response ): void {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'do_action' ) ) {
			return;
		}

		$header = wp_remote_retrieve_header( $response, 'x-netivo-update-requested' );
		if ( is_string( $header ) && '1' === trim( $header ) ) {
			do_action( 'netivo_action_logger_mu_remote_update_requested' );
		}
	}

	/**
	 * Notifies HookProfiler when the API flags a pending on-demand profile request.
	 *
	 * @param array<mixed> $response Raw `wp_remote_*` response array.
	 *
	 * @return void
	 */
	private function maybe_signal_hook_profile( array $response ): void {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			$header = wp_remote_retrieve_header( $response, 'x-netivo-hook-profile-requested' );
			if ( is_string( $header ) && '1' === trim( $header ) ) {
				do_action( HookProfiler::REQUESTED_SIGNAL_HOOK );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Notifies Remote\CommandRunner when the API flags a pending remote command.
	 *
	 * @param array<mixed> $response Raw `wp_remote_*` response array.
	 *
	 * @return void
	 */
	private function maybe_signal_remote_command( array $response ): void {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			$header = wp_remote_retrieve_header( $response, 'x-netivo-remote-command-requested' );
			if ( is_string( $header ) && '1' === trim( $header ) ) {
				do_action( 'netivo_action_logger_mu_remote_command_requested' );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Shared bisection logic behind deliver() and deliver_errors(): sends one
	 * batch via `$send`, and on a partial rejection, recursively splits it so
	 * only the events the API actually refuses are given up.
	 *
	 * @param array<int|string, array<string, mixed>|object> $events Serialized events keyed by caller ID.
	 * @param callable(array<int|string, array<string, mixed>|object>): DeliveryResult $send Sends one batch.
	 * @param int|null $deadline Optional Unix timestamp deadline for background bisection.
	 *
	 * @return array{delivered: array<int, int|string>, failed: array<int, int|string>, rejected: array<int, int|string>, result: DeliveryResult}
	 */
	private function deliver_with( array $events, callable $send, ?int $deadline = null ): array {
		$report = [
			'delivered' => [],
			'failed'    => [],
			'rejected'  => [],
			'result'    => new DeliveryResult( DeliveryResult::DELIVERED ),
		];
		if ( [] === $events ) {
			return $report;
		}

		if ( null !== $deadline && time() >= $deadline ) {
			$report['failed'] = array_keys( $events );
			$report['result'] = new DeliveryResult( DeliveryResult::RETRY, null, 'Worker time budget exhausted; kept in queue.' );

			return $report;
		}

		if ( ! RequestFinisher::is_background() && $this->web_requests >= self::WEB_REQUEST_BUDGET ) {
			$report['failed']  = array_keys( $events );
			$report['result']  = new DeliveryResult( DeliveryResult::RETRY, null, 'Request budget exhausted; queued for the worker.' );

			return $report;
		}
		++$this->web_requests;

		$result = $send( $events );

		if ( $result->is_delivered() ) {
			$report['delivered'] = array_keys( $events );

			return $report;
		}

		if ( DeliveryResult::REJECTED !== $result->status() || 1 === count( $events ) ) {
			$bucket            = DeliveryResult::REJECTED === $result->status() ? 'rejected' : 'failed';
			$report[ $bucket ] = array_keys( $events );
			$report['result']  = $result;

			return $report;
		}

		$half = intdiv( count( $events ), 2 );
		foreach ( [ array_slice( $events, 0, $half, true ), array_slice( $events, $half, null, true ) ] as $part ) {
			$sub = $this->deliver_with( $part, $send, $deadline );

			$report['delivered'] = array_merge( $report['delivered'], $sub['delivered'] );
			$report['failed']    = array_merge( $report['failed'], $sub['failed'] );
			$report['rejected']  = array_merge( $report['rejected'], $sub['rejected'] );
			if ( ! $sub['result']->is_delivered() ) {
				$report['result'] = $sub['result'];
			}
			if ( DeliveryResult::REJECTED !== $sub['result']->status() && ! $sub['result']->is_delivered() ) {
				// The API became unavailable mid-way: keep everything not yet sent.
				$remaining          = array_diff_key( $events, array_flip( array_merge( $report['delivered'], $report['failed'], $report['rejected'] ) ) );
				$report['failed']   = array_merge( $report['failed'], array_keys( $remaining ) );
				break;
			}
		}

		return $report;
	}
}
