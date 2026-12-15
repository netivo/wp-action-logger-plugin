<?php
/**
 * Created by Netivo for action-logger-mu
 *
 * @package Netivo\ActionLoggerMU
 */

namespace Netivo\ActionLoggerMU\Update;

use Netivo\ActionLoggerMU\Config;
use Netivo\ActionLoggerMU\Plugin;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class ReleaseClient
 *
 * Reads the latest published release from the Netivo Cloudflare repository
 * (`Config::update_url()`). GitHub Releases are used only as an explicit,
 * opt-in fallback: when `update_repo` is set to something other than the
 * built-in default. Private repositories are not supported: the token is sent
 * for the release metadata call only, and release assets are fetched anonymously.
 */
class ReleaseClient {

	/**
	 * Reason the last latest_release() call fell back or failed, empty otherwise.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * ReleaseClient constructor.
	 *
	 * @param Config $config Module configuration.
	 */
	public function __construct( private readonly Config $config ) {
	}

	/**
	 * Fetches the latest release, or null when it cannot be determined.
	 *
	 * @return array{
	 *     version: string,
	 *     tag: string,
	 *     zip_url: string,
	 *     html_url: string,
	 *     checksum_url: string|null,
	 *     sha256: string|null,
	 *     signature?: string|null,
	 *     signature_url?: string|null,
	 *     requires_php?: string,
	 *     requires_wp?: string,
	 *     tested_wp?: string,
	 *     changelog?: string
	 * }|null
	 */
	public function latest_release(): ?array {
		$this->last_error = '';

		$url = trim( $this->config->update_url() );
		if ( '' !== $url ) {
			$manifest_release = $this->latest_from_manifest( $url, $this->config->update_slug() );
			if ( null !== $manifest_release ) {
				return $manifest_release;
			}
		}

		// The GitHub fallback is opt-in: the built-in default repository is never used implicitly.
		$repo = trim( $this->config->update_repo() );
		if ( '' !== $repo ) {
			$this->last_error = 'The update manifest was unavailable; fell back to the configured GitHub repository ' . $repo . '.';

			return $this->latest_from_github( $repo );
		}

		return null;
	}

	/**
	 * Why the last latest_release() call used the GitHub fallback; empty when it did not.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Fetches release information from the Cloudflare repository JSON manifest.
	 *
	 * @param string $base_url Repository base URL.
	 * @param string $slug     Plugin slug.
	 *
	 * @return array{
	 *     version: string,
	 *     tag: string,
	 *     zip_url: string,
	 *     html_url: string,
	 *     checksum_url: string|null,
	 *     sha256: string|null,
	 *     signature: string|null,
	 *     signature_url: string|null,
	 *     requires_php: string,
	 *     requires_wp: string,
	 *     tested_wp: string,
	 *     changelog: string
	 * }|null
	 */
	private function latest_from_manifest( string $base_url, string $slug ): ?array {
		if ( '' === $slug ) {
			return null;
		}

		$manifest_url = sprintf( '%s/%s/info.json', rtrim( $base_url, '/' ), $slug );

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- read-only update check against Cloudflare CDN.
		$response = wp_remote_get(
			$manifest_url,
			[
				'headers' => [
					'Accept'     => 'application/json',
					'User-Agent' => 'netivo-action-logger-mu/' . Plugin::VERSION . '; ' . ( function_exists( 'home_url' ) ? home_url() : '' ),
				],
				'timeout' => 3,
			]
		);

		if ( $response instanceof WP_Error ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['latest'], $data['versions'] ) || ! is_array( $data['versions'] ) ) {
			return null;
		}

		$latest_version = (string) $data['latest'];
		$version_data   = $data['versions'][ $latest_version ] ?? null;

		if ( ! is_array( $version_data ) || ! isset( $version_data['download_url'] ) || ! is_string( $version_data['download_url'] ) ) {
			return null;
		}

		$tag          = isset( $version_data['tag'] ) && is_string( $version_data['tag'] ) ? $version_data['tag'] : 'v' . $latest_version;
		$checksum_url = isset( $version_data['checksum']['url'] ) && is_string( $version_data['checksum']['url'] ) ? $version_data['checksum']['url'] : null;
		$sha256       = isset( $version_data['checksum']['value'] ) && is_string( $version_data['checksum']['value'] ) ? strtolower( trim( $version_data['checksum']['value'] ) ) : null;

		return [
			'version'      => ltrim( $latest_version, 'v' ),
			'tag'          => $tag,
			'zip_url'      => $version_data['download_url'],
			'html_url'     => self::manifest_release_url( $data, $version_data, $tag ),
			'checksum_url' => $checksum_url,
			'sha256'       => $sha256,
			'signature'    => isset( $version_data['signature'] ) && is_string( $version_data['signature'] ) ? trim( $version_data['signature'] ) : null,
			'signature_url' => isset( $version_data['signature_url'] ) && is_string( $version_data['signature_url'] ) ? $version_data['signature_url'] : null,
			'requires_php' => isset( $version_data['requires_php'] ) && is_string( $version_data['requires_php'] ) ? $version_data['requires_php'] : '8.2',
			'requires_wp'  => isset( $version_data['requires_wp'] ) && is_string( $version_data['requires_wp'] ) ? $version_data['requires_wp'] : '6.3',
			'tested_wp'    => isset( $version_data['tested_wp'] ) && is_string( $version_data['tested_wp'] ) ? $version_data['tested_wp'] : '6.7',
			'changelog'    => isset( $version_data['changelog'] ) && is_string( $version_data['changelog'] ) ? $version_data['changelog'] : '',
		];
	}

	/**
	 * Legacy GitHub Releases client for fallback or backward compatibility.
	 *
	 * @param string $repo Repository owner/name.
	 *
	 * @return array{
	 *     version: string,
	 *     tag: string,
	 *     zip_url: string,
	 *     html_url: string,
	 *     checksum_url: string|null,
	 *     sha256: null,
	 *     signature_url: string|null
	 * }|null
	 */
	private function latest_from_github( string $repo ): ?array {
		$headers = [
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'netivo-action-logger-mu',
		];
		$token   = $this->config->update_token();
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- read-only GitHub API call, never run on a VIP-hosted platform; result is cached by Updater::check().
		$response = wp_remote_get(
			sprintf( 'https://api.github.com/repos/%s/releases/latest', $repo ),
			[
				'headers' => $headers,
				'timeout' => 3,
			]
		);

		if ( $response instanceof WP_Error ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$release = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $release ) || ! isset( $release['tag_name'] ) || ! is_string( $release['tag_name'] ) ) {
			return null;
		}

		$zip_url = self::zip_asset_url( $release );
		if ( null === $zip_url ) {
			return null;
		}

		return [
			'version'      => ltrim( $release['tag_name'], 'v' ),
			'tag'          => $release['tag_name'],
			'zip_url'      => $zip_url,
			'html_url'     => is_string( $release['html_url'] ?? null ) ? $release['html_url'] : '',
			'checksum_url' => self::sibling_asset_url( $release, $zip_url, '.sha256' ),
			'sha256'       => null,
			'signature_url' => self::sibling_asset_url( $release, $zip_url, '.sig' ),
		];
	}

	/**
	 * Finds the first `.zip` asset attached to a release.
	 *
	 * @param array<string, mixed> $release Decoded GitHub release.
	 *
	 * @return string|null
	 */
	private static function zip_asset_url( array $release ): ?string {
		$assets = is_array( $release['assets'] ?? null ) ? $release['assets'] : [];

		foreach ( $assets as $asset ) {
			if (
				is_array( $asset )
				&& isset( $asset['browser_download_url'] )
				&& is_string( $asset['browser_download_url'] )
				&& str_ends_with( $asset['browser_download_url'], '.zip' )
			) {
				return $asset['browser_download_url'];
			}
		}

		return null;
	}

	/**
	 * Finds a `<zip-filename><suffix>` asset (`.sha256` checksum or `.sig`
	 * Ed25519 signature) published alongside the zip, if any. The checksum only
	 * proves integrity (it comes from the same release as the zip); the signature
	 * is what authenticates it. A release without the asset yields null, which
	 * `Updater` treats as a failure when a checksum or a signing key is required.
	 *
	 * @param array<string, mixed> $release Decoded GitHub release.
	 * @param string                $zip_url Resolved zip asset URL, to derive the expected sibling filename.
	 * @param string                $suffix  Filename suffix appended to the zip name (`.sha256` or `.sig`).
	 *
	 * @return string|null
	 */
	private static function sibling_asset_url( array $release, string $zip_url, string $suffix ): ?string {
		$assets        = is_array( $release['assets'] ?? null ) ? $release['assets'] : [];
		$zip_basename  = basename( (string) wp_parse_url( $zip_url, PHP_URL_PATH ) );
		$expected_name = $zip_basename . $suffix;

		foreach ( $assets as $asset ) {
			if (
				is_array( $asset )
				&& isset( $asset['name'], $asset['browser_download_url'] )
				&& is_string( $asset['name'] )
				&& is_string( $asset['browser_download_url'] )
				&& $asset['name'] === $expected_name
			) {
				return $asset['browser_download_url'];
			}
		}

		return null;
	}

	/**
	 * Resolves the release notes URL for a manifest entry, preferring explicit
	 * release URLs, the repository's GitHub release tag URL, or a release URL
	 * derived from a GitHub download asset before falling back to homepage.
	 *
	 * @param array<string, mixed> $data         Decoded manifest payload.
	 * @param array<string, mixed> $version_data Version entry from the manifest.
	 * @param string               $tag          Resolved release tag.
	 *
	 * @return string
	 */
	private static function manifest_release_url( array $data, array $version_data, string $tag ): string {
		foreach ( [ 'release_url', 'html_url' ] as $key ) {
			if ( isset( $version_data[ $key ] ) && is_string( $version_data[ $key ] ) ) {
				$trimmed = trim( $version_data[ $key ] );
				if ( '' !== $trimmed ) {
					return $trimmed;
				}
			}
		}

		if ( isset( $data['repository'] ) && is_string( $data['repository'] ) ) {
			$repo = rtrim( trim( $data['repository'] ), '/' );
			if ( '' !== $repo && ( str_starts_with( $repo, 'https://' ) || str_starts_with( $repo, 'http://' ) ) ) {
				if ( str_ends_with( strtolower( $repo ), '.git' ) ) {
					$repo = rtrim( substr( $repo, 0, -4 ), '/' );
				}

				return '' !== $tag
					? $repo . '/releases/tag/' . rawurlencode( $tag )
					: $repo . '/releases';
			}
		}

		if (
			isset( $version_data['download_url'] )
			&& is_string( $version_data['download_url'] )
			&& 1 === preg_match( '#^(https://github\.com/[^/]+/[^/]+)/releases/download/([^/]+)/#i', trim( $version_data['download_url'] ), $matches )
		) {
			$resolved_tag = '' !== $tag ? $tag : $matches[2];

			return $matches[1] . '/releases/tag/' . rawurlencode( $resolved_tag );
		}

		if ( isset( $data['homepage'] ) && is_string( $data['homepage'] ) ) {
			return trim( $data['homepage'] );
		}

		return '';
	}
}
