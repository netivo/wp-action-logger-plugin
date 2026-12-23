<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Performance;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Performance\MemoryProfiler;
use Netivo\ActionLoggerMU\Performance\MemoryProfilerRemoteConfig;
use Netivo\ActionLoggerMU\Tests\TestCase;
use Netivo\ActionLoggerMU\Transport\AtomicCounter;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\DeliveryResult;

final class MemoryProfilerTest extends TestCase {
	private const KEY = 'nt_live_0123456789abcdef0123456789abcdef';

	/** @var array<string, mixed> */
	private array $options = [];
	/** @var array<string, mixed> */
	private array $transients = [];
	/** @var array<string, mixed> */
	private array $server;
	/** @var mixed */
	private mixed $prev_object_cache = null;
	/** @var mixed */
	private mixed $prev_l10n = null;
	/** @var mixed */
	private mixed $prev_wp_query = null;

	protected function setUp(): void {
		parent::setUp();
		$this->server            = $_SERVER;
		$this->prev_object_cache = $GLOBALS['wp_object_cache'] ?? null;
		$this->prev_l10n         = $GLOBALS['l10n'] ?? null;
		$this->prev_wp_query     = $GLOBALS['wp_query'] ?? null;
		$this->options           = [];
		$this->transients        = [];

		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_num_queries' )->justReturn( 64 );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_load_alloptions' )->justReturn(
			[
				'blogname'                                    => 'My Shop',
				'rewrite_rules'                               => str_repeat( 'a', 8192 ),
				'secret Bearer secret-jwt-token-value-12345'  => str_repeat( 'b', 4096 ),
			]
		);
		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'get_transient' )->alias( fn ( string $key ): mixed => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $expiration = 0 ): bool {
				unset( $expiration );
				$this->transients[ $key ] = $value;

				return true;
			}
		);
	}

	protected function tearDown(): void {
		$_SERVER                    = $this->server;
		$GLOBALS['wp_object_cache'] = $this->prev_object_cache;
		$GLOBALS['l10n']            = $this->prev_l10n;
		$GLOBALS['wp_query']        = $this->prev_wp_query;
		parent::tearDown();
	}

	public function test_measures_per_plugin_deltas_and_dispatches_on_pressure(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		$_SERVER['REQUEST_URI']        = '/wp-json/wc/v3/orders?consumer_secret=abc';
		$_SERVER['REQUEST_METHOD']     = 'GET';
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;

		$config = Config::from_array(
			[
				'api_url'                           => 'https://logger.example',
				'api_key'                           => self::KEY,
				'memory_profiler_mode'              => 'on_pressure',
				'memory_profiler_threshold_percent' => 70,
			]
		);
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )
			->method( 'send_memory_profiles' )
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$profiler = new MemoryProfiler();
		$profiler->register_early( $config );
		$profiler->attach( $config, $client, new MemoryProfilerRemoteConfig( $client ) );

		// Simulate muplugins_loaded baseline -> plugin_loaded deltas & timings.
		$profiler->record_phase( 'muplugins_loaded', 1000.05 );
		$base = memory_get_usage( false );
		$profiler->record_plugin_loaded( '/var/www/html/wp-content/plugins/akismet/akismet.php', $base + ( 512 * 1024 ), 1000.10 );
		$profiler->record_plugin_loaded( '/var/www/html/wp-content/plugins/woocommerce/woocommerce.php', $base + ( 512 * 1024 ) + ( 4096 * 1024 ), 1000.25 );

		$GLOBALS['l10n'] = [
			'woocommerce' => (object) [
				'entries' => [
					'Cart'     => (object) [ 'translations' => [ 'Koszyk' ] ],
					'Checkout' => (object) [ 'translations' => [ 'Zamówienie' ] ],
				],
			],
		];

		$fake_query = new class() {
			public int $post_count  = 12;
			public int $found_posts = 48;

			public function get( string $key ): mixed {
				return match ( $key ) {
					'posts_per_page' => -1,
					'post_type'      => 'product_variation',
					default          => null,
				};
			}

			public function is_main_query(): bool {
				return true;
			}
		};
		$GLOBALS['wp_query'] = $fake_query;
		$posts               = [ (object) [ 'ID' => 1 ], (object) [ 'ID' => 2 ] ];
		self::assertSame( $posts, $profiler->observe_wp_query_posts( $posts, $fake_query ) );

		// Below threshold -> skipped.
		self::assertNull( $profiler->record( 50 * 1048576, 55 * 1048576, '100M', 1001.0 ) );

		// Above threshold -> dispatched with plugin deltas, timings, l10n, and WP_Query summary.
		$profile = $profiler->record( 78 * 1048576, 80 * 1048576, '100M', 1002.0 );
		self::assertNotNull( $profile );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $profile['profile_id'] );
		self::assertSame( '/wp-json/wc/v3/orders', $profile['url_path'] );
		self::assertSame( 'pressure', $profile['trigger_reason'] );
		self::assertSame( 'wp-mu-plugin', $profile['client_package'] );
		self::assertTrue( $profile['plugin_memory_measured'] );
		self::assertTrue( $profile['object_cache_dropin'] );
		self::assertSame( 'woocommerce', $profile['plugins'][0]['slug'] );
		self::assertSame( 4096.0, $profile['plugins'][0]['memory_delta_kb'] );
		self::assertEqualsWithDelta( 150.0, $profile['plugins'][0]['boot_ms'], 1.0 );
		self::assertSame( 'akismet', $profile['plugins'][1]['slug'] );
		self::assertEqualsWithDelta( 512.0, $profile['plugins'][1]['memory_delta_kb'], 5.0 );
		self::assertSame( 50.0, $profile['phases'][0]['elapsed_ms'] );
		self::assertSame( 1, $profile['l10n_domains_count'] );
		self::assertSame( 'woocommerce', $profile['top_l10n'][0]['domain'] );
		self::assertSame( 2, $profile['top_l10n'][0]['entries'] );
		self::assertNotNull( $profile['wp_query_summary'] );
		self::assertSame( 'product_variation', $profile['wp_query_summary']['main_query_post_type'] );
		self::assertCount( 1, $profile['wp_query_summary']['unbounded_queries'] );
		self::assertSame( 2, $profile['wp_query_summary']['unbounded_queries'][0]['posts_returned'] );
	}

	public function test_debug_window_expiration_rate_cap_and_targeting_filters(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';
		$config = Config::from_array(
			[
				'api_url' => 'https://logger.example',
				'api_key' => self::KEY,
			]
		);
		$client = $this->createMock( Client::class );
		$client->expects( self::once() )
			->method( 'send_memory_profiles' )
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$profiler = new MemoryProfiler();
		$profiler->attach( $config, $client, new MemoryProfilerRemoteConfig( $client ) );

		$this->options[ MemoryProfilerRemoteConfig::OPTION ] = [
			'version'           => 'v1',
			'mode'              => 'debug_window',
			'threshold_percent' => 70,
			'context_filter'    => [],
			'url_pattern'       => '/checkout*',
			'expires_at'        => 5000,
		];
		// Non-matching URL -> skipped without consuming rate cap.
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 ) );

		// Context mismatch (setUp sets wp_doing_cron => true, so context is 'cron') -> skipped.
		$_SERVER['REQUEST_URI'] = '/checkout/';
		$this->options[ MemoryProfilerRemoteConfig::OPTION ]['context_filter'] = [ 'front' ];
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 ) );

		// Matching context + matching URL pattern -> sent.
		$this->options[ MemoryProfilerRemoteConfig::OPTION ]['context_filter'] = [ 'cron' ];
		$sent = $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2000.0 );
		self::assertNotNull( $sent );
		self::assertSame( 'debug_window', $sent['trigger_reason'] );

		// Rate cap exhausted -> skipped.
		$this->transients[ AtomicCounter::bucket_key( MemoryProfiler::RATE_CAP_TRANSIENT, 300 ) ] = MemoryProfiler::RATE_CAP_LIMIT;
		self::assertNull( $profiler->record( 20 * 1048576, 20 * 1048576, '256M', 2001.0 ) );
	}
}
