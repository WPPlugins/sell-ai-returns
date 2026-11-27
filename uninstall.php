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

/* ── 0. Delete attachment files (before their table is dropped) ─────── */
$sellai_returns_uploads = wp_upload_dir( null, false );
$sellai_returns_basedir = realpath( (string) $sellai_returns_uploads['basedir'] );

if ( $sellai_returns_basedir ) {
	$sellai_returns_basedir .= DIRECTORY_SEPARATOR;

	// Covers the private directory and files stored by older versions in uploads/YYYY/MM.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$sellai_returns_paths = (array) $wpdb->get_col( "SELECT file_path FROM `{$wpdb->prefix}sellai_returns_attachments`" );

	foreach ( $sellai_returns_paths as $sellai_returns_path ) {
		$sellai_returns_real = realpath( (string) $sellai_returns_path );
		if ( $sellai_returns_real && is_file( $sellai_returns_real ) && str_starts_with( $sellai_returns_real, $sellai_returns_basedir ) ) {
			wp_delete_file( $sellai_returns_real );
		}
	}

	// Private directory (flat): remaining files incl. .htaccess / index.php, then the folder.
	$sellai_returns_dir = $sellai_returns_basedir . 'sellai-returns';
	if ( is_dir( $sellai_returns_dir ) ) {
		foreach ( (array) scandir( $sellai_returns_dir ) as $sellai_returns_file ) {
			if ( is_file( $sellai_returns_dir . DIRECTORY_SEPARATOR . $sellai_returns_file ) ) {
				wp_delete_file( $sellai_returns_dir . DIRECTORY_SEPARATOR . $sellai_returns_file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing the plugin's own empty upload folder.
		rmdir( $sellai_returns_dir );
	}
}

/* ── 1. Drop plugin tables ───────────────────────────────────────────── */
$sellai_returns_tables = [
	'sellai_returns_requests',
	'sellai_returns_attachments',
	'sellai_returns_notes',
	'sellai_returns_status_log',
	'sellai_returns_verify_tokens',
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
	'sellai_returns_schema_version',
	'sellai_returns_flush_rewrite',
	'sellai_returns_withdrawal_notice_dismissed',
	// Legacy: written by the monthly limit removed in 1.5.0; may remain on older installs.
	'sellai_returns_monthly_count',
	'sellai_returns_monthly_period',
];

foreach ( $sellai_returns_options as $sellai_returns_option ) {
	delete_option( $sellai_returns_option );
	delete_site_option( $sellai_returns_option );
}

/* ── 3. Clear transients ─────────────────────────────────────────────── */
// Legacy monthly-limit cache (pre-1.5.0).
delete_transient( 'sellai_returns_monthly_count_cache' );
delete_site_transient( 'sellai_returns_monthly_count_cache' );

// Prefixes are escaped with esc_like(): an unescaped "_" is a LIKE wildcard
// and could match other plugins' options. Only Sell.AI Returns entries go.
foreach ( [ '_transient_sellai_returns_', '_transient_timeout_sellai_returns_', 'sellai_returns_refund_lock_' ] as $sellai_returns_prefix ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( $sellai_returns_prefix ) . '%'
		)
	);
}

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
wp_clear_scheduled_hook( 'sellai_returns_daily_cleanup' );
wp_clear_scheduled_hook( 'sellai_returns_monthly_reset_check' ); // Legacy (pre-1.5.0).
