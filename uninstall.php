<?php
/**
 * Sell.AI Returns — Uninstall script.
 *
 * Called by WordPress when the plugin is deleted via Plugins → Delete.
 * Data is only removed when the user has explicitly enabled
 * "Usuń wszystkie dane przy odinstalowaniu" in the plugin settings.
 *
 * @package SellAiReturns
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$sellai_returns_opts = get_option( 'sellai_returns_settings', [] );

if ( empty( $sellai_returns_opts['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

/* ── 1. Drop plugin tables ───────────────────────────────────────────── */
$sellai_returns_tables = [
	'sellai_returns_requests',
	'sellai_returns_attachments',
	'sellai_returns_notes',
	'sellai_returns_status_log',
];

foreach ( $sellai_returns_tables as $sellai_returns_table ) {
	$sellai_returns_full_table = $wpdb->prefix . $sellai_returns_table;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS `{$sellai_returns_full_table}`" );
}

/* ── 2. Delete all plugin options ───────────────────────────────────── */
$sellai_returns_options = [
	'sellai_returns_settings',
	'sellai_returns_version',
	'sellai_returns_do_activation_redirect',
	'sellai_returns_monthly_count',
	'sellai_returns_monthly_period',
];

foreach ( $sellai_returns_options as $sellai_returns_option ) {
	delete_option( $sellai_returns_option );
	delete_site_option( $sellai_returns_option );
}

/* ── 3. Clear transients ─────────────────────────────────────────────── */
delete_transient( 'sellai_returns_monthly_count_cache' );
delete_site_transient( 'sellai_returns_monthly_count_cache' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '_transient_sellai_returns_%'
	    OR option_name LIKE '_transient_timeout_sellai_returns_%'"
);

/* ── 4. Delete per-request Base. return_id entries ─────────────── */
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE 'sellai\_returns\_bl\_%'"
);

/* ── 5. Delete user meta (SMTP notice dismissed flag) ───────────────── */
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time uninstall cleanup on a core table.
$wpdb->delete( $wpdb->usermeta, [ 'meta_key' => 'sellai_returns_smtp_dismissed' ] );

/* ── 6. Clear scheduled cron events ─────────────────────────────────── */
wp_clear_scheduled_hook( 'sellai_returns_monthly_reset_check' );
