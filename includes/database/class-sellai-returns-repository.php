<?php
/**
 * Data-access layer for all return/complaint tables.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SellAI_Returns_Request' ) ) {
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/models/class-sellai-returns-request.php';
}

/**
 * Class SellAI_Returns_Repository
 *
 * All database access for the plugin tables. Uses $wpdb directly — no ORM.
 * All user-supplied values go through $wpdb->prepare() or $wpdb->insert/update.
 */
class SellAI_Returns_Repository {

	// ── Requests ─────────────────────────────────────────────────────────────

	/**
	 * Insert a new request and return the new ID (or false on failure).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function insert( array $data ): int|false {
		global $wpdb;

		$now      = current_time( 'mysql', true );
		$defaults = [
			'order_id'             => 0,
			'customer_id'          => 0,
			'request_type'         => SellAI_Returns_Request::TYPE_RETURN,
			'legal_basis'          => '',
			'status'               => SellAI_Returns_Request::STATUS_PENDING,
			'customer_name'        => '',
			'customer_email'       => '',
			'subject'              => '',
			'description'          => '',
			'products_json'        => '',
			'requested_resolution' => '',
			'deadline_at'          => null,
			'resolved_at'          => null,
			'created_at'           => $now,
			'updated_at'           => $now,
		];

		$data = wp_parse_args( $data, $defaults );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->insert(
			self::table( 'requests' ),
			[
				'order_id'             => (int) $data['order_id'],
				'customer_id'          => (int) $data['customer_id'],
				'request_type'         => $data['request_type'],
				'legal_basis'          => $data['legal_basis'],
				'status'               => $data['status'],
				'customer_name'        => $data['customer_name'],
				'customer_email'       => $data['customer_email'],
				'subject'              => $data['subject'],
				'description'          => $data['description'],
				'products_json'        => $data['products_json'],
				'requested_resolution' => $data['requested_resolution'],
				'deadline_at'          => $data['deadline_at'],
				'resolved_at'          => $data['resolved_at'],
				'created_at'           => $data['created_at'],
				'updated_at'           => $data['updated_at'],
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		return $result !== false ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Fetch a single request by ID.
	 */
	public static function get( int $id ): ?SellAI_Returns_Request {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'requests' ) . ' WHERE id = %d LIMIT 1',
				$id
			),
			ARRAY_A
		);

		return $row ? SellAI_Returns_Request::from_row( $row ) : null;
	}

	/**
	 * Fetch a request for a customer-facing view: only when it belongs to the
	 * given WP user account and is not in the trash.
	 */
	public static function get_for_customer( int $id, int $customer_id ): ?SellAI_Returns_Request {
		global $wpdb;

		if ( $customer_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'requests' ) . ' WHERE id = %d AND customer_id = %d AND deleted_at IS NULL LIMIT 1',
				$id,
				$customer_id
			),
			ARRAY_A
		);

		return $row ? SellAI_Returns_Request::from_row( $row ) : null;
	}

	/**
	 * Update specific fields on a request. Always stamps updated_at.
	 *
	 * @param array<string, mixed> $data  Columns to update (id and created_at are ignored).
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		unset( $data['id'], $data['created_at'] );
		$data['updated_at'] = current_time( 'mysql', true );

		if ( count( $data ) === 1 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->update( self::table( 'requests' ), $data, [ 'id' => $id ] );

		return $result !== false;
	}

	/**
	 * Move a request to the trash (soft delete). Related rows are kept so the
	 * request can be fully restored.
	 */
	public static function trash( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->update(
			self::table( 'requests' ),
			[ 'deleted_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);
		return $result !== false;
	}

	/**
	 * Restore a request from the trash.
	 */
	public static function restore( int $id ): bool {
		global $wpdb;
		$table = self::table( 'requests' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
			"UPDATE {$table} SET deleted_at = NULL, updated_at = %s WHERE id = %d",
			current_time( 'mysql', true ),
			$id
		) );
		return $result !== false;
	}

	/**
	 * Permanently delete a request and all its related rows (notes, status log, attachments),
	 * including the uploaded attachment files.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		// Files first — the attachment rows are the only record of their paths.
		foreach ( self::get_attachments( $id ) as $attachment ) {
			SellAI_Returns_Attachments::delete_file( (string) $attachment['file_path'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->delete( self::table( 'notes' ), [ 'request_id' => $id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->delete( self::table( 'status_log' ), [ 'request_id' => $id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->delete( self::table( 'attachments' ), [ 'request_id' => $id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->delete( self::table( 'requests' ), [ 'id' => $id ], [ '%d' ] );

		return $result !== false;
	}

	/**
	 * Fetch a paginated, filtered list of requests.
	 *
	 * @param  array<string, mixed>   $args
	 * @return SellAI_Returns_Request[]
	 */
	public static function get_list( array $args = [] ): array {
		global $wpdb;

		[ $where_sql, $values, $orderby, $order, $per_page, $offset ] = self::build_query_parts( $args );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- values are spread into prepare(); the replacement count matches the placeholders at runtime.
		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
			'SELECT * FROM ' . self::table( 'requests' ) . " WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
			...array_merge( $values, [ $per_page, $offset ] )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql already built with $wpdb->prepare(); table name from internal whitelist; direct query on a custom plugin table, not cacheable here.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return array_map(
			static fn( array $row ) => SellAI_Returns_Request::from_row( $row ),
			$rows ?: []
		);
	}

	/**
	 * Count requests matching the given filters.
	 *
	 * @param array<string, mixed> $args
	 */
	public static function count( array $args = [] ): int {
		global $wpdb;

		[ $where_sql, $values ] = self::build_query_parts( $args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
		$base = 'SELECT COUNT(*) FROM ' . self::table( 'requests' ) . " WHERE {$where_sql}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
		$sql = empty( $values ) ? $base : $wpdb->prepare( $base, ...$values );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql built with $wpdb->prepare() when values are present; table name from internal whitelist; direct query on a custom plugin table, not cacheable here.
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * All requests for a given WooCommerce order.
	 *
	 * @return SellAI_Returns_Request[]
	 */
	public static function get_by_order( int $order_id ): array {
		return self::get_list( [ 'order_id' => $order_id, 'per_page' => 100, 'page' => 1 ] );
	}

	/**
	 * Fetch non-trashed requests submitted from the given WP user account.
	 *
	 * Guest requests (customer_id = 0) are never matched by email: account
	 * emails are not verified, so they do not prove ownership.
	 *
	 * @return SellAI_Returns_Request[]
	 */
	public static function get_by_customer(
		int $customer_id,
		int $per_page = 10,
		int $page = 1
	): array {
		global $wpdb;

		if ( $customer_id <= 0 ) {
			return [];
		}

		$offset = max( 0, $page - 1 ) * $per_page;

		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
			'SELECT * FROM ' . self::table( 'requests' )
			. ' WHERE customer_id = %d AND deleted_at IS NULL'
			. ' ORDER BY created_at DESC LIMIT %d OFFSET %d',
			$customer_id,
			$per_page,
			$offset
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql already built with $wpdb->prepare(); table name from internal whitelist; direct query on a custom plugin table, not cacheable here.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return array_map(
			static fn( array $row ) => SellAI_Returns_Request::from_row( $row ),
			$rows ?: []
		);
	}

	/**
	 * Count requests for a customer (same scope as get_by_customer).
	 */
	public static function count_by_customer( int $customer_id ): int {
		global $wpdb;

		if ( $customer_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT COUNT(*) FROM ' . self::table( 'requests' )
				. ' WHERE customer_id = %d AND deleted_at IS NULL',
				$customer_id
			)
		);
	}

	/**
	 * Fetch requests submitted with the given email address, trashed ones included
	 * (personal data export / erasure).
	 *
	 * @return SellAI_Returns_Request[]
	 */
	public static function get_by_email( string $email, int $per_page, int $page = 1 ): array {
		global $wpdb;

		if ( '' === $email ) {
			return [];
		}

		$offset = max( 0, $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'requests' ) . ' WHERE customer_email = %s ORDER BY id ASC LIMIT %d OFFSET %d',
				$email,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ) => SellAI_Returns_Request::from_row( $row ),
			$rows ?: []
		);
	}

	// ── Verification tokens ───────────────────────────────────────────────────

	/**
	 * Create a new 6-digit OTP token for the given email and store only its hash.
	 * Returns the plain-text token string.
	 */
	public static function create_verification_token( string $email ): string {
		global $wpdb;

		$table = self::table( 'verify_tokens' );
		$now   = current_time( 'mysql', true );

		// Purge only rows older than the rate-limit window so count_tokens_last_hour() still sees them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"DELETE FROM {$table} WHERE email = %s AND created_at < %s",
				$email,
				gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS )
			)
		);

		$token = str_pad( (string) wp_rand( 0, 999999 ), 6, '0', STR_PAD_LEFT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->insert(
			$table,
			[
				'email'      => $email,
				'token'      => self::hash_token( $token ),
				'attempts'   => 0,
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 900 ), // 15 minutes
				'used_at'    => null,
				'created_at' => $now,
			],
			[ '%s', '%s', '%d', '%s', '%s', '%s' ]
		);

		return $token;
	}

	/**
	 * Verify a token for an email address.
	 *
	 * Returns true and marks the token as used on success.
	 * Returns false if token not found, expired, already used, or too many attempts.
	 * Increments the attempt counter on every call (hit or miss) in a single
	 * conditional UPDATE, so parallel requests cannot exceed the limit.
	 */
	public static function verify_token( string $email, string $token ): bool {
		global $wpdb;

		$table = self::table( 'verify_tokens' );
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"SELECT * FROM {$table}
				 WHERE email = %s AND expires_at >= %s AND used_at IS NULL
				 ORDER BY created_at DESC LIMIT 1",
				$email,
				$now
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return false;
		}

		// Claim one attempt; blocked after 5.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"UPDATE {$table} SET attempts = attempts + 1 WHERE id = %d AND attempts < %d",
				(int) $row['id'],
				5
			)
		);

		if ( 1 !== $claimed ) {
			return false;
		}

		// Rows created before hashing hold a plain code and never match.
		if ( ! hash_equals( (string) $row['token'], self::hash_token( $token ) ) ) {
			return false;
		}

		// Mark as used; only one parallel request can win.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$used = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"UPDATE {$table} SET used_at = %s WHERE id = %d AND used_at IS NULL",
				$now,
				(int) $row['id']
			)
		);

		return 1 === $used;
	}

	/**
	 * Check how many tokens were created for this email in the last hour (rate limiting).
	 */
	public static function count_tokens_last_hour( string $email ): int {
		global $wpdb;

		$table   = self::table( 'verify_tokens' );
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - 3600 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"SELECT COUNT(*) FROM {$table} WHERE email = %s AND created_at >= %s",
				$email,
				$cutoff
			)
		);
	}

	/**
	 * Delete verification codes older than 24 hours (daily cleanup cron).
	 * Codes expire after 15 minutes, so every such row is expired or used.
	 *
	 * @return int Number of deleted rows.
	 */
	public static function purge_verification_tokens(): int {
		global $wpdb;

		$table  = self::table( 'verify_tokens' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return (int) $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				"DELETE FROM {$table} WHERE created_at < %s",
				$cutoff
			)
		);
	}

	// ── Notes ─────────────────────────────────────────────────────────────────

	/**
	 * @param array{content: string, author_id?: int, is_customer_visible?: int} $data
	 */
	public static function insert_note( int $request_id, array $data ): int|false {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->insert(
			self::table( 'notes' ),
			[
				'request_id'          => $request_id,
				'author_id'           => (int) ( $data['author_id'] ?? get_current_user_id() ),
				'content'             => (string) ( $data['content'] ?? '' ),
				'is_customer_visible' => (int) ( $data['is_customer_visible'] ?? 0 ),
				'created_at'          => current_time( 'mysql', true ),
			],
			[ '%d', '%d', '%s', '%d', '%s' ]
		);

		return $result !== false ? (int) $wpdb->insert_id : false;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_notes( int $request_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'notes' ) . ' WHERE request_id = %d ORDER BY created_at ASC',
				$request_id
			),
			ARRAY_A
		) ?: [];
	}

	public static function delete_note( int $note_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->delete( self::table( 'notes' ), [ 'id' => $note_id ], [ '%d' ] ) !== false;
	}

	// ── Status log ────────────────────────────────────────────────────────────

	public static function log_status_change(
		int $request_id,
		string $old_status,
		string $new_status,
		int $changed_by = 0,
		string $note = ''
	): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$wpdb->insert(
			self::table( 'status_log' ),
			[
				'request_id' => $request_id,
				'old_status' => $old_status,
				'new_status' => $new_status,
				'changed_by' => $changed_by ?: (int) get_current_user_id(),
				'note'       => $note,
				'changed_at' => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%d', '%s', '%s' ]
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_status_log( int $request_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'status_log' ) . ' WHERE request_id = %d ORDER BY changed_at ASC',
				$request_id
			),
			ARRAY_A
		) ?: [];
	}

	// ── Attachments ───────────────────────────────────────────────────────────

	/**
	 * @param array{file_name: string, file_path: string, file_url: string, file_size?: int, file_type?: string, uploaded_by?: int} $data
	 */
	public static function insert_attachment( int $request_id, array $data ): int|false {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$result = $wpdb->insert(
			self::table( 'attachments' ),
			[
				'request_id'  => $request_id,
				'file_name'   => (string) ( $data['file_name'] ?? '' ),
				'file_path'   => (string) ( $data['file_path'] ?? '' ),
				'file_url'    => (string) ( $data['file_url'] ?? '' ),
				'file_size'   => (int) ( $data['file_size'] ?? 0 ),
				'file_type'   => (string) ( $data['file_type'] ?? '' ),
				'uploaded_by' => (int) ( $data['uploaded_by'] ?? 0 ),
				'uploaded_at' => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
		);

		return $result !== false ? (int) $wpdb->insert_id : false;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_attachments( int $request_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'attachments' ) . ' WHERE request_id = %d ORDER BY uploaded_at ASC',
				$request_id
			),
			ARRAY_A
		) ?: [];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get_attachment( int $attachment_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'attachments' ) . ' WHERE id = %d LIMIT 1',
				$attachment_id
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Attachments stored by versions before private storage (they still have a public file_url).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_legacy_attachments( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from internal whitelist; all values are prepared with $wpdb->prepare().
				'SELECT * FROM ' . self::table( 'attachments' ) . " WHERE file_url <> '' ORDER BY id ASC LIMIT %d",
				$limit
			),
			ARRAY_A
		) ?: [];
	}

	/**
	 * Point an attachment row at its new private location and drop the public URL.
	 */
	public static function update_attachment_path( int $attachment_id, string $file_path ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->update(
			self::table( 'attachments' ),
			[ 'file_path' => $file_path, 'file_url' => '' ],
			[ 'id' => $attachment_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		) !== false;
	}

	public static function delete_attachment( int $attachment_id ): bool {
		global $wpdb;

		$attachment = self::get_attachment( $attachment_id );
		if ( $attachment ) {
			SellAI_Returns_Attachments::delete_file( (string) $attachment['file_path'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct query on a custom plugin table; trusted table name interpolated, all values prepared.
		return $wpdb->delete( self::table( 'attachments' ), [ 'id' => $attachment_id ], [ '%d' ] ) !== false;
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	private static function hash_token( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt() );
	}

	private static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'sellai_returns_' . $name;
	}

	/**
	 * Build shared WHERE clause, bound values, and ORDER/LIMIT parameters.
	 *
	 * @param  array<string, mixed> $args
	 * @return array{0: string, 1: list<mixed>, 2: string, 3: string, 4: int, 5: int}
	 */
	private static function build_query_parts( array $args ): array {
		global $wpdb;

		$args = wp_parse_args( $args, [
			'status'       => '',
			'request_type' => '',
			'legal_basis'  => '',
			'customer_id'  => 0,
			'order_id'     => 0,
			'search'       => '',
			'date_from'    => '',
			'date_to'      => '',
			'trashed'      => false,
			'per_page'     => 20,
			'page'         => 1,
			'orderby'      => 'created_at',
			'order'        => 'DESC',
		] );

		$where  = [ '1=1' ];
		$values = [];

		// Soft-delete (trash) scope: by default only non-trashed rows are returned.
		$where[] = ! empty( $args['trashed'] ) ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';

		if ( ! empty( $args['status'] ) ) {
			if ( is_array( $args['status'] ) ) {
				$ph      = implode( ',', array_fill( 0, count( $args['status'] ), '%s' ) );
				$where[] = "status IN ({$ph})";
				$values  = array_merge( $values, array_values( $args['status'] ) );
			} else {
				$where[]  = 'status = %s';
				$values[] = $args['status'];
			}
		}

		if ( ! empty( $args['request_type'] ) ) {
			$where[]  = 'request_type = %s';
			$values[] = $args['request_type'];
		}

		if ( ! empty( $args['legal_basis'] ) ) {
			$where[]  = 'legal_basis = %s';
			$values[] = $args['legal_basis'];
		}

		if ( ! empty( $args['customer_id'] ) ) {
			$where[]  = 'customer_id = %d';
			$values[] = (int) $args['customer_id'];
		}

		if ( ! empty( $args['order_id'] ) ) {
			$where[]  = 'order_id = %d';
			$values[] = (int) $args['order_id'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(customer_name LIKE %s OR customer_email LIKE %s OR subject LIKE %s)';
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
		}

		if ( ! empty( $args['date_from'] ) ) {
			$where[]  = 'created_at >= %s';
			$values[] = $args['date_from'] . ' 00:00:00';
		}

		if ( ! empty( $args['date_to'] ) ) {
			$where[]  = 'created_at <= %s';
			$values[] = $args['date_to'] . ' 23:59:59';
		}

		$allowed_orderby = [ 'id', 'order_id', 'customer_name', 'status', 'request_type', 'created_at', 'updated_at', 'deadline_at' ];
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = strtoupper( (string) $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$per_page        = max( 1, (int) $args['per_page'] );
		$offset          = max( 0, ( (int) $args['page'] - 1 ) ) * $per_page;

		return [ implode( ' AND ', $where ), $values, $orderby, $order, $per_page, $offset ];
	}
}
