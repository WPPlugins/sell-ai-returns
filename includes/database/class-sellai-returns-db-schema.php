<?php
/**
 * Database schema installer and upgrader.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_DB_Schema
 *
 * Manages creation and migration of all plugin database tables.
 * Uses dbDelta() — safe to call on every activation and upgrade.
 */
class SellAI_Returns_DB_Schema {

	const SCHEMA_VERSION        = 5;
	const OPTION_SCHEMA_VERSION = 'sellai_returns_schema_version';

	/**
	 * Install or upgrade all tables. Safe to call repeatedly (dbDelta is idempotent).
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		dbDelta( self::get_schema( $wpdb->prefix, $charset_collate ) );

		update_option( self::OPTION_SCHEMA_VERSION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Run install() only when the stored schema version is outdated.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION_SCHEMA_VERSION, 0 ) < self::SCHEMA_VERSION ) {
			self::install();
		}
	}

	/**
	 * Build all CREATE TABLE statements for dbDelta.
	 *
	 * Rules enforced for dbDelta compatibility:
	 *  – Each field on its own line
	 *  – Two spaces before PRIMARY KEY definition
	 *  – KEY keyword (not INDEX)
	 *  – No backticks around field names
	 *  – Lowercase field types
	 *  – Uppercase SQL keywords
	 */
	private static function get_schema( string $prefix, string $charset_collate ): string {
		$requests      = $prefix . 'sellai_returns_requests';
		$attachments   = $prefix . 'sellai_returns_attachments';
		$notes         = $prefix . 'sellai_returns_notes';
		$status_log    = $prefix . 'sellai_returns_status_log';
		$verify_tokens = $prefix . 'sellai_returns_verify_tokens';

		return "
CREATE TABLE {$requests} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  request_type varchar(20) NOT NULL DEFAULT 'return',
  legal_basis varchar(50) NOT NULL DEFAULT '',
  status varchar(30) NOT NULL DEFAULT 'pending',
  customer_name varchar(255) NOT NULL DEFAULT '',
  customer_email varchar(200) NOT NULL DEFAULT '',
  subject varchar(500) NOT NULL DEFAULT '',
  description longtext NOT NULL,
  products_json mediumtext NOT NULL,
  requested_resolution varchar(30) NOT NULL DEFAULT '',
  wc_refund_ids varchar(255) NOT NULL DEFAULT '',
  refunded_at datetime DEFAULT NULL,
  deadline_at datetime DEFAULT NULL,
  resolved_at datetime DEFAULT NULL,
  deleted_at datetime DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY customer_id (customer_id),
  KEY status (status),
  KEY deleted_at (deleted_at),
  KEY created_at (created_at)
) {$charset_collate};

CREATE TABLE {$attachments} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL DEFAULT 0,
  file_name varchar(255) NOT NULL DEFAULT '',
  file_path varchar(1000) NOT NULL DEFAULT '',
  file_url varchar(1000) NOT NULL DEFAULT '',
  file_size bigint(20) unsigned NOT NULL DEFAULT 0,
  file_type varchar(100) NOT NULL DEFAULT '',
  uploaded_by bigint(20) unsigned NOT NULL DEFAULT 0,
  uploaded_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY request_id (request_id)
) {$charset_collate};

CREATE TABLE {$notes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  content longtext NOT NULL,
  is_customer_visible tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY request_id (request_id)
) {$charset_collate};

CREATE TABLE {$status_log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL DEFAULT 0,
  old_status varchar(30) NOT NULL DEFAULT '',
  new_status varchar(30) NOT NULL DEFAULT '',
  changed_by bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(1000) NOT NULL DEFAULT '',
  changed_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY request_id (request_id)
) {$charset_collate};

CREATE TABLE {$verify_tokens} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(200) NOT NULL DEFAULT '',
  token varchar(64) NOT NULL DEFAULT '',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  expires_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  used_at datetime DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY email (email),
  KEY expires_at (expires_at)
) {$charset_collate};
";
	}
}
