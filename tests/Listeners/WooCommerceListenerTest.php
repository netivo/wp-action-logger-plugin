<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\ActionLoggerMU\Listeners\WooCommerceListener;
use WP_Error;

final class WooCommerceListenerTest extends ListenerTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->listen( WooCommerceListener::class );
	}

	public function test_logs_woocommerce_database_upgrade_once_per_request(): void {
		Functions\when( 'get_option' )->alias( static fn ( string $key, mixed $default = false ) => 'woocommerce_db_version' === $key ? '9.5.0' : $default );

		$this->fire( 'woocommerce_updated' );
		$this->fire( 'woocommerce_db_updated' );

		self::assertSame( [ 'wc_db_upgraded' ], $this->sink->actions() );
		$event = $this->last();
		self::assertSame( 'woocommerce', $event['category'] );
		self::assertSame( 'database', $event['entity']['type'] );
		self::assertSame( '9.5.0', $event['metadata']['db_version'] );
	}

	public function test_logs_webhook_delivery_failures_and_auto_disable(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static fn ( mixed $response ): int => is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0
		);
		Functions\when( 'wc_get_webhook' )->justReturn(
			new class {
				public function get_name(): string {
					return 'ERP Order Sync';
				}
				public function get_topic(): string {
					return 'order.updated';
				}
				public function get_delivery_url(): string {
					return 'https://erp.example.com/hooks/orders?secret=topsecret';
				}
				public function get_status(): string {
					return 'disabled';
				}
				public function get_failure_count(): int {
					return 5;
				}
			}
		);

		$this->fire( 'woocommerce_webhook_delivery', [], [ 'response' => [ 'code' => 200 ] ], 0.1, 10, 44 );
		$this->fire( 'woocommerce_webhook_delivery', [], [ 'response' => [ 'code' => 502 ] ], 1.25, 10, 44 );
		$this->fire( 'woocommerce_webhook_delivery', [], new WP_Error( 'http_request_failed', 'cURL timeout Bearer secret-token-value-12345' ), 3.0, 10, 44 );
		$this->fire( 'woocommerce_webhook_updated', 44 );
		$this->fire( 'woocommerce_webhook_updated', 44 );

		self::assertSame( [ 'webhook_delivery_failed', 'webhook_delivery_failed', 'webhook_disabled' ], $this->sink->actions() );

		$httpFail = $this->sink->events[0]->to_array();
		self::assertSame( 'warning', $httpFail['severity'] );
		self::assertSame( 'erp.example.com', $httpFail['metadata']['host'] );
		self::assertSame( '/hooks/orders', $httpFail['metadata']['path'] );
		self::assertSame( 502, $httpFail['metadata']['status_code'] );
		self::assertSame( 1250, $httpFail['metadata']['duration_ms'] );
		self::assertStringNotContainsString( 'topsecret', (string) json_encode( $httpFail ) );

		$wpErr = $this->sink->events[1]->to_array();
		self::assertSame( 'http_request_failed', $wpErr['metadata']['wp_error_code'] );
		self::assertStringNotContainsString( 'secret-token-value-12345', (string) json_encode( $wpErr ) );

		$disabled = $this->sink->events[2]->to_array();
		self::assertSame( 'critical', $disabled['severity'] );
		self::assertSame( 5, $disabled['metadata']['failure_count'] );
	}

	public function test_logs_out_of_band_payment_gateway_option_changes_with_masked_secrets(): void {
		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );
		$this->fire(
			'updated_option',
			'woocommerce_p24_settings',
			[ 'enabled' => 'no', 'api_key' => 'old-secret', 'title' => 'P24' ],
			[ 'enabled' => 'yes', 'api_key' => 'new-secret', 'title' => 'P24' ]
		);

		self::assertSame( [ 'payment_gateway_option_changed_oob' ], $this->sink->actions() );
		$event = $this->last();
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( 'no', $event['changes']['woocommerce_p24_settings.enabled']['old'] );
		self::assertSame( 'yes', $event['changes']['woocommerce_p24_settings.enabled']['new'] );
		self::assertSame( '[REDACTED]', $event['changes']['woocommerce_p24_settings.api_key']['new'] );
		self::assertStringNotContainsString( 'new-secret', (string) json_encode( $event ) );
	}
}
