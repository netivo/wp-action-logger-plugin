<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Update;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Payload\Actor;
use Netivo\ActionLoggerMU\Payload\EventPayload;
use Netivo\ActionLoggerMU\Plugin;
use Netivo\ActionLoggerMU\Access\Guard;
use Netivo\ActionLoggerMU\Transport\Client;
use Netivo\ActionLoggerMU\Transport\Queue;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Updater
 *
 * Checks the update repository for a newer release and, only when explicitly
 * asked to (never from a cron job or a background request), downloads its
 * release zip, extracts it, and swaps it in for the files currently running
 * in wp-content/mu-plugins/. The release zip is expected to be laid out to
 * match that directory exactly: a loader file plus the plugin directory.
 *
 * Every apply() call reports the outcome as an audit event, sent immediately
 * (like Admin\Page\Status::ping()) so the triggering admin sees right away
 * whether the event itself reached the API.
 *
 * Trust model: the zip is accepted only over https from an allow-listed host, must
 * match a published SHA-256 and, once a signing key is configured, carry a valid
 * Ed25519 signature (see SIGNING_PUBLIC_KEY). The SHA-256 alone proves integrity,
 * not authenticity, as it comes from the same origin as the zip.
 */
class Updater {

	/**
	 * Transient caching the last check result, so visiting an admin screen
	 * repeatedly does not call the GitHub API on every request.
	 */
	private const CHECK_TRANSIENT = 'nt_mu_action_logger_update_check';

	/**
	 * How long a cached check result is trusted before a fresh one is fetched.
	 */
	private const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	/**
	 * Base64-encoded Ed25519 public key (32 raw bytes) release zips are signed
	 * with. Empty until a key pair is generated (see README); can be overridden
	 * by the NETIVO_ACTION_LOGGER_MU_SIGNING_KEY constant. When a key is
	 * configured, a valid signature is REQUIRED for every update.
	 */
	public const SIGNING_PUBLIC_KEY = '';

	/**
	 * Hosts release assets may be downloaded from (besides the update_url host).
	 */
	private const ALLOWED_HOSTS = [ 'github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' ];

	/**
	 * Non-autoloaded option preventing concurrent admin and remote updates.
	 */
	private const UPDATE_LOCK = 'nt_mu_action_logger_update_lock';

	/**
	 * Seconds before an abandoned update lock is treated as stale.
	 */
	private const LOCK_TTL = 120;

	/**
	 * Benign guard rejections that should log as `warning` rather than `critical`.
	 *
	 * @var string[]
	 */
	private const NON_CRITICAL_FAILURES = [
		'You are not allowed to update this plugin.',
		'Remote updates are not allowed on this site.',
		'Another update is already in progress.',
		'No newer release is available.',
	];

	/**
	 * Updater constructor.
	 *
	 * @param Config        $config   Module configuration.
	 * @param Client        $client   Ingestion API client, used to report the outcome.
	 * @param ReleaseClient $releases Reads the latest release from the update repository.
	 * @param Queue|null    $queue    Fallback queue for the outcome event when it cannot be delivered; defaults to a new Queue.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Client $client,
		private readonly ReleaseClient $releases,
		private readonly ?Queue $queue = null
	) {
	}

	/**
	 * Whether the current user may apply an update: `update_plugins`, file
	 * modifications allowed (DISALLOW_FILE_MODS), super admin on multisite, and
	 * listed in NETIVO_ACTION_LOGGER_MU_ALLOWED_USERS when that is defined.
	 *
	 * @return bool
	 */
	public function can_apply(): bool {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return false;
		}

		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'netivo_action_logger_mu_update' ) ) {
			return false;
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && ! is_super_admin() ) {
			return false;
		}

		return Guard::current_user_is_listed();
	}

	/**
	 * Whether dashboard-triggered remote updates are allowed on this site.
	 *
	 * @return bool
	 */
	public function can_apply_remote(): bool {
		if ( ! $this->config->is_active() || ! $this->config->remote_update_enabled() ) {
			return false;
		}

		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'netivo_action_logger_mu_update' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Checks whether a newer release is available. Cheap and safe to call on
	 * every admin page load: results are cached for CHECK_INTERVAL unless
	 * `$force` is set (an explicit "Check for updates" click).
	 *
	 * @param bool $force Bypasses the cache.
	 *
	 * @return array<string, mixed> Keys: checked_at (int), current_version (string),
	 *               latest_version (string|null), update_available (bool),
	 *               release (array{version: string, tag: string, zip_url: string, html_url: string}|null).
	 */
	public function check( bool $force = false ): array {
		if ( ! $force ) {
			$cached = ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_transient' ) )
				? get_site_transient( self::CHECK_TRANSIENT )
				: get_transient( self::CHECK_TRANSIENT );
			if ( is_array( $cached ) ) {
				// Only the release lookup is cached; compare it against the version
				// running now. A check cached by the request that applied an update
				// still had the old Plugin::VERSION in memory, and would otherwise
				// keep reporting "update available" for the new version.
				$latest                     = isset( $cached['latest_version'] ) && is_string( $cached['latest_version'] ) ? $cached['latest_version'] : null;
				$cached['current_version']  = Plugin::VERSION;
				$cached['update_available'] = null !== $latest && version_compare( $latest, Plugin::VERSION, '>' );

				return $cached;
			}
		}

		$release = $this->releases->latest_release();

		$result = [
			'checked_at'        => time(),
			'current_version'  => Plugin::VERSION,
			'latest_version'   => null,
			'update_available' => false,
			'release'          => null,
			'warning'          => '',
		];

		if ( null !== $release ) {
			$result['latest_version']   = $release['version'];
			$result['update_available'] = version_compare( $release['version'], Plugin::VERSION, '>' );
			$result['release']          = $release;
		}

		$result['warning'] = $this->releases->last_error();

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::CHECK_TRANSIENT, $result, self::CHECK_INTERVAL );
		} else {
			set_transient( self::CHECK_TRANSIENT, $result, self::CHECK_INTERVAL );
		}

		return $result;
	}

	/**
	 * Downloads, extracts and installs the latest release in place of the
	 * files currently running. Never throws; reports its outcome as an audit
	 * event and returns it for the admin UI to display.
	 *
	 * @return array{success: bool, old_version: string, new_version: string, error: string}
	 */
	public function apply(): array {
		if ( ! $this->can_apply() ) {
			return $this->finish( false, Plugin::VERSION, '', 'You are not allowed to update this plugin.' );
		}

		return $this->execute_apply();
	}

	/**
	 * Applies an update requested remotely from the Action Logger dashboard.
	 * Never throws; reports its outcome as an audit event.
	 *
	 * @param string $requested_by Dashboard user email that triggered the update.
	 *
	 * @return array{success: bool, old_version: string, new_version: string, error: string}
	 */
	public function apply_remote( string $requested_by = '' ): array {
		$requested_by = trim( $requested_by );
		$actor        = new Actor(
			null,
			'netivo-panel',
			'' !== $requested_by ? $requested_by : null,
			'' !== $requested_by ? $requested_by : 'Dashboard (Remote Update)'
		);
		$metadata     = array_filter(
			[
				'trigger'      => 'remote_panel',
				'requested_by' => $requested_by,
			]
		);

		if ( ! $this->can_apply_remote() ) {
			return $this->finish( false, Plugin::VERSION, '', 'Remote updates are not allowed on this site.', $actor, $metadata );
		}

		return $this->execute_apply( $actor, $metadata );
	}

	/**
	 * Shared update installation flow under a concurrency lock.
	 *
	 * @param Actor|null           $actor_override Actor override for non-interactive runs.
	 * @param array<string, mixed> $extra_metadata Extra audit event metadata.
	 *
	 * @return array{success: bool, old_version: string, new_version: string, error: string}
	 */
	private function execute_apply( ?Actor $actor_override = null, array $extra_metadata = [] ): array {
		if ( ! $this->acquire_lock() ) {
			return $this->finish( false, Plugin::VERSION, '', 'Another update is already in progress.', $actor_override, $extra_metadata );
		}

		try {
			$check   = $this->check( true );
			$release = $check['release'];

			if ( null === $release || ! $check['update_available'] ) {
				return $this->finish( false, Plugin::VERSION, (string) ( $check['latest_version'] ?? '' ), 'No newer release is available.', $actor_override, $extra_metadata );
			}

			try {
				$this->assert_requirements( $release );
				$this->assert_trusted_urls( $release );
				$this->assert_has_checksum( $release );
				$zip = $this->download( $release['zip_url'] );
			} catch ( Throwable $e ) {
				return $this->finish( false, Plugin::VERSION, $release['version'], $e->getMessage(), $actor_override, $extra_metadata );
			}

			try {
				$this->verify_checksum( $zip, $release['checksum_url'] ?? null, $release['sha256'] ?? null );
				$this->verify_signature( $zip, $release['signature'] ?? null, $release['signature_url'] ?? null );
			} catch ( Throwable $e ) {
				wp_delete_file( $zip );

				return $this->finish( false, Plugin::VERSION, $release['version'], $e->getMessage(), $actor_override, $extra_metadata );
			}

			try {
				$extracted = $this->extract( $zip );
			} catch ( Throwable $e ) {
				wp_delete_file( $zip );

				return $this->finish( false, Plugin::VERSION, $release['version'], $e->getMessage(), $actor_override, $extra_metadata );
			}

			wp_delete_file( $zip );

			try {
				$this->swap( $extracted );
			} catch ( Throwable $e ) {
				$this->remove_directory( $extracted );

				return $this->finish( false, Plugin::VERSION, $release['version'], $e->getMessage(), $actor_override, $extra_metadata );
			}

			$this->remove_directory( $extracted );
			if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'delete_site_transient' ) ) {
				delete_site_transient( self::CHECK_TRANSIENT );
			} elseif ( function_exists( 'delete_transient' ) ) {
				delete_transient( self::CHECK_TRANSIENT );
			}

			return $this->finish( true, Plugin::VERSION, $release['version'], '', $actor_override, $extra_metadata );
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Acquires the update lock option to prevent concurrent swaps.
	 * Uses site options on multisite so every blog shares the network-wide mu-plugins lock.
	 *
	 * @return bool
	 */
	private function acquire_lock(): bool {
		$multisite = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'add_site_option' );
		if ( ! $multisite && ! function_exists( 'add_option' ) ) {
			return true;
		}

		$now = time();
		if ( $multisite ? add_site_option( self::UPDATE_LOCK, $now ) : add_option( self::UPDATE_LOCK, $now, '', false ) ) {
			return true;
		}

		$started = (int) ( $multisite ? get_site_option( self::UPDATE_LOCK, 0 ) : get_option( self::UPDATE_LOCK, 0 ) );
		if ( $now - $started <= self::LOCK_TTL ) {
			return false;
		}

		if ( $multisite ) {
			delete_site_option( self::UPDATE_LOCK );

			return (bool) add_site_option( self::UPDATE_LOCK, $now );
		}

		delete_option( self::UPDATE_LOCK );

		return (bool) add_option( self::UPDATE_LOCK, $now, '', false );
	}

	/**
	 * Releases the update lock option.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'delete_site_option' ) ) {
			delete_site_option( self::UPDATE_LOCK );

			return;
		}
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::UPDATE_LOCK );
		}
	}

	/**
	 * Refuses a release that needs a newer PHP or WordPress than is running.
	 *
	 * @param array<string, mixed> $release Release metadata.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a requirement is not met.
	 */
	private function assert_requirements( array $release ): void {
		$requires_php = isset( $release['requires_php'] ) && is_string( $release['requires_php'] ) ? $release['requires_php'] : '';
		if ( '' !== $requires_php && version_compare( PHP_VERSION, $requires_php, '<' ) ) {
			throw new RuntimeException( sprintf( 'This release requires PHP %1$s or newer (running %2$s).', $requires_php, PHP_VERSION ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}

		$requires_wp = isset( $release['requires_wp'] ) && is_string( $release['requires_wp'] ) ? $release['requires_wp'] : '';
		$wp_version  = isset( $GLOBALS['wp_version'] ) && is_string( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '';
		if ( '' !== $requires_wp && '' !== $wp_version && version_compare( $wp_version, $requires_wp, '<' ) ) {
			throw new RuntimeException( sprintf( 'This release requires WordPress %1$s or newer (running %2$s).', $requires_wp, $wp_version ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}
	}

	/**
	 * Fails closed unless the release publishes a SHA-256 digest or a checksum URL.
	 *
	 * @param array<string, mixed> $release Release metadata.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When no checksum is available.
	 */
	private function assert_has_checksum( array $release ): void {
		$has_sha = isset( $release['sha256'] ) && is_string( $release['sha256'] ) && '' !== $release['sha256'];
		$has_url = isset( $release['checksum_url'] ) && is_string( $release['checksum_url'] ) && '' !== $release['checksum_url'];

		if ( ! $has_sha && ! $has_url ) {
			throw new RuntimeException( 'The release does not publish a checksum; refusing to install it.' );
		}
	}

	/**
	 * Requires the zip, checksum and signature URLs to be https on an allow-listed host.
	 *
	 * @param array<string, mixed> $release Release metadata.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a URL is not trusted.
	 */
	private function assert_trusted_urls( array $release ): void {
		foreach ( [ 'zip_url', 'checksum_url', 'signature_url' ] as $key ) {
			$url = $release[ $key ] ?? null;
			if ( null === $url || '' === $url ) {
				continue;
			}
			if ( ! is_string( $url ) || ! $this->is_trusted_url( $url ) ) {
				throw new RuntimeException( 'The release uses an untrusted download location; refusing to install it.' );
			}
		}
	}

	/**
	 * Whether a URL is https and on an allow-listed host.
	 *
	 * @param string $url URL to check.
	 *
	 * @return bool
	 */
	private function is_trusted_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}

		$allowed    = self::ALLOWED_HOSTS;
		$update_url = wp_parse_url( trim( $this->config->update_url() ) );
		if ( is_array( $update_url ) && isset( $update_url['host'] ) ) {
			$allowed[] = $update_url['host'];
		}

		return in_array( strtolower( $parts['host'] ), array_map( 'strtolower', $allowed ), true );
	}

	/**
	 * Verifies the Ed25519 signature of the zip when a signing key is configured.
	 * With no key configured the check is skipped; with one, it is mandatory.
	 *
	 * @param string      $zip_file      Path to the downloaded zip.
	 * @param string|null $signature     Base64 detached signature from the release metadata.
	 * @param string|null $signature_url `.sig` asset URL (base64 body), used when no inline signature exists.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the signature is missing, malformed or invalid.
	 */
	protected function verify_signature( string $zip_file, ?string $signature, ?string $signature_url ): void {
		$key = defined( 'NETIVO_ACTION_LOGGER_MU_SIGNING_KEY' ) && is_string( NETIVO_ACTION_LOGGER_MU_SIGNING_KEY )
			? NETIVO_ACTION_LOGGER_MU_SIGNING_KEY
			: self::SIGNING_PUBLIC_KEY;
		$key = trim( $key );
		if ( '' === $key ) {
			return;
		}

		if ( ( null === $signature || '' === $signature ) && null !== $signature_url && '' !== $signature_url ) {
			$response = $this->fetch_trusted_remote( $signature_url, 10 );
			if ( $response instanceof WP_Error ) {
				throw new RuntimeException( 'Could not fetch the release signature.' );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				throw new RuntimeException( 'Could not fetch the release signature.' );
			}
			$signature = trim( (string) wp_remote_retrieve_body( $response ) );
		}

		if ( null === $signature || '' === $signature ) {
			throw new RuntimeException( 'The release is not signed; refusing to install it.' );
		}

		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			throw new RuntimeException( 'Signature verification is unavailable (sodium extension missing).' );
		}

		$raw_key = base64_decode( $key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a public key and a detached signature, not obfuscation.
		$raw_sig = base64_decode( $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see above.
		if ( false === $raw_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $raw_key ) || false === $raw_sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $raw_sig ) ) {
			throw new RuntimeException( 'The release signature is malformed.' );
		}

		$bytes = file_get_contents( $zip_file ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- local temporary file.
		if ( false === $bytes || ! sodium_crypto_sign_verify_detached( $raw_sig, $bytes, $raw_key ) ) {
			throw new RuntimeException( 'The release signature is invalid.' );
		}
	}

	/**
	 * Downloads a release asset to a temporary file, validating every redirect hop
	 * against the trusted-host allowlist.
	 *
	 * @param string $url Asset URL.
	 *
	 * @return string Path to the downloaded file.
	 *
	 * @throws RuntimeException When the download fails or redirects to an untrusted host.
	 */
	protected function download( string $url ): string {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmpfile  = wp_tempnam( $url );
		$response = $this->fetch_trusted_remote( $url, 30, $tmpfile );
		if ( $response instanceof WP_Error ) {
			wp_delete_file( $tmpfile );
			throw new RuntimeException( $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			wp_delete_file( $tmpfile );
			throw new RuntimeException( 'Could not download the release archive (HTTP ' . $code . ').' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}

		return $tmpfile;
	}

	/**
	 * Fetches a trusted HTTPS URL while pinning every redirect hop against the
	 * allowlist so an open redirect on an allowed host can never escape to a
	 * third-party origin.
	 *
	 * @param string      $url         Target HTTPS URL.
	 * @param int         $timeout     Request timeout in seconds.
	 * @param string|null $stream_file Optional destination file path when streaming a download.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	protected function fetch_trusted_remote( string $url, int $timeout, ?string $stream_file = null ): array|WP_Error {
		$current_url = $url;

		for ( $hop = 0; $hop <= 3; $hop++ ) {
			if ( ! $this->is_trusted_url( $current_url ) ) {
				return new WP_Error( 'untrusted_redirect', 'The release uses an untrusted download location; refusing to install it.' );
			}

			$args = [
				'timeout'     => $timeout, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- explicit admin/remote update fetch.
				'redirection' => 0,
			];
			if ( null !== $stream_file ) {
				$args['stream']   = true;
				$args['filename'] = $stream_file;
			}

			if ( function_exists( 'wp_safe_remote_get' ) ) {
				$response = wp_safe_remote_get( $current_url, $args );
			} else {
				// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- fallback for unit tests where wp_safe_remote_get is not stubbed.
				$response = wp_remote_get( $current_url, $args );
			}

			if ( $response instanceof WP_Error ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$location = function_exists( 'wp_remote_retrieve_header' ) ? wp_remote_retrieve_header( $response, 'location' ) : '';
				if ( is_array( $location ) ) {
					$location = (string) ( $location[0] ?? '' );
				}
				if ( '' === trim( $location ) || 3 === $hop ) {
					return new WP_Error( 'too_many_redirects', 'Too many redirects while fetching the release asset.' );
				}
				$resolved = $this->resolve_redirect_url( $current_url, trim( $location ) );
				if ( null === $resolved ) {
					return new WP_Error( 'invalid_redirect', 'Invalid redirect URL while fetching the release asset.' );
				}
				$current_url = $resolved;
				continue;
			}

			return $response;
		}

		return new WP_Error( 'too_many_redirects', 'Too many redirects while fetching the release asset.' );
	}

	/**
	 * Resolves a relative or absolute Location header against the current URL.
	 *
	 * @param string $base     Base URL.
	 * @param string $location Location header value.
	 *
	 * @return string|null
	 */
	private function resolve_redirect_url( string $base, string $location ): ?string {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		if ( str_starts_with( $location, '//' ) ) {
			return $parts['scheme'] . ':' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		$base_path = isset( $parts['path'] ) ? dirname( $parts['path'] ) : '';
		$base_path = '/' === $base_path || '\\' === $base_path || '.' === $base_path ? '' : rtrim( $base_path, '/' );

		return $origin . $base_path . '/' . ltrim( $location, '/' );
	}

	/**
	 * Verifies a downloaded zip against a precomputed `.sha256` checksum or
	 * an asset URL published alongside it. Fails closed when neither exists.
	 *
	 * When an explicit sha256 hex digest is provided directly in the release
	 * metadata (e.g. from the Cloudflare repository manifest), it is verified
	 * immediately without making any secondary network requests.
	 *
	 * @param string      $zip_file        Path to the downloaded zip.
	 * @param string|null $checksum_url    `.sha256` asset URL, or null when none was published.
	 * @param string|null $expected_sha256 Precomputed SHA-256 hex digest from manifest.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a checksum was published but the download doesn't match it, or can't be fetched.
	 */
	protected function verify_checksum( string $zip_file, ?string $checksum_url, ?string $expected_sha256 = null ): void {
		if ( null !== $expected_sha256 && '' !== $expected_sha256 ) {
			$expected = strtolower( trim( $expected_sha256 ) );
			if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $expected ) ) {
				throw new RuntimeException( 'The published checksum is malformed.' );
			}

			$actual = hash_file( 'sha256', $zip_file );
			if ( false === $actual || ! hash_equals( $expected, $actual ) ) {
				throw new RuntimeException( 'The downloaded release does not match its published checksum.' );
			}

			return;
		}

		if ( null === $checksum_url || '' === $checksum_url ) {
			throw new RuntimeException( 'The release does not publish a checksum; refusing to install it.' );
		}

		$response = $this->fetch_trusted_remote( $checksum_url, 10 );
		if ( $response instanceof WP_Error ) {
			throw new RuntimeException( 'Could not fetch the release checksum: ' . $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			throw new RuntimeException( 'Could not fetch the release checksum (HTTP ' . $code . ').' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}

		$body = trim( (string) wp_remote_retrieve_body( $response ) );
		// Accept a bare hex digest or the standard `sha256sum` output format ("<hex>  <filename>").
		$expected = strtolower( (string) preg_replace( '/\s.*$/', '', $body ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $expected ) ) {
			throw new RuntimeException( 'The published checksum is malformed.' );
		}

		$actual = hash_file( 'sha256', $zip_file );
		if ( false === $actual || ! hash_equals( $expected, $actual ) ) {
			throw new RuntimeException( 'The downloaded release does not match its published checksum.' );
		}
	}

	/**
	 * Extracts a downloaded zip to a fresh staging directory next to the
	 * running plugin (inside mu-plugins).
	 *
	 * Staging must live on the same filesystem as the plugin: swap() moves
	 * the extracted directory into place with rename(), which fails with
	 * "Invalid cross-device link" when the source is on another mount — as
	 * happens on cPanel/CageFS hosts where get_temp_dir() is a separately
	 * mounted /tmp. A dot-prefixed directory in mu-plugins is never loaded by
	 * WordPress, which only includes top-level *.php files there.
	 *
	 * @param string $zip_file Path to the downloaded zip.
	 *
	 * @return string Path to the directory it was extracted into.
	 *
	 * @throws RuntimeException When the staging directory can't be created or extraction fails.
	 */
	protected function extract( string $zip_file ): string {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();

		$destination = dirname( NETIVO_ACTION_LOGGER_MU_DIR ) . '/.netivo-action-logger-mu-update-' . wp_generate_password( 12, false, false );
		if ( ! wp_mkdir_p( $destination ) ) {
			throw new RuntimeException( 'Could not create the update staging directory.' );
		}

		$result = unzip_file( $zip_file, $destination );
		if ( $result instanceof WP_Error ) {
			$this->remove_directory( $destination );
			throw new RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped at output via esc_html in the status view.
		}

		return $destination;
	}

	// phpcs:disable Generic.PHP.NoSilencedErrors.Forbidden, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- self-update intentionally replaces files directly on the local filesystem of wp-content/mu-plugins/ (never a VIP-hosted, FTP-abstracted install); WP_Filesystem() is used for the download/extract steps, and the atomic rename()/rmdir() swap below has explicit backup and rollback on failure.

	/**
	 * Replaces the currently running loader file and plugin directory with
	 * the extracted release, backing up the originals first and rolling back
	 * if any step fails.
	 *
	 * @param string $extracted Directory the release was extracted into.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the release is malformed or the swap fails.
	 */
	private function swap( string $extracted ): void {
		$plugin_dir  = NETIVO_ACTION_LOGGER_MU_DIR;
		$loader_file = NETIVO_ACTION_LOGGER_MU_LOADER_FILE;

		$new_plugin_dir  = $extracted . '/netivo-action-logger-mu';
		$new_loader_file = $extracted . '/netivo-action-logger-mu-loader.php';

		if ( ! is_dir( $new_plugin_dir ) || ! is_file( $new_loader_file ) ) {
			throw new RuntimeException( 'The downloaded release is missing expected files.' );
		}

		$backup_dir    = $plugin_dir . '.bak-' . time();
		$backup_loader = $loader_file . '.bak-' . time();

		if ( ! @rename( $plugin_dir, $backup_dir ) ) {
			throw new RuntimeException( 'Could not back up the current plugin directory.' );
		}

		if ( ! @rename( $loader_file, $backup_loader ) ) {
			@rename( $backup_dir, $plugin_dir );
			throw new RuntimeException( 'Could not back up the current loader file.' );
		}

		if ( ! @rename( $new_plugin_dir, $plugin_dir ) || ! @rename( $new_loader_file, $loader_file ) ) {
			$this->remove_directory( $plugin_dir );
			@rename( $backup_dir, $plugin_dir );
			@rename( $backup_loader, $loader_file );
			throw new RuntimeException( 'Could not install the new release; rolled back to the previous version.' );
		}

		$this->remove_directory( $backup_dir );
		wp_delete_file( $backup_loader );
		$this->invalidate_opcache( $plugin_dir, $loader_file );
	}

	/**
	 * Drops swapped-in PHP files from opcache so the new code is used at once
	 * even when `opcache.validate_timestamps` is off.
	 *
	 * @param string $plugin_dir  Installed plugin directory.
	 * @param string $loader_file Installed loader file.
	 *
	 * @return void
	 */
	private function invalidate_opcache( string $plugin_dir, string $loader_file ): void {
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return;
		}

		opcache_invalidate( $loader_file, true ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.opcache_opcache_invalidate -- self-hosted mu-plugin (never VIP); required so swapped files take effect when validate_timestamps is off.

		if ( ! is_dir( $plugin_dir ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin_dir, RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				opcache_invalidate( $file->getPathname(), true ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.opcache_opcache_invalidate -- self-hosted mu-plugin (never VIP); required so swapped files take effect when validate_timestamps is off.
			}
		}
	}

	/**
	 * Recursively removes a directory (or a single file, if given one).
	 *
	 * @param string $path Path to remove.
	 *
	 * @return void
	 */
	private function remove_directory( string $path ): void {
		if ( ! is_dir( $path ) ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}

			return;
		}

		$items = scandir( $path );
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$this->remove_directory( $path . '/' . $item );
		}

		@rmdir( $path );
	}

	// phpcs:enable Generic.PHP.NoSilencedErrors.Forbidden, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir

	/**
	 * Reports an apply() outcome as an audit event, sent immediately so the
	 * triggering admin sees right away whether it reached the API.
	 *
	 * @param bool                 $success        Whether the update succeeded.
	 * @param string               $old_version    Version before the attempt.
	 * @param string               $new_version    Version the attempt targeted.
	 * @param string               $error          Failure reason, empty on success.
	 * @param Actor|null           $actor_override Optional actor override for remote updates.
	 * @param array<string, mixed> $extra_metadata Optional metadata merged into the audit event.
	 *
	 * @return array{success: bool, old_version: string, new_version: string, error: string}
	 */
	private function finish(
		bool $success,
		string $old_version,
		string $new_version,
		string $error,
		?Actor $actor_override = null,
		array $extra_metadata = []
	): array {
		try {
			$severity = $success || in_array( $error, self::NON_CRITICAL_FAILURES, true ) ? 'warning' : 'critical';
			$metadata = array_merge( $extra_metadata, array_filter( [ 'error' => $error ] ) );
			$event    = EventPayload::create(
				'system',
				$success ? 'mu_plugin_updated' : 'mu_plugin_update_failed',
				$actor_override ?? Actor::current( $this->config->trusted_proxies() ),
				[
					'type'  => 'plugin',
					'title' => 'Netivo Action Logger (MU)',
					'slug'  => 'netivo-action-logger-mu',
				],
				[
					'version' => [
						'old' => '' === $old_version ? null : $old_version,
						'new' => '' === $new_version ? null : $new_version,
					],
				],
				$metadata,
				$severity
			);

			$payload = $event->to_array();
			$sent    = $this->client->send( [ $payload ] );
			if ( ! $sent->is_delivered() ) {
				( $this->queue ?? new Queue() )->push( [ $payload ], $sent->error() );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return [
			'success'     => $success,
			'old_version' => $old_version,
			'new_version' => $new_version,
			'error'       => $error,
		];
	}
}
