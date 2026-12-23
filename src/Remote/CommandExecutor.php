<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Remote;

use Automatic_Upgrader_Skin;
use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Health\CronMonitor;
use Netivo\ActionLoggerMU\Payload\Actor;
use Netivo\ActionLoggerMU\Payload\EventPayload;
use Netivo\ActionLoggerMU\Performance\MemoryProfilerRemoteConfig;
use Netivo\ActionLoggerMU\Security\FileIntegrityMonitor;
use Netivo\ActionLoggerMU\Transport\CollectionRemoteConfig;
use Netivo\ActionLoggerMU\Transport\EventSink;
use Netivo\ActionLoggerMU\Vitals\RemoteConfig as VitalsRemoteConfig;
use Plugin_Upgrader;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class CommandExecutor
 *
 * Executes dashboard-triggered remote WordPress maintenance actions safely,
 * catching every error and recording an audit event for each run.
 */
class CommandExecutor {

	/**
	 * Maximum failed or stuck Action Scheduler rows processed per invocation.
	 */
	private const AS_BATCH_LIMIT = 50;

	/**
	 * Plugin file path pattern (e.g. `woocommerce/woocommerce.php` or `hello.php`).
	 */
	private const PLUGIN_FILE_RE = '/^[a-z0-9._-]+(?:\/[a-z0-9._-]+)?\.php$/i';

	/**
	 * CommandExecutor constructor.
	 *
	 * @param Config                          $config                 Module configuration.
	 * @param EventSink                       $sink                   Audit event sink.
	 * @param CronMonitor|null                $cron_monitor           Optional health snapshot reporter.
	 * @param FileIntegrityMonitor|null       $file_integrity         Optional file integrity monitor.
	 * @param VitalsRemoteConfig|null         $vitals_remote          Optional Web Vitals remote config.
	 * @param CollectionRemoteConfig|null     $collection_remote      Optional collection remote config.
	 * @param MemoryProfilerRemoteConfig|null $memory_profiler_remote Optional memory profiler remote config.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly EventSink $sink,
		private readonly ?CronMonitor $cron_monitor = null,
		private readonly ?FileIntegrityMonitor $file_integrity = null,
		private readonly ?VitalsRemoteConfig $vitals_remote = null,
		private readonly ?CollectionRemoteConfig $collection_remote = null,
		private readonly ?MemoryProfilerRemoteConfig $memory_profiler_remote = null
	) {
	}

	/**
	 * Runs one remote maintenance command and logs an audit event.
	 *
	 * @param string               $action Action slug.
	 * @param array<string, mixed> $params Optional validated parameters.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	public function execute( string $action, array $params = [] ): array {
		try {
			$outcome = match ( $action ) {
				'flush_cache'          => $this->flush_cache(),
				'flush_rewrites'       => $this->flush_rewrites(),
				'purge_transients'     => $this->purge_transients(),
				'run_cron'             => $this->run_cron(),
				'retry_failed_as'      => $this->retry_failed_as( $params ),
				'sync_now'             => $this->sync_now(),
				'rebaseline_integrity' => $this->rebaseline_integrity(),
				'update_wp_plugin'     => $this->update_wp_plugin( $params ),
				default                => [
					'success' => false,
					'result'  => [],
					'error'   => 'Unsupported remote command action.',
				],
			};
		} catch ( Throwable $e ) {
			$outcome = [
				'success' => false,
				'result'  => [],
				'error'   => $this->truncate( $e->getMessage(), 500 ),
			];
		}

		$this->record_audit( $action, $params, $outcome );

		return $outcome;
	}

	/**
	 * Flushes WordPress object cache and known page cache layers.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function flush_cache(): array {
		$flushed = [];

		if ( function_exists( 'wp_cache_flush' ) ) {
			$ok = (bool) wp_cache_flush();
			if ( $ok ) {
				$flushed[] = 'object_cache';
			}
		}

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$flushed[] = 'wp_rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$flushed[] = 'w3tc';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$flushed[] = 'wp_super_cache';
		}
		if ( function_exists( 'has_action' ) && has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
			$flushed[] = 'litespeed';
		}
		if ( function_exists( 'has_action' ) && has_action( 'rt_nginx_helper_purge_all' ) ) {
			do_action( 'rt_nginx_helper_purge_all' );
			$flushed[] = 'nginx_helper';
		}

		return [
			'success' => true,
			'result'  => [ 'flushed' => $flushed ],
			'error'   => '',
		];
	}

	/**
	 * Flushes WordPress rewrite rules (permalinks).
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function flush_rewrites(): array {
		if ( ! function_exists( 'flush_rewrite_rules' ) ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'flush_rewrite_rules() is unavailable.',
			];
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Explicit operator-triggered remote command only, never runs during normal page loads.
		flush_rewrite_rules( true );

		return [
			'success' => true,
			'result'  => [ 'flushed' => true ],
			'error'   => '',
		];
	}

	/**
	 * Deletes expired transients using WordPress core's safe helper.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function purge_transients(): array {
		if ( ! function_exists( 'delete_expired_transients' ) ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'delete_expired_transients() is unavailable.',
			];
		}

		delete_expired_transients( true );

		return [
			'success' => true,
			'result'  => [ 'purged' => true ],
			'error'   => '',
		];
	}

	/**
	 * Triggers `wp-cron.php` immediately via `spawn_cron()`.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function run_cron(): array {
		if ( ! function_exists( 'spawn_cron' ) ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'spawn_cron() is unavailable.',
			];
		}

		$spawned = (bool) spawn_cron( time() );

		return [
			'success' => true,
			'result'  => [ 'spawned' => $spawned ],
			'error'   => '',
		];
	}

	/**
	 * Re-queues up to 50 failed Action Scheduler jobs and unlocks up to 50 stuck
	 * `in-progress` rows older than 15 minutes.
	 *
	 * @param array<string, mixed> $params Optional `hook` filter.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function retry_failed_as( array $params ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'WordPress database handle is unavailable.',
			];
		}

		$table = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bounded maintenance on Action Scheduler table has no core bulk API.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'Action Scheduler table not found.',
			];
		}

		$hook = isset( $params['hook'] ) && is_string( $params['hook'] ) ? trim( $params['hook'] ) : '';
		if ( '' !== $hook ) {
			$retried = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'pending', claim_id = 0 WHERE status = 'failed' AND hook = %s ORDER BY scheduled_date_gmt ASC LIMIT %d",
					$table,
					$hook,
					self::AS_BATCH_LIMIT
				)
			);
		} else {
			$retried = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'pending', claim_id = 0 WHERE status = 'failed' ORDER BY scheduled_date_gmt ASC LIMIT %d",
					$table,
					self::AS_BATCH_LIMIT
				)
			);
		}

		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - ( 15 * MINUTE_IN_SECONDS ) );
		$unlocked = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'pending', claim_id = 0 WHERE status = 'in-progress' AND last_attempt_gmt < %s LIMIT %d",
				$table,
				$cutoff,
				self::AS_BATCH_LIMIT
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return [
			'success' => true,
			'result'  => [
				'retried'  => max( 0, $retried ),
				'unlocked' => max( 0, $unlocked ),
			],
			'error'   => '',
		];
	}

	/**
	 * Pulls fresh remote settings and pushes an immediate health snapshot.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function sync_now(): array {
		$synced = [];

		if ( null !== $this->vitals_remote && $this->vitals_remote->refresh() ) {
			$synced[] = 'vitals_config';
		}
		if ( null !== $this->collection_remote && $this->collection_remote->refresh() ) {
			$synced[] = 'collection_config';
		}
		if ( null !== $this->memory_profiler_remote && $this->memory_profiler_remote->refresh() ) {
			$synced[] = 'memory_profiler_config';
		}
		if ( null !== $this->cron_monitor ) {
			$this->cron_monitor->report( true );
			$synced[] = 'health_snapshot';
		}

		return [
			'success' => true,
			'result'  => [ 'synced' => $synced ],
			'error'   => '',
		];
	}

	/**
	 * Re-baselines the file integrity monitor to the current filesystem state.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function rebaseline_integrity(): array {
		if ( null === $this->file_integrity ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'File integrity monitor is not active on this site.',
			];
		}

		return [
			'success' => true,
			'result'  => $this->file_integrity->rebaseline(),
			'error'   => '',
		];
	}

	/**
	 * Updates a single regular WordPress plugin from the cached `update_plugins` transient.
	 *
	 * @param array<string, mixed> $params Must contain `plugin` file path.
	 *
	 * @return array{success: bool, result: array<string, mixed>, error: string}
	 */
	private function update_wp_plugin( array $params ): array {
		$file_mod_allowed = ! function_exists( 'wp_is_file_mod_allowed' ) || wp_is_file_mod_allowed( 'netivo_action_logger_mu_update' );
		if ( ! $this->config->remote_update_enabled() || ! $file_mod_allowed ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'Remote updates are disabled on this site (NETIVO_ACTION_LOGGER_MU_REMOTE_UPDATE or DISALLOW_FILE_MODS).',
			];
		}

		$plugin = isset( $params['plugin'] ) && is_string( $params['plugin'] ) ? trim( $params['plugin'] ) : '';
		if ( '' === $plugin || strlen( $plugin ) > 200 || str_contains( $plugin, '..' ) || 1 !== preg_match( self::PLUGIN_FILE_RE, $plugin ) ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'Invalid plugin file path.',
			];
		}

		$transient = function_exists( 'get_site_transient' ) ? get_site_transient( 'update_plugins' ) : false;
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) || ! isset( $transient->response[ $plugin ] ) ) {
			return [
				'success' => false,
				'result'  => [],
				'error'   => 'No pending update is available for this plugin.',
			];
		}

		$checked     = ( isset( $transient->checked ) && is_array( $transient->checked ) ) ? $transient->checked : [];
		$old_version = isset( $checked[ $plugin ] ) && is_string( $checked[ $plugin ] ) ? $checked[ $plugin ] : '';
		$offer       = $transient->response[ $plugin ];
		$new_version = ( is_object( $offer ) && isset( $offer->new_version ) && is_string( $offer->new_version ) ) ? $offer->new_version : '';

		if ( ! class_exists( 'Plugin_Upgrader' ) || ! class_exists( 'Automatic_Upgrader_Skin' ) ) {
			if ( defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/class-wp-upgrader.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			} else {
				return [
					'success' => false,
					'result'  => [],
					'error'   => 'WordPress Plugin_Upgrader is unavailable.',
				];
			}
		}

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$upgraded = $upgrader->upgrade( $plugin );

		if ( $upgraded instanceof WP_Error ) {
			return [
				'success' => false,
				'result'  => [ 'plugin' => $plugin ],
				'error'   => $this->truncate( $upgraded->get_error_message(), 500 ),
			];
		}

		if ( ! $upgraded ) {
			return [
				'success' => false,
				'result'  => [ 'plugin' => $plugin ],
				'error'   => 'Plugin upgrade failed or filesystem is not writable.',
			];
		}

		return [
			'success' => true,
			'result'  => [
				'plugin'      => $plugin,
				'old_version' => $old_version,
				'new_version' => $new_version,
			],
			'error'   => '',
		];
	}

	/**
	 * Records an audit log entry describing the executed remote command.
	 *
	 * @param string                                                      $action  Command action slug.
	 * @param array<string, mixed>                                        $params  Command parameters.
	 * @param array{success: bool, result: array<string, mixed>, error: string} $outcome Execution result.
	 *
	 * @return void
	 */
	private function record_audit( string $action, array $params, array $outcome ): void {
		try {
			$this->sink->dispatch(
				EventPayload::create(
					'system',
					'remote_command_executed',
					Actor::anonymous( 'remote-command' ),
					[
						'type'  => 'remote_command',
						'title' => $action,
						'slug'  => $action,
					],
					null,
					[
						'success' => $outcome['success'],
						'params'  => $params,
						'result'  => $outcome['result'],
						'error'   => $outcome['error'],
					],
					$outcome['success'] ? 'info' : 'warning'
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Truncates a string to `$max` UTF-8 characters.
	 *
	 * @param string $value Input string.
	 * @param int    $max   Maximum character length.
	 *
	 * @return string
	 */
	private function truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max, 'UTF-8' );
		}

		return strlen( $value ) > $max ? substr( $value, 0, $max ) : $value;
	}
}
