<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Performance;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Payload\Redactor;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\RequestFinisher;
use Netivo\ActionLoggerMU\Vitals\Collector as VitalsCollector;
use ReflectionObject;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class MemoryProfiler
 *
 * Opt-in memory breakdown profiler for WordPress requests. Because the MU plugin
 * boots before regular plugins, it measures per-plugin boot memory deltas via
 * `plugin_loaded` alongside lifecycle checkpoints, included file counts, largest
 * `autoload` options (names & sizes only), and internal object-cache groups.
 */
class MemoryProfiler {

	/**
	 * Transient tracking recent profile dispatches for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_mu_action_logger_mem_prof_cap';

	/**
	 * Maximum memory profile snapshots sent per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 6;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Client package identifier sent to the API.
	 */
	private const CLIENT_PACKAGE = 'wp-mu-plugin';

	/**
	 * WordPress lifecycle hooks tracked from MU bootstrap onward.
	 *
	 * @var string[]
	 */
	private const PHASE_HOOKS = [
		'muplugins_loaded',
		'plugins_loaded',
		'after_setup_theme',
		'init',
		'wp_loaded',
		'admin_init',
		'rest_api_init',
		'wp',
		'template_redirect',
		'wp_head',
		'wp_footer',
	];

	/**
	 * Resolved configuration once booted.
	 *
	 * @var Config|null
	 */
	private ?Config $config = null;

	/**
	 * Ingestion API client once booted.
	 *
	 * @var Client|null
	 */
	private ?Client $client = null;

	/**
	 * Remote profiler settings cache.
	 *
	 * @var MemoryProfilerRemoteConfig|null
	 */
	private ?MemoryProfilerRemoteConfig $remote = null;

	/**
	 * Optional front-end Web Vitals collector used for `page_type` classification.
	 *
	 * @var VitalsCollector|null
	 */
	private ?VitalsCollector $vitals_collector = null;

	/**
	 * Whether early lifecycle hooks have been attached.
	 *
	 * @var bool
	 */
	private bool $early_registered = false;

	/**
	 * Whether shutdown reporting has been attached.
	 *
	 * @var bool
	 */
	private bool $shutdown_attached = false;

	/**
	 * Whether `plugin_loaded` tracking has been attached.
	 *
	 * @var bool
	 */
	private bool $plugin_hook_attached = false;

	/**
	 * Memory usage in bytes captured at previous lifecycle phase checkpoint.
	 *
	 * @var int
	 */
	private int $last_phase_memory = 0;

	/**
	 * Memory usage in bytes captured right before the next regular plugin loaded.
	 *
	 * @var int
	 */
	private int $last_plugin_memory = 0;

	/**
	 * Recorded lifecycle phases in execution order.
	 *
	 * @var array<int, array{phase: string, memory_mb: float, delta_kb: float, peak_mb: float}>
	 */
	private array $phases = [];

	/**
	 * Phase names already recorded for this request.
	 *
	 * @var array<string, bool>
	 */
	private array $recorded_phases = [];

	/**
	 * Phase hooks already registered on WordPress.
	 *
	 * @var array<string, bool>
	 */
	private array $hooked_phases = [];

	/**
	 * Per-plugin boot memory deltas in bytes keyed by plugin slug.
	 *
	 * @var array<string, int>
	 */
	private array $plugin_deltas = [];

	/**
	 * Registers lightweight lifecycle & `plugin_loaded` checkpoints before regular plugins load.
	 * Never throws.
	 *
	 * @param Config|null $early_config Optional pre-boot configuration (constants only).
	 *
	 * @return void
	 */
	public function register_early( ?Config $early_config = null ): void {
		if ( $this->early_registered ) {
			return;
		}
		$this->early_registered = true;

		try {
			$cfg    = $early_config ?? Config::from_constants_only();
			$policy = $this->resolve_policy( $cfg, null, time() );
			if ( 'off' === $policy['mode'] ) {
				return;
			}

			$this->start_phase_tracking();
			$this->start_plugin_tracking();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches resolved dependencies and the late `shutdown` reporter once booted. Never throws.
	 *
	 * @param Config                     $config           Resolved plugin configuration.
	 * @param Client                     $client           Ingestion API client.
	 * @param MemoryProfilerRemoteConfig $remote           Remote profiler settings cache.
	 * @param VitalsCollector|null       $vitals_collector Optional front-end collector for page_type.
	 *
	 * @return void
	 */
	public function attach(
		Config $config,
		Client $client,
		MemoryProfilerRemoteConfig $remote,
		?VitalsCollector $vitals_collector = null
	): void {
		$this->config           = $config;
		$this->client           = $client;
		$this->remote           = $remote;
		$this->vitals_collector = $vitals_collector;

		try {
			if ( ! $config->is_active() ) {
				return;
			}

			$policy = $this->resolve_policy( $config, $remote, time() );
			if ( 'off' !== $policy['mode'] ) {
				$this->start_phase_tracking();
			}

			if ( ! $this->shutdown_attached ) {
				$this->shutdown_attached = true;
				add_action( 'shutdown', [ $this, 'run' ], 998, 0 );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Shutdown callback; never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->record();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Records a lifecycle phase checkpoint when its WordPress action finishes.
	 *
	 * @param string $phase Lifecycle hook name.
	 *
	 * @return void
	 */
	public function record_phase( string $phase ): void {
		try {
			if ( 'muplugins_loaded' === $phase ) {
				$this->last_plugin_memory = memory_get_usage( false );
			}

			if ( isset( $this->recorded_phases[ $phase ] ) || count( $this->phases ) >= 24 ) {
				return;
			}
			$this->recorded_phases[ $phase ] = true;

			$current                 = memory_get_usage( false );
			$delta_kb                = round( ( $current - $this->last_phase_memory ) / 1024, 2 );
			$this->last_phase_memory = $current;

			$this->phases[] = [
				'phase'     => $phase,
				'memory_mb' => round( $current / 1048576, 2 ),
				'delta_kb'  => $delta_kb,
				'peak_mb'   => round( memory_get_peak_usage( false ) / 1048576, 2 ),
			];
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attributes memory allocated while loading a single regular WordPress plugin.
	 *
	 * @param string    $plugin       Absolute path to the plugin main file passed by `plugin_loaded`.
	 * @param ?int      $memory_after Optional memory usage override (in bytes) for unit tests.
	 *
	 * @return void
	 */
	public function record_plugin_loaded( string $plugin, ?int $memory_after = null ): void {
		try {
			$current = $memory_after ?? memory_get_usage( false );
			if ( 0 === $this->last_plugin_memory ) {
				$this->last_plugin_memory = $current;
			}

			$delta                    = $current - $this->last_plugin_memory;
			$this->last_plugin_memory = $current;

			$slug                         = self::plugin_slug_from_path( $plugin );
			$this->plugin_deltas[ $slug ] = ( $this->plugin_deltas[ $slug ] ?? 0 ) + $delta;
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Evaluates trigger conditions, enforces rate cap & non-blocking SAPI check,
	 * builds the breakdown payload, and dispatches it to the API.
	 *
	 * Optional parameters allow deterministic unit testing without mutating PHP INI.
	 *
	 * @param int|null    $memory_peak_bytes      Override for `memory_get_peak_usage(false)`.
	 * @param int|null    $memory_peak_real_bytes Override for `memory_get_peak_usage(true)`.
	 * @param string|null $memory_limit_raw       Override for `ini_get('memory_limit')`.
	 * @param float|null  $now                    Override for `microtime(true)`.
	 *
	 * @return array<string, mixed>|null Dispatched profile payload, or null when skipped.
	 */
	public function record(
		?int $memory_peak_bytes = null,
		?int $memory_peak_real_bytes = null,
		?string $memory_limit_raw = null,
		?float $now = null
	): ?array {
		if ( null === $this->config || null === $this->client || ! $this->config->is_active() ) {
			return null;
		}

		$now_ts = null !== $now ? (int) $now : time();
		$policy = $this->resolve_policy( $this->config, $this->remote, $now_ts );
		$mode   = $policy['mode'];
		if ( 'off' === $mode ) {
			return null;
		}

		$limit_raw       = $memory_limit_raw ?? (string) ini_get( 'memory_limit' );
		$limit_bytes     = ResourcePressureMonitor::parse_bytes( $limit_raw );
		$peak_bytes      = $memory_peak_bytes ?? memory_get_peak_usage( false );
		$peak_real_bytes = $memory_peak_real_bytes ?? memory_get_peak_usage( true );
		$percent         = $limit_bytes > 0 ? round( ( $peak_real_bytes / $limit_bytes ) * 100, 2 ) : null;

		if ( 'on_pressure' === $mode ) {
			if ( null === $percent || $percent < $policy['threshold_percent'] ) {
				return null;
			}
			$trigger_reason = 'pressure';
		} else {
			$trigger_reason = 'debug_window';
		}

		if ( ! $this->has_rate_cap_budget() ) {
			return null;
		}
		if ( ! RequestFinisher::finish() ) {
			return null;
		}

		$this->increment_rate_cap();

		$profile = $this->build_profile(
			$trigger_reason,
			$peak_bytes,
			$peak_real_bytes,
			$limit_bytes,
			$percent,
			$now
		);

		$this->client->send_memory_profiles( [ $profile ] );

		return $profile;
	}

	/**
	 * Builds the full sanitized memory breakdown payload for ingestion.
	 *
	 * @param string     $trigger_reason  `pressure` or `debug_window`.
	 * @param int        $peak_bytes      Emalloc peak bytes.
	 * @param int        $peak_real_bytes Real allocator peak bytes.
	 * @param int        $limit_bytes     Configured memory_limit in bytes (0 = unlimited).
	 * @param float|null $percent         Peak real percentage of memory_limit.
	 * @param float|null $now             Optional microtime override.
	 *
	 * @return array<string, mixed>
	 */
	public function build_profile(
		string $trigger_reason,
		int $peak_bytes,
		int $peak_real_bytes,
		int $limit_bytes,
		?float $percent,
		?float $now = null
	): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via wp_parse_url below.
		$raw_uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$url_path = (string) wp_parse_url( 'https://placeholder.local/' . ltrim( $raw_uri, '/' ), PHP_URL_PATH );
		if ( '' === $url_path ) {
			$url_path = '/';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized with strtoupper/preg_replace.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );
		if ( '' === $method ) {
			$method = 'GET';
		}

		$context   = $this->request_context();
		$page_type = null;
		if ( 'front' === $context && null !== $this->vitals_collector ) {
			$page_type = $this->vitals_collector->page_context()['type'];
		}

		$status_raw  = http_response_code();
		$status_code = is_int( $status_raw ) && $status_raw >= 100 && $status_raw <= 599 ? $status_raw : null;

		$elapsed_ms = null;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_SERVER['REQUEST_TIME_FLOAT'] is numeric runtime timing.
		if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			$elapsed_ms = max( 0, (int) round( ( ( $now ?? microtime( true ) ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 ) );
		}

		$autoload        = $this->collect_autoload();
		$plugin_measured = [] !== $this->plugin_deltas;
		$plugins         = $this->collect_plugins( $plugin_measured );
		$phases          = $this->collect_phases( $peak_bytes );

		return [
			'url_path'               => substr( Redactor::mask_credentials( $url_path ), 0, 500 ),
			'http_method'            => substr( $method, 0, 16 ),
			'context'                => $context,
			'page_type'              => $page_type,
			'status_code'            => $status_code,
			'trigger_reason'         => $trigger_reason,
			'client_package'         => self::CLIENT_PACKAGE,
			'elapsed_ms'             => $elapsed_ms,
			'memory_peak_mb'         => round( $peak_bytes / 1048576, 2 ),
			'memory_peak_real_mb'    => round( $peak_real_bytes / 1048576, 2 ),
			'memory_limit_mb'        => $limit_bytes > 0 ? round( $limit_bytes / 1048576, 2 ) : null,
			'memory_percent'         => $percent,
			'autoload_total_kb'      => $autoload['total_kb'],
			'autoload_count'         => $autoload['count'],
			'db_queries'             => function_exists( 'get_num_queries' ) ? (int) get_num_queries() : null,
			'hook_count'             => isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ? count( $GLOBALS['wp_filter'] ) : null,
			'object_cache_dropin'    => function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache(),
			'plugin_memory_measured' => $plugin_measured,
			'phases'                 => $phases,
			'plugins'                => $plugins,
			'top_autoload'           => $autoload['top'],
			'object_cache_groups'    => $this->collect_object_cache_groups(),
			'occurred_at'            => gmdate( 'c' ),
		];
	}

	/**
	 * Extracts a plugin slug from a plugin main-file path.
	 *
	 * @param string $plugin Plugin path passed to `plugin_loaded`.
	 *
	 * @return string
	 */
	public static function plugin_slug_from_path( string $plugin ): string {
		$normalized = str_replace( '\\', '/', $plugin );
		if ( 1 === preg_match( '#/(?:wp-content/)?plugins/([^/]+)/#i', $normalized, $matches ) ) {
			return $matches[1];
		}

		$base = basename( $normalized, '.php' );

		return '' !== $base ? $base : 'unknown';
	}

	/**
	 * Resolves effective profiler mode and threshold, letting local Config constants/filters
	 * override the remote dashboard policy and honoring debug-window expiration.
	 *
	 * @param Config                          $config Loaded or constant-only config.
	 * @param MemoryProfilerRemoteConfig|null $remote Remote config instance, or null to read option directly.
	 * @param int                             $now    Current Unix timestamp.
	 *
	 * @return array{mode: string, threshold_percent: int}
	 */
	private function resolve_policy( Config $config, ?MemoryProfilerRemoteConfig $remote, int $now ): array {
		$stored = null !== $remote ? $remote->stored() : MemoryProfilerRemoteConfig::read_option();

		$mode = $config->memory_profiler_mode();
		if ( null === $mode ) {
			$mode = $stored['mode'];
			if ( 'debug_window' === $mode && $stored['expires_at'] > 0 && $stored['expires_at'] <= $now ) {
				$mode = 'off';
			}
		}

		$threshold = $config->memory_profiler_threshold_percent() ?? $stored['threshold_percent'];

		return [
			'mode'              => $mode,
			'threshold_percent' => $threshold,
		];
	}

	/**
	 * Attaches lifecycle hook observers that have not been hooked yet.
	 *
	 * @return void
	 */
	private function start_phase_tracking(): void {
		if ( 0 === $this->last_phase_memory ) {
			$this->last_phase_memory = memory_get_usage( false );
		}

		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		foreach ( self::PHASE_HOOKS as $hook ) {
			if ( isset( $this->hooked_phases[ $hook ] ) ) {
				continue;
			}
			$this->hooked_phases[ $hook ] = true;
			add_action( $hook, fn () => $this->record_phase( $hook ), 999999, 0 );
		}
	}

	/**
	 * Hooks `plugin_loaded` once so each regular plugin's boot allocation is measured.
	 *
	 * @return void
	 */
	private function start_plugin_tracking(): void {
		if ( $this->plugin_hook_attached || ! function_exists( 'add_action' ) ) {
			return;
		}
		$this->plugin_hook_attached = true;
		$this->last_plugin_memory   = memory_get_usage( false );

		add_action( 'plugin_loaded', [ $this, 'record_plugin_loaded' ], 10, 1 );
	}

	/**
	 * Appends a final `shutdown` checkpoint and returns up to 25 phases.
	 *
	 * @param int $peak_bytes Emalloc peak bytes.
	 *
	 * @return array<int, array{phase: string, memory_mb: float, delta_kb: float, peak_mb: float}>
	 */
	private function collect_phases( int $peak_bytes ): array {
		$phases = $this->phases;
		if ( ! isset( $this->recorded_phases['shutdown'] ) && count( $phases ) < 25 ) {
			$current  = memory_get_usage( false );
			$phases[] = [
				'phase'     => 'shutdown',
				'memory_mb' => round( $current / 1048576, 2 ),
				'delta_kb'  => round( ( $current - $this->last_phase_memory ) / 1024, 2 ),
				'peak_mb'   => round( $peak_bytes / 1048576, 2 ),
			];
		}

		return array_slice( $phases, 0, 25 );
	}

	/**
	 * Merges `plugin_loaded` boot memory deltas with included PHP file counts per plugin slug.
	 *
	 * @param bool $plugin_measured Whether `plugin_loaded` deltas were captured.
	 *
	 * @return array<int, array{slug: string, memory_delta_kb: float|null, included_files: int}>
	 */
	private function collect_plugins( bool $plugin_measured ): array {
		$counts = [];
		foreach ( get_included_files() as $file ) {
			if ( 1 === preg_match( '#[/\\\\](?:wp-content[/\\\\])?plugins[/\\\\]([^/\\\\]+)#i', $file, $matches ) ) {
				$slug            = $matches[1];
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			}
		}

		$slugs = array_unique( array_merge( array_keys( $this->plugin_deltas ), array_keys( $counts ) ) );
		$items = [];
		foreach ( $slugs as $slug ) {
			$delta_kb = $plugin_measured && isset( $this->plugin_deltas[ $slug ] )
				? round( $this->plugin_deltas[ $slug ] / 1024, 2 )
				: null;

			$items[] = [
				'slug'            => substr( Redactor::mask_credentials( (string) $slug ), 0, 160 ),
				'memory_delta_kb' => $delta_kb,
				'included_files'  => $counts[ $slug ] ?? 0,
			];
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				$a_delta = $a['memory_delta_kb'] ?? -999999.0;
				$b_delta = $b['memory_delta_kb'] ?? -999999.0;
				if ( $a_delta !== $b_delta ) {
					return $b_delta <=> $a_delta;
				}

				return $b['included_files'] <=> $a['included_files'];
			}
		);

		return array_slice( $items, 0, 30 );
	}

	/**
	 * Summarizes `autoload` options already loaded in memory (names and sizes only, never values).
	 *
	 * @return array{total_kb: float|null, count: int|null, top: array<int, array{name: string, size_kb: float}>}
	 */
	private function collect_autoload(): array {
		if ( ! function_exists( 'wp_load_alloptions' ) ) {
			return [ 'total_kb' => null, 'count' => null, 'top' => [] ];
		}

		$alloptions = wp_load_alloptions();

		$total_bytes = 0;
		$entries     = [];

		foreach ( $alloptions as $name => $value ) {
			$bytes        = is_string( $value ) ? strlen( $value ) : self::estimate_bytes( $value );
			$total_bytes += $bytes;
			$entries[]    = [
				'name'    => substr( Redactor::mask_credentials( (string) $name ), 0, 200 ),
				'size_kb' => round( $bytes / 1024, 2 ),
			];
		}

		usort( $entries, static fn ( array $a, array $b ): int => $b['size_kb'] <=> $a['size_kb'] );

		return [
			'total_kb' => round( $total_bytes / 1024, 2 ),
			'count'    => count( $alloptions ),
			'top'      => array_slice( $entries, 0, 15 ),
		];
	}

	/**
	 * Estimates memory held inside WordPress's in-process `$wp_object_cache` groups.
	 *
	 * @return array<int, array{group: string, items: int, approx_kb: float}>
	 */
	private function collect_object_cache_groups(): array {
		if ( ! isset( $GLOBALS['wp_object_cache'] ) || ! is_object( $GLOBALS['wp_object_cache'] ) ) {
			return [];
		}

		try {
			$ref = new ReflectionObject( $GLOBALS['wp_object_cache'] );
			if ( ! $ref->hasProperty( 'cache' ) ) {
				return [];
			}
			$raw = $ref->getProperty( 'cache' )->getValue( $GLOBALS['wp_object_cache'] );
		} catch ( Throwable $e ) {
			unset( $e );

			return [];
		}

		if ( ! is_array( $raw ) ) {
			return [];
		}

		$groups = [];
		foreach ( $raw as $group => $entries ) {
			if ( ! is_array( $entries ) ) {
				continue;
			}
			$count      = count( $entries );
			$sample_cap = 200;
			$sampled    = 0;
			$bytes      = 0;
			foreach ( $entries as $entry ) {
				$bytes += self::estimate_bytes( $entry );
				++$sampled;
				if ( $sampled >= $sample_cap ) {
					break;
				}
			}
			if ( $sampled > 0 && $count > $sampled ) {
				$bytes = (int) round( $bytes * ( $count / $sampled ) );
			}

			$groups[] = [
				'group'     => substr( Redactor::mask_credentials( (string) $group ), 0, 160 ),
				'items'     => $count,
				'approx_kb' => round( $bytes / 1024, 2 ),
			];
		}

		usort( $groups, static fn ( array $a, array $b ): int => $b['approx_kb'] <=> $a['approx_kb'] );

		return array_slice( $groups, 0, 10 );
	}

	/**
	 * Bounded recursive byte-size estimator (avoids `serialize()` overhead and warnings).
	 *
	 * @param mixed $value  Value to measure.
	 * @param int   $depth  Current recursion depth.
	 * @param int   $budget Remaining node visits allowed.
	 *
	 * @return int
	 */
	public static function estimate_bytes( mixed $value, int $depth = 0, int &$budget = 256 ): int {
		if ( $budget <= 0 ) {
			return 0;
		}
		--$budget;

		if ( is_string( $value ) ) {
			return strlen( $value ) + 24;
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return 16;
		}
		if ( $depth >= 4 ) {
			return 64;
		}

		$items = is_object( $value ) ? get_object_vars( $value ) : ( is_array( $value ) ? $value : null );
		if ( null === $items ) {
			return 32;
		}

		$bytes = 64;
		foreach ( $items as $key => $inner ) {
			if ( $budget <= 0 ) {
				break;
			}
			$bytes += ( is_string( $key ) ? strlen( $key ) : 8 ) + self::estimate_bytes( $inner, $depth + 1, $budget );
		}

		return $bytes;
	}

	/**
	 * Checks whether the 5-minute client-side rate cap allows sending another snapshot.
	 *
	 * @return bool
	 */
	private function has_rate_cap_budget(): bool {
		if ( ! function_exists( 'get_transient' ) ) {
			return true;
		}

		try {
			return (int) get_transient( self::RATE_CAP_TRANSIENT ) < self::RATE_CAP_LIMIT;
		} catch ( Throwable $e ) {
			unset( $e );

			return true;
		}
	}

	/**
	 * Increments the 5-minute client-side rate cap transient.
	 *
	 * @return void
	 */
	private function increment_rate_cap(): void {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return;
		}

		try {
			$recent = (int) get_transient( self::RATE_CAP_TRANSIENT );
			set_transient( self::RATE_CAP_TRANSIENT, $recent + 1, self::RATE_CAP_WINDOW_SECONDS );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolves the execution context (`cron`, `cli`, `ajax`, `rest`, `admin`, or `front`).
	 *
	 * @return string
	 */
	private function request_context(): string {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return 'admin';
		}

		return 'front';
	}
}
