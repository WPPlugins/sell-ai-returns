<?php
/**
 * Private storage and authenticated download of request attachments.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Attachments
 *
 * New uploads go to wp-content/uploads/sellai-returns/ (web access denied via
 * .htaccess) under random file names. Files are only ever served through
 * admin-post.php?action=sellai_returns_attachment, which checks that the viewer
 * is a shop manager or the logged-in customer who owns the request.
 */
class SellAI_Returns_Attachments {

	const ACTION = 'sellai_returns_attachment';
	const DIR    = 'sellai-returns';

	/** Upload whitelist passed to wp_handle_upload() — mirrors Form_Validator::ALLOWED_EXTENSIONS. */
	const MIMES = [
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
		'gif'      => 'image/gif',
		'pdf'      => 'application/pdf',
	];

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION,        [ __CLASS__, 'serve' ] );
		add_action( 'admin_post_nopriv_' . self::ACTION, [ __CLASS__, 'serve' ] );
	}

	/**
	 * Download URL for an attachment row. Use this instead of the stored file_url.
	 */
	public static function url( int $attachment_id ): string {
		return add_query_arg(
			[
				'action' => self::ACTION,
				'id'     => $attachment_id,
			],
			admin_url( 'admin-post.php' )
		);
	}

	// ── Upload ────────────────────────────────────────────────────────────────

	/**
	 * Move one uploaded file into the private directory under a random name.
	 * WordPress's own checks (is_uploaded_file, real MIME vs extension) still apply.
	 *
	 * @param  array<string, mixed> $file  Single $_FILES-style entry.
	 * @return array{file: string, type: string}|null
	 */
	public static function store_upload( array $file ): ?array {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! self::ensure_private_dir() ) {
			return null;
		}

		add_filter( 'upload_dir', [ __CLASS__, 'filter_upload_dir' ] );
		$result = wp_handle_upload( $file, [
			'test_form'                => false,
			'mimes'                    => self::MIMES,
			'unique_filename_callback' => [ __CLASS__, 'random_filename' ],
		] );
		remove_filter( 'upload_dir', [ __CLASS__, 'filter_upload_dir' ] );

		if ( empty( $result['file'] ) || ! empty( $result['error'] ) ) {
			return null;
		}

		return [
			'file' => (string) $result['file'],
			'type' => (string) ( $result['type'] ?? '' ),
		];
	}

	/**
	 * Point wp_handle_upload() at the private directory instead of uploads/YYYY/MM.
	 *
	 * @param  array<string, mixed> $uploads
	 * @return array<string, mixed>
	 */
	public static function filter_upload_dir( array $uploads ): array {
		$uploads['subdir'] = '/' . self::DIR;
		$uploads['path']   = $uploads['basedir'] . $uploads['subdir'];
		$uploads['url']    = $uploads['baseurl'] . $uploads['subdir'];
		return $uploads;
	}

	/**
	 * unique_filename_callback: unguessable stored name, original kept in the DB.
	 */
	public static function random_filename( string $dir, string $name, string $ext ): string {
		return wp_generate_password( 32, false ) . strtolower( $ext );
	}

	/**
	 * Absolute path of the private directory (not created).
	 */
	public static function private_dir(): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
	}

	/**
	 * Create the private directory with deny-all .htaccess and an empty index.php.
	 */
	private static function ensure_private_dir(): bool {
		$dir = self::private_dir();

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$files = [
			'.htaccess' => "# Sell.AI Returns — attachments are served only via admin-post.php.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		];

		foreach ( $files as $name => $contents ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny static file inside uploads, same approach as WooCommerce's protected upload dirs.
				file_put_contents( $path, $contents );
			}
		}

		return file_exists( $dir . '/.htaccess' );
	}

	// ── Download ──────────────────────────────────────────────────────────────

	/**
	 * admin_post handler: stream an attachment to an authorised viewer.
	 *
	 * Read-only GET, so no nonce — access is decided by the logged-in user.
	 */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only download; authorisation checked below.
		$id = absint( $_GET['id'] ?? 0 );

		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ), '', [ 'response' => 403 ] );
		}

		$attachment = $id > 0 ? SellAI_Returns_Repository::get_attachment( $id ) : null;
		$request_id = $attachment ? (int) $attachment['request_id'] : 0;

		$allowed = $attachment && (
			current_user_can( 'manage_woocommerce' )
			|| SellAI_Returns_Repository::get_for_customer( $request_id, get_current_user_id() ) !== null
		);

		$path = $allowed ? self::resolve_path( (string) $attachment['file_path'] ) : '';

		if ( $path === '' ) {
			wp_die( esc_html__( 'Nie znaleziono pliku.', 'sell-ai-returns' ), '', [ 'response' => 404 ] );
		}

		// Type from the (whitelisted) extension, never from the stored/client value.
		$mime     = (string) ( wp_check_filetype( $path, self::MIMES )['type'] ?: 'application/octet-stream' );
		$inline   = str_starts_with( $mime, 'image/' );
		$filename = sanitize_file_name( (string) $attachment['file_name'] ) ?: basename( $path );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( sprintf(
			'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
			$inline ? 'inline' : 'attachment',
			remove_accents( $filename ),
			rawurlencode( $filename )
		) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a private file to an authorised user.
		readfile( $path );
		exit;
	}

	// ── Deletion ──────────────────────────────────────────────────────────────

	/**
	 * Delete a stored attachment file (private dir or legacy uploads/YYYY/MM path).
	 */
	public static function delete_file( string $stored_path ): void {
		$path = self::resolve_path( $stored_path );
		if ( $path !== '' ) {
			wp_delete_file( $path );
		}
	}

	// ── Migration ─────────────────────────────────────────────────────────────

	/**
	 * Move attachments uploaded by older versions (public uploads/YYYY/MM with the
	 * original file name) into the private directory, in batches. Runs on upgrade
	 * and from the daily cleanup event until nothing is left.
	 */
	public static function migrate_legacy( int $batch = 100 ): void {
		$rows = SellAI_Returns_Repository::get_legacy_attachments( $batch );
		if ( ! $rows || ! self::ensure_private_dir() ) {
			return;
		}

		foreach ( $rows as $row ) {
			$old = self::resolve_path( (string) $row['file_path'] );

			if ( $old === '' ) {
				// File already gone: just drop the dead public URL.
				SellAI_Returns_Repository::update_attachment_path( (int) $row['id'], (string) $row['file_path'] );
				continue;
			}

			if ( str_starts_with( $old, self::private_dir() . DIRECTORY_SEPARATOR ) ) {
				SellAI_Returns_Repository::update_attachment_path( (int) $row['id'], $old );
				continue;
			}

			$ext = strtolower( (string) pathinfo( $old, PATHINFO_EXTENSION ) );
			$new = self::private_dir() . '/' . self::random_filename( '', '', $ext !== '' ? '.' . $ext : '' );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving a file within uploads.
			if ( @rename( $old, $new ) ) {
				SellAI_Returns_Repository::update_attachment_path( (int) $row['id'], $new );
			}
		}
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Resolve a stored path to a real file inside the uploads base directory.
	 * Covers both the private directory and attachments stored by older versions
	 * in uploads/YYYY/MM. Returns '' for anything else (traversal, missing file).
	 */
	private static function resolve_path( string $stored_path ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = realpath( (string) $uploads['basedir'] );
		$path    = $stored_path !== '' ? realpath( $stored_path ) : false;

		if ( ! $base || ! $path || ! is_file( $path ) ) {
			return '';
		}

		return str_starts_with( $path, rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR ) ? $path : '';
	}
}
