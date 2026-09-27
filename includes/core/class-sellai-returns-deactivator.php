<?php
/**
 * Plugin deactivation handler.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Deactivator
 *
 * Runs when the plugin is deactivated. Does NOT delete data —
 * that happens only via uninstall.php when the user explicitly deletes the plugin.
 */
class SellAI_Returns_Deactivator {

	/**
	 * Run deactivation routines.
	 */
	public static function deactivate(): void {
		self::clear_cron();
		flush_rewrite_rules();
	}

	/**
	 * Remove all scheduled cron events registered by this plugin.
	 */
	private static function clear_cron(): void {
		wp_clear_scheduled_hook( 'sellai_returns_daily_cleanup' );
		wp_clear_scheduled_hook( 'sellai_returns_monthly_reset_check' ); // Legacy (pre-1.5.0).
	}
}
