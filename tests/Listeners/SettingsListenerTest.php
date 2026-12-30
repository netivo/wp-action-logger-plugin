<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests\Listeners;

use Brain\Monkey\Filters;
use Netivo\ActionLoggerMU\Listeners\SettingsListener;

final class SettingsListenerTest extends ListenerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->listen( SettingsListener::class );
	}

	public function test_logs_tracked_option_with_old_and_new_value(): void {
		$this->fire( 'updated_option', 'siteurl', 'https://old.example', 'https://new.example' );

		$event = $this->last();
		self::assertSame( 'settings', $event['category'] );
		self::assertSame( 'option_updated', $event['action'] );
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( [ 'type' => 'option', 'title' => 'siteurl', 'slug' => 'siteurl' ], $event['entity'] );
		self::assertSame( [ 'siteurl' => [ 'old' => 'https://old.example', 'new' => 'https://new.example' ] ], $event['changes'] );
	}

	public function test_permalink_changes_have_their_own_action(): void {
		$this->fire( 'updated_option', 'permalink_structure', '/?p=%post_id%', '/%postname%/' );

		self::assertSame( 'permalink_structure_changed', $this->last()['action'] );
		self::assertSame( 'warning', $this->last()['severity'] );
	}

	public function test_administrator_default_role_is_critical(): void {
		$this->fire( 'updated_option', 'default_role', 'subscriber', 'administrator' );

		self::assertSame( 'critical', $this->last()['severity'] );
	}

	public function test_ignores_untracked_options_transients_and_own_status(): void {
		$this->fire( 'updated_option', '_transient_feed_123', 'a', 'b' );
		$this->fire( 'updated_option', 'cron', [], [ 1 ] );
		$this->fire( 'updated_option', 'nt_mu_action_logger_status', [], [ 'last_success_at' => 1 ] );

		self::assertSame( [], $this->sink->events );
	}

	public function test_tracked_options_are_filterable(): void {
		Filters\expectApplied( 'netivo_action_logger_mu_tracked_options' )->andReturnUsing(
			static fn ( array $options ): array => [ 'woocommerce_currency' => 'warning' ] + $options
		);

		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );

		self::assertSame( 'warning', $this->last()['severity'] );
	}

	public function test_an_unknown_severity_from_the_filter_falls_back_to_info(): void {
		Filters\expectApplied( 'netivo_action_logger_mu_tracked_options' )->andReturnUsing(
			static fn ( array $options ): array => [ 'woocommerce_currency' => 'urgent' ] + $options
		);

		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );

		self::assertSame( 'info', $this->last()['severity'] );
	}

	public function test_suppresses_non_critical_option_writes_during_plugin_activation(): void {
		$this->fire( 'activate_plugin' );
		$this->fire( 'updated_option', 'blogdescription', 'old', 'new' );
		$this->fire( 'updated_option', 'siteurl', 'https://a.example', 'https://evil.example' );
		$this->fire( 'activated_plugin' );
		$this->fire( 'updated_option', 'blogdescription', 'new', 'after' );

		self::assertCount( 2, $this->sink->events );
		self::assertSame( 'siteurl', $this->sink->events[0]->entity()['title'] );
		self::assertSame( 'blogdescription', $this->sink->events[1]->entity()['title'] );
	}

	public function test_logs_added_option_skips_noop_and_protects_new_admin_email(): void {
		$this->fire( 'activate_plugin' );
		$this->fire( 'added_option', 'new_admin_email', 'pending@example.com' );
		$this->fire( 'updated_option', 'blogname', 'Same', 'Same' );
		$this->fire( 'shutdown' );
		$this->fire( 'updated_option', 'blogdescription', 'old', 'new' );

		self::assertCount( 2, $this->sink->events );
		self::assertSame( 'new_admin_email', $this->sink->events[0]->entity()['title'] );
		self::assertSame( [ 'new_admin_email' => [ 'old' => null, 'new' => 'pending@example.com' ] ], $this->sink->events[0]->changes() );
		self::assertSame( 'blogdescription', $this->sink->events[1]->entity()['title'] );
	}
}
