<?php
/**
 * Plugin activation handler.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Activator
 *
 * Runs once when the plugin is activated via Plugins → Activate.
 */
class SellAI_Returns_Activator {

	/**
	 * Run activation routines.
	 */
	public static function activate(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/database/class-sellai-returns-db-schema.php';
		SellAI_Returns_DB_Schema::install();

		self::set_defaults();
		self::schedule_cron();
		self::flush_rewrite_rules();
	}

	/**
	 * Store default options on first activation.
	 */
	private static function set_defaults(): void {
		add_option( 'sellai_returns_version', SELLAI_RETURNS_VERSION, '', false );
		add_option( 'sellai_returns_settings', self::default_settings(), '', false );
		add_option( 'sellai_returns_do_activation_redirect', true, '', false );
	}

	/**
	 * Default plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return [
			'delete_data_on_uninstall' => false,
		];
	}

	/**
	 * Schedule recurring cron events. Also called on version upgrade.
	 */
	public static function schedule_cron(): void {
		// Leftover of the monthly submission limit removed in 1.5.0 — it has no handler.
		wp_clear_scheduled_hook( 'sellai_returns_monthly_reset_check' );

		if ( ! wp_next_scheduled( 'sellai_returns_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'sellai_returns_daily_cleanup' );
		}
	}

	/**
	 * Flush rewrite rules so any custom endpoints register correctly.
	 */
	private static function flush_rewrite_rules(): void {
		flush_rewrite_rules();
	}
}
