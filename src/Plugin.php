<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU;

use Netivo\ActionLoggerMU\Admin\Admin;
use Netivo\ActionLoggerMU\Cli\ErrorLogCommand;
use Netivo\ActionLoggerMU\Cli\VitalsCommand;
use Netivo\ActionLoggerMU\ErrorLog\DatabaseErrorMonitor;
use Netivo\ActionLoggerMU\ErrorLog\EmergencyFatalReporter;
use Netivo\ActionLoggerMU\ErrorLog\EndpointFailureMonitor;
use Netivo\ActionLoggerMU\ErrorLog\ErrorCollector;
use Netivo\ActionLoggerMU\ErrorLog\FatalContextCollector;
use Netivo\ActionLoggerMU\ErrorLog\FileScanner;
use Netivo\ActionLoggerMU\ErrorLog\FileTailer;
use Netivo\ActionLoggerMU\ErrorLog\LogParser;
use Netivo\ActionLoggerMU\ErrorLog\RuntimeInterceptor;
use Netivo\ActionLoggerMU\Health\CronMonitor;
use Netivo\ActionLoggerMU\Listeners\AbstractListener;
use Netivo\ActionLoggerMU\Listeners\AuthListener;
use Netivo\ActionLoggerMU\Listeners\ContentListener;
use Netivo\ActionLoggerMU\Listeners\EventFilter;
use Netivo\ActionLoggerMU\Listeners\HttpFailureListener;
use Netivo\ActionLoggerMU\Listeners\MailListener;
use Netivo\ActionLoggerMU\Listeners\SettingsListener;
use Netivo\ActionLoggerMU\Listeners\SystemListener;
use Netivo\ActionLoggerMU\Listeners\UserListener;
use Netivo\ActionLoggerMU\Listeners\WooCommerceListener;
use Netivo\ActionLoggerMU\Performance\ExternalCallCollector;
use Netivo\ActionLoggerMU\Performance\HookProfiler;
use Netivo\ActionLoggerMU\Performance\MemoryProfiler;
use Netivo\ActionLoggerMU\Performance\MemoryProfilerRemoteConfig;
use Netivo\ActionLoggerMU\Performance\ResourcePressureMonitor;
use Netivo\ActionLoggerMU\Performance\SlowRequestMonitor;
use Netivo\ActionLoggerMU\Remote\CommandExecutor;
use Netivo\ActionLoggerMU\Remote\CommandRunner;
use Netivo\ActionLoggerMU\Security\FileIntegrityMonitor;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\CollectionRemoteConfig;
use Netivo\ActionLoggerMU\Transport\Dispatcher;
use Netivo\ActionLoggerMU\Transport\ErrorDispatcher;
use Netivo\ActionLoggerMU\Transport\ErrorQueue;
use Netivo\ActionLoggerMU\Transport\EventSink;
use Netivo\ActionLoggerMU\Transport\Queue;
use Netivo\ActionLoggerMU\Transport\QueueWorker;
use Netivo\ActionLoggerMU\Transport\Status;
use Netivo\ActionLoggerMU\Update\ReleaseClient;
use Netivo\ActionLoggerMU\Update\RemoteUpdater;
use Netivo\ActionLoggerMU\Update\Updater;
use Netivo\ActionLoggerMU\Vitals\Collector as VitalsCollector;
use Netivo\ActionLoggerMU\Vitals\RemoteConfig as VitalsRemoteConfig;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Plugin
 *
 * Entry point of the standalone Action Logger must-use plugin. Unlike
 * packages/wp-module, it does not depend on a Netivo theme or netivo/wp-core:
 * configuration is resolved on `plugins_loaded`, once every regular plugin
 * (including WooCommerce, if present) is available, so it works under any
 * theme. When the module is disabled or misconfigured nothing is captured.
 */
class Plugin {

	/**
	 * Module version, sent in the User-Agent of API requests and compared
	 * against the update repository's latest release tag by Update\Updater.
	 * Keep this in sync with the tag applied to the mirrored repository on
	 * every release that touches this package.
	 */
	public const VERSION = '2.3.1';

	/**
	 * Resolved configuration.
	 *
	 * @var Config|null
	 */
	private ?Config $config = null;

	/**
	 * Whether the MU plugin is currently active in this PHP request.
	 *
	 * @var bool
	 */
	private static bool $active_runtime = false;

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Local fallback queue.
	 *
	 * @var Queue|null
	 */
	private ?Queue $queue = null;

	/**
	 * Delivery status store.
	 *
	 * @var Status|null
	 */
	private ?Status $status = null;

	/**
	 * Ingestion API client.
	 *
	 * @var Client|null
	 */
	private ?Client $client = null;

	/**
	 * Queue worker.
	 *
	 * @var QueueWorker|null
	 */
	private ?QueueWorker $worker = null;

	/**
	 * Request-scoped event dispatcher.
	 *
	 * @var Dispatcher|null
	 */
	private ?Dispatcher $dispatcher = null;

	/**
	 * Local fallback queue for error events, separate from the audit-event queue.
	 *
	 * @var ErrorQueue|null
	 */
	private ?ErrorQueue $error_queue = null;

	/**
	 * Queue worker draining the error-event queue.
	 *
	 * @var QueueWorker|null
	 */
	private ?QueueWorker $error_worker = null;

	/**
	 * Request-scoped error-event dispatcher, fed by RuntimeInterceptor.
	 *
	 * @var ErrorDispatcher|null
	 */
	private ?ErrorDispatcher $error_dispatcher = null;

	/**
	 * WP-Cron job scanning, tailing and parsing known log files.
	 *
	 * @var ErrorCollector|null
	 */
	private ?ErrorCollector $error_collector = null;

	/**
	 * Cached Web Vitals settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var VitalsRemoteConfig|null
	 */
	private ?VitalsRemoteConfig $vitals_remote = null;

	/**
	 * Cached event collection granularity settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var CollectionRemoteConfig|null
	 */
	private ?CollectionRemoteConfig $collection_remote = null;

	/**
	 * Central collection granularity filter shared with listeners.
	 *
	 * @var EventFilter|null
	 */
	private ?EventFilter $event_filter = null;

	/**
	 * Front-end Web Vitals collector when enabled.
	 *
	 * @var VitalsCollector|null
	 */
	private ?VitalsCollector $vitals_collector = null;

	/**
	 * Self-updater instance shared by admin and remote updates.
	 *
	 * @var Updater|null
	 */
	private ?Updater $updater = null;

	/**
	 * Remote update poller and wake handler.
	 *
	 * @var RemoteUpdater|null
	 */
	private ?RemoteUpdater $remote_updater = null;

	/**
	 * Remote maintenance command runner and wake handler.
	 *
	 * @var CommandRunner|null
	 */
	private ?CommandRunner $command_runner = null;

	/**
	 * Opt-in daily file integrity monitor.
	 *
	 * @var FileIntegrityMonitor|null
	 */
	private ?FileIntegrityMonitor $file_integrity = null;

	/**
	 * Early pre-boot fatal interceptor and rate-limited emergency HTTP reporter.
	 *
	 * @var EmergencyFatalReporter|null
	 */
	private ?EmergencyFatalReporter $emergency_reporter = null;

	/**
	 * Zero-overhead fatal diagnostic context collector (active hooks, DB state, outbound HTTP).
	 *
	 * @var FatalContextCollector|null
	 */
	private ?FatalContextCollector $fatal_context = null;

	/**
	 * Cached remote memory profiler settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var MemoryProfilerRemoteConfig|null
	 */
	private ?MemoryProfilerRemoteConfig $memory_profiler_remote = null;

	/**
	 * Opt-in memory breakdown profiler.
	 *
	 * @var MemoryProfiler|null
	 */
	private ?MemoryProfiler $memory_profiler = null;

	/**
	 * Plugin constructor.
	 */
	public function __construct() {
		$this->register_early_fatal_handler();
		$this->register_early_memory_profiler();

		if ( did_action( 'plugins_loaded' ) ) {
			$this->boot();
		} else {
			add_action( 'plugins_loaded', [ $this, 'boot' ], 20 );
		}
	}

	/**
	 * Registers the pre-boot `register_shutdown_function` and fatal error handler
	 * immediately from `wp-config.php` constants, before regular plugins load. Never throws.
	 *
	 * @return void
	 */
	protected function register_early_fatal_handler(): void {
		try {
			$early_config = Config::from_constants_only();
			if ( ! $early_config->is_active() ) {
				return;
			}

			self::mark_active_runtime( true );

			if ( $early_config->emergency_fatal_cooldown() <= 0 && ! $early_config->capture_runtime_errors() ) {
				return;
			}

			$this->fatal_context = new FatalContextCollector( $early_config->endpoint() );
			$this->fatal_context->register();

			$this->emergency_reporter = new EmergencyFatalReporter( $early_config, null, null, null, $this->fatal_context );
			$this->emergency_reporter->register_early();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches early lifecycle & `plugin_loaded` observers before regular plugins load.
	 *
	 * @return void
	 */
	protected function register_early_memory_profiler(): void {
		try {
			$this->memory_profiler = new MemoryProfiler();
			$this->memory_profiler->register_early();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolves the configuration and wires transport, listeners and admin. Never throws.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		try {
			$config       = Config::load();
			$this->config = $config;

			$this->status = new Status();
			$this->queue  = new Queue( null, Queue::TABLE, Queue::VERSION_OPTION, $this->status );
			$this->client = new Client( $config );
			$this->worker = new QueueWorker( $this->queue, $this->client, $this->status );

			$this->error_queue  = new ErrorQueue( null, $this->status );
			$this->error_worker = new QueueWorker(
				$this->error_queue,
				$this->client,
				$this->status,
				hook: 'nt_mu_action_logger_flush_error_queue',
				lock_key: 'nt_mu_action_logger_error_worker_lock',
				deliver_method: 'deliver_errors'
			);
			$this->error_collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $this->client, $this->error_queue, $config, $this->status );

			$this->queue->install();
			$this->worker->register();
			$this->error_queue->install();
			$this->error_worker->register();
			$this->error_collector->register();
			$this->vitals_remote = new VitalsRemoteConfig( $this->client );
			$this->vitals_remote->register();
			$this->collection_remote = new CollectionRemoteConfig( $this->client );
			$this->collection_remote->register();
			$this->memory_profiler_remote = new MemoryProfilerRemoteConfig( $this->client );
			$this->memory_profiler_remote->register();

			$this->updater        = new Updater( $config, $this->client, new ReleaseClient( $config ), $this->queue );
			$this->remote_updater = new RemoteUpdater( $config, $this->client, $this->updater );
			$this->remote_updater->register();

			add_action( 'init', [ self::class, 'load_translations' ], 1 );

			$this->boot_cli();

			if ( ! $config->is_active() ) {
				self::mark_active_runtime( false );
				$this->emergency_reporter?->deactivate();
				$this->worker->unschedule();
				$this->error_worker->unschedule();
				$this->error_collector->unschedule();
				$this->remote_updater->unschedule();
				$this->collection_remote->unschedule();
				$this->memory_profiler_remote->unschedule();
				wp_clear_scheduled_hook( FileIntegrityMonitor::HOOK );
				wp_clear_scheduled_hook( HookProfiler::HOOK );
				wp_clear_scheduled_hook( CommandRunner::HOOK );
				$this->boot_vitals( $config );
				$this->boot_admin();

				return;
			}

			self::mark_active_runtime( true );

			$this->worker->schedule();
			$this->error_worker->schedule();
			$this->error_collector->schedule();
			$this->remote_updater->schedule();
			$this->collection_remote->schedule();
			$this->memory_profiler_remote->schedule();

			$this->event_filter     = new EventFilter( $config, $this->collection_remote );
			$this->dispatcher       = new Dispatcher( $config, $this->queue, $this->client, $this->status );
			$this->error_dispatcher = new ErrorDispatcher( $config, $this->error_queue, $this->client, $this->status );
			$cron_monitor           = new CronMonitor( $this->client, $this->error_dispatcher );
			$this->worker->after_run( [ $cron_monitor, 'run' ] );
			$client = $this->client;
			$this->worker->after_run( static fn () => SlowRequestMonitor::flush_pending( $client ) );
			$this->worker->after_run( static fn () => MemoryProfiler::flush_pending( $client ) );
			$this->worker->after_run( static fn () => HookProfiler::flush_pending( $client ) );
			$this->worker->after_run( [ $this->remote_updater, 'flush_pending_reports' ] );

			foreach ( $this->listeners( $this->dispatcher, $config ) as $listener ) {
				$listener->register();
			}

			$this->file_integrity = new FileIntegrityMonitor( $this->dispatcher );
			$this->file_integrity->register();
			if ( $config->file_integrity_enabled() ) {
				$this->file_integrity->schedule();
			} elseif ( false !== wp_next_scheduled( FileIntegrityMonitor::HOOK ) ) {
				$this->file_integrity->unschedule();
			}

			$this->fatal_context ??= new FatalContextCollector();
			$this->fatal_context->set_excluded_endpoint( $config->endpoint() );
			$this->fatal_context->register();

			if ( null === $this->emergency_reporter ) {
				$this->emergency_reporter = new EmergencyFatalReporter( $config, null, null, null, $this->fatal_context );
			} else {
				$this->emergency_reporter->update_config( $config );
			}
			$this->emergency_reporter->mark_booted();

			foreach ( $this->emergency_reporter->drain_early_errors() as $early_error ) {
				$this->error_dispatcher->dispatch( $early_error );
			}

			( new RuntimeInterceptor(
				$this->error_dispatcher,
				[ [ $this->error_dispatcher, 'flush_to_queue' ], [ $this->dispatcher, 'flush_to_queue' ] ],
				$this->emergency_reporter,
				$config->capture_runtime_errors(),
				$this->fatal_context
			) )->register();

			if ( $config->capture_db_errors() ) {
				( new DatabaseErrorMonitor( $this->error_dispatcher ) )->register();
			}
			if ( $config->capture_endpoint_errors() ) {
				( new EndpointFailureMonitor( $this->error_dispatcher ) )->register();
			}
			( new ResourcePressureMonitor( $config, $this->error_dispatcher ) )->register();

			$this->boot_vitals( $config );
			$external_calls = $config->slow_request_ms() > 0 ? new ExternalCallCollector( $config->endpoint() ) : null;
			( new SlowRequestMonitor( $config, $this->client, $this->vitals_collector, $external_calls ) )->register();
			$this->memory_profiler ??= new MemoryProfiler();
			$this->memory_profiler->attach( $config, $this->client, $this->memory_profiler_remote, $this->vitals_collector );
			( new HookProfiler() )->attach( $config, $this->client );
			$command_executor     = new CommandExecutor(
				$config,
				$this->dispatcher,
				$cron_monitor,
				$this->file_integrity,
				$this->vitals_remote,
				$this->collection_remote,
				$this->memory_profiler_remote
			);
			$this->command_runner = new CommandRunner( $config, $this->client, $command_executor );
			$this->command_runner->register();
			$this->command_runner->schedule();
			$this->worker->after_run( [ $this->command_runner, 'flush_pending_reports' ] );
			$this->boot_admin();
		} catch ( Throwable $e ) {
			// The host site must never break because of audit logging.
			unset( $e );
		}
	}

	/**
	 * Builds the listeners to register.
	 *
	 * @param EventSink $sink   Receives captured events.
	 * @param Config    $config Module configuration.
	 *
	 * @return AbstractListener[]
	 */
	protected function listeners( EventSink $sink, Config $config ): array {
		$filter    = $this->event_filter ?? new EventFilter( $config, $this->collection_remote );
		$listeners = [
			new AuthListener( $sink, $config, $filter ),
			new ContentListener( $sink, $config, $filter ),
			new SystemListener( $sink, $config, $filter ),
			new UserListener( $sink, $config, $filter ),
			new SettingsListener( $sink, $config, $filter ),
		];

		// By plugins_loaded, WooCommerce (a regular plugin) is detectable here.
		if ( class_exists( 'WooCommerce' ) ) {
			$listeners[] = new WooCommerceListener( $sink, $config, $filter );
		}
		if ( $config->mail_tracking_enabled() ) {
			$listeners[] = new MailListener( $sink, $config, $filter );
		}
		if ( $config->http_failures_enabled() ) {
			$listeners[] = new HttpFailureListener( $sink, $config, $filter );
		}

		return $listeners;
	}

	/**
	 * Registers the WP-CLI error-collection command, when running under WP-CLI.
	 *
	 * @return void
	 */
	protected function boot_cli(): void {
		if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) || null === $this->error_collector ) {
			return;
		}

		( new ErrorLogCommand( $this->error_collector ) )->register();
		if ( null !== $this->vitals_remote ) {
			( new VitalsCommand( $this->vitals_remote ) )->register();
		}
	}

	/**
	 * Schedules the settings refresh and loads the front-end collector, or
	 * unschedules it when the plugin or the collector is switched off. Runs
	 * after the audit listeners and in its own guard, so a failure here never
	 * stops audit logging.
	 *
	 * @param Config $config Module configuration.
	 *
	 * @return void
	 */
	protected function boot_vitals( Config $config ): void {
		if ( null === $this->vitals_remote ) {
			return;
		}

		try {
			if ( ! $config->is_active() || ! $config->vitals_enabled() ) {
				$this->vitals_remote->unschedule();

				return;
			}

			$this->vitals_remote->schedule();
			$this->vitals_collector = new VitalsCollector( $config, $this->vitals_remote, $this->vitals_script_url() );
			$this->vitals_collector->register();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Public URL of the bundled Web Vitals collector script.
	 *
	 * @return string
	 */
	protected function vitals_script_url(): string {
		$dir      = defined( 'NETIVO_ACTION_LOGGER_MU_DIR' ) ? (string) NETIVO_ACTION_LOGGER_MU_DIR : dirname( __DIR__ );
		$relative = 'assets/js/' . VitalsCollector::HANDLE . '.min.js';

		// On chrooted hosts where ABSPATH is '//', WPMU_PLUGIN_DIR starts with '//' while __DIR__ starts with '/', causing plugins_url() to miss the mu-plugins prefix.
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$norm_dir    = ltrim( wp_normalize_path( $dir ), '/' );
			$norm_mu_dir = ltrim( untrailingslashit( wp_normalize_path( (string) WPMU_PLUGIN_DIR ) ), '/' );

			if ( '' !== $norm_mu_dir && str_starts_with( $norm_dir, $norm_mu_dir . '/' ) ) {
				$subpath = trim( substr( $norm_dir, strlen( $norm_mu_dir ) ), '/' );

				return plugins_url( $relative, untrailingslashit( (string) WPMU_PLUGIN_DIR ) . '/' . $subpath . '/netivo-action-logger-mu.php' );
			}
		}

		return plugins_url( $relative, $dir . '/netivo-action-logger-mu.php' );
	}

	/**
	 * Loads compiled translations matching the active WordPress locale on `init`.
	 *
	 * @return void
	 */
	public static function load_translations(): void {
		try {
			$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : '' );
			if ( '' === $locale || ! function_exists( 'load_textdomain' ) ) {
				return;
			}

			$dir     = defined( 'NETIVO_ACTION_LOGGER_MU_DIR' ) ? (string) NETIVO_ACTION_LOGGER_MU_DIR : dirname( __DIR__ );
			$mo_file = $dir . '/languages/netivo-' . $locale . '.mo';
			if ( is_readable( $mo_file ) ) {
				load_textdomain( 'netivo', $mo_file );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches the admin status page.
	 *
	 * @return void
	 */
	protected function boot_admin(): void {
		if ( ! is_admin() || null === $this->config || null === $this->queue || null === $this->status || null === $this->client || null === $this->worker ) {
			return;
		}

		$updater = $this->updater ?? new Updater( $this->config, $this->client, new ReleaseClient( $this->config ), $this->queue );

		new Admin( $this->config, $this->queue, $this->status, $this->client, $this->worker, $updater, $this->vitals_remote, $this->collection_remote );
	}

	/**
	 * Resolved configuration, once booted.
	 *
	 * @return Config|null
	 */
	public function config(): ?Config {
		return $this->config;
	}

	/**
	 * Whether the MU plugin is currently active in this PHP request.
	 *
	 * @return bool
	 */
	public static function is_active_runtime(): bool {
		return self::$active_runtime;
	}

	/**
	 * Resets the runtime active flag (primarily for unit tests).
	 *
	 * @return void
	 */
	public static function reset_active_runtime(): void {
		self::$active_runtime = false;
	}

	/**
	 * Updates the runtime active flag and defines the secondary constant signal
	 * when activating so wp-module can defer capture cleanly.
	 *
	 * @param bool $active Whether the MU plugin is active.
	 *
	 * @return void
	 */
	private static function mark_active_runtime( bool $active ): void {
		self::$active_runtime = $active;
		if ( $active && ! defined( 'NETIVO_ACTION_LOGGER_MU_ACTIVE' ) ) {
			define( 'NETIVO_ACTION_LOGGER_MU_ACTIVE', true );
		}
	}

	/**
	 * Event dispatcher, when the module is active.
	 *
	 * @return Dispatcher|null
	 */
	public function dispatcher(): ?Dispatcher {
		return $this->dispatcher;
	}

	/**
	 * Request-scoped error-event dispatcher, when the module is active.
	 *
	 * @return ErrorDispatcher|null
	 */
	public function error_dispatcher(): ?ErrorDispatcher {
		return $this->error_dispatcher;
	}
}
