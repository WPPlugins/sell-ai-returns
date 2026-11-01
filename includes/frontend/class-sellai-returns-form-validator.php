<?php
/**
 * Form input validation and sanitisation.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Form_Validator
 *
 * Stateless helper — all methods are static.
 */
class SellAI_Returns_Form_Validator {

	const MAX_ATTACHMENTS    = 3;
	const MAX_FILE_SIZE      = 5 * 1024 * 1024; // 5 MB
	const MAX_DESCRIPTION    = 10000;
	const MIN_DESCRIPTION    = 10;
	const MAX_NAME           = 200;
	const MAX_NOTES          = 2000;
	const ALLOWED_EXTENSIONS = [ 'jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf' ];

	/** Valid per-product reason slugs from the wizard step 2. */
	const VALID_REASONS = [
		'defect',
		'damage',
		'wrong_item',
		'missing_item',
		'not_as_described',
		'mind_change',
		'other',
	];

	// ── Step 1: send code ────────────────────────────────────────────────────

	/**
	 * Validate the email field for the send-code step.
	 *
	 * @return string  Error message, or empty string on success.
	 */
	public static function validate_email( string $email ): string {
		if ( empty( $email ) ) {
			return __( 'Podaj adres e-mail.', 'sell-ai-returns' );
		}

		if ( ! is_email( $email ) ) {
			return __( 'Podaj prawidłowy adres e-mail.', 'sell-ai-returns' );
		}

		return '';
	}

	// ── Step 1: verify code ──────────────────────────────────────────────────

	/**
	 * Validate the OTP code format (6 digits).
	 *
	 * @return string  Error message, or empty string.
	 */
	public static function validate_code_format( string $code ): string {
		if ( ! preg_match( '/^\d{6}$/', $code ) ) {
			return __( 'Kod weryfikacyjny musi składać się z 6 cyfr.', 'sell-ai-returns' );
		}

		return '';
	}

	// ── Final submit ─────────────────────────────────────────────────────────

	/**
	 * Sanitise raw $_POST values for the final submission.
	 *
	 * @param  array<string, mixed> $post  Raw $_POST.
	 * @return array<string, mixed>        Clean data ready for validation.
	 */
	public static function sanitize_submission( array $post ): array {
		return [
			'session_token' => sanitize_text_field( wp_unslash( $post['session_token'] ?? '' ) ),
			'order_id'      => (int) ( $post['order_id'] ?? 0 ),
			// wp_unslash() before decode: WordPress magic-quotes slash the JSON string.
			'products_json' => sanitize_textarea_field( wp_unslash( $post['products_json'] ?? '' ) ),
			'description'   => sanitize_textarea_field( wp_unslash( $post['description'] ?? '' ) ),
		];
	}

	/**
	 * Validate sanitised submission data.
	 *
	 * @param  array<string, mixed>       $data     Output of sanitize_submission().
	 * @return array<string, string>                field => first error message (empty = valid).
	 */
	public static function validate_submission( array $data ): array {
		$errors = [];

		// order_id (membership in the verified session is checked by load_session_order()).
		if ( $data['order_id'] <= 0 ) {
			$errors['order_id'] = __( 'Wybierz zamówienie.', 'sell-ai-returns' );
		}

		// products_json — each selected product must carry a valid reason. Item IDs and
		// quantities are checked against the order in SellAI_Returns_Form::build_products().
		if ( empty( $data['products_json'] ) ) {
			$errors['products_json'] = __( 'Wybierz co najmniej jeden produkt.', 'sell-ai-returns' );
		} else {
			$products = json_decode( $data['products_json'], true );
			if ( ! is_array( $products ) || empty( $products ) ) {
				$errors['products_json'] = __( 'Wybierz co najmniej jeden produkt.', 'sell-ai-returns' );
			} else {
				foreach ( $products as $product ) {
					$reason = is_array( $product ) ? (string) ( $product['reason'] ?? '' ) : '';
					if ( ! in_array( $reason, self::VALID_REASONS, true ) ) {
						$errors['products_json'] = __( 'Wybierz powód zwrotu dla każdego produktu.', 'sell-ai-returns' );
						break;
					}
				}
			}
		}

		// description
		$desc_len = mb_strlen( trim( $data['description'] ) );
		if ( $desc_len < self::MIN_DESCRIPTION ) {
			$errors['description'] = __( 'Opisz problem (min. 10 znaków).', 'sell-ai-returns' );
		} elseif ( $desc_len > self::MAX_DESCRIPTION ) {
			$errors['description'] = sprintf(
				/* translators: %d: maks. liczba znaków */
				__( 'Opis jest zbyt długi (maks. %d znaków).', 'sell-ai-returns' ),
				self::MAX_DESCRIPTION
			);
		}

		return $errors;
	}

	// ── Withdrawal statement ─────────────────────────────────────────────────

	/**
	 * Sanitise raw $_POST values for the withdrawal statement.
	 *
	 * @param  array<string, mixed> $post  Raw $_POST.
	 * @return array<string, mixed>
	 */
	/**
	 * Plain text for the stored statement: tags and control characters removed,
	 * but otherwise exactly what the customer typed and saw in the preview
	 * (sanitize_text_field() would turn "<" into "&lt;" and drop "%xx").
	 * Always escaped on output.
	 */
	public static function plain_text( string $value, bool $multiline ): string {
		$value = wp_strip_all_tags( $value );
		$value = $multiline
			? (string) preg_replace( '/[^\P{C}\n]+/u', '', str_replace( [ "\r\n", "\r" ], "\n", $value ) )
			: (string) preg_replace( '/\p{C}+/u', ' ', $value );
		return trim( $value );
	}

	public static function sanitize_withdrawal( array $post ): array {
		return [
			'session_token' => sanitize_text_field( wp_unslash( $post['session_token'] ?? '' ) ),
			'order_id'      => (int) ( $post['order_id'] ?? 0 ),
			'items_json'    => sanitize_textarea_field( wp_unslash( $post['items_json'] ?? '' ) ),
			'name'          => self::plain_text( (string) wp_unslash( $post['name'] ?? '' ), false ),
			'email'         => sanitize_email( wp_unslash( $post['email'] ?? '' ) ),
			'notes'         => self::plain_text( (string) wp_unslash( $post['notes'] ?? '' ), true ),
		];
	}

	/**
	 * Validate the statement fields. Items are checked against the order in
	 * validate_withdrawal_items().
	 *
	 * @param  array<string, mixed> $data  Output of sanitize_withdrawal().
	 * @return array<string, string>       field => first error message (empty = valid).
	 */
	public static function validate_withdrawal( array $data ): array {
		$errors = [];

		$items = json_decode( $data['items_json'], true );
		if ( ! is_array( $items ) || empty( $items ) ) {
			$errors['items_json'] = __( 'Wybierz co najmniej jeden produkt.', 'sell-ai-returns' );
		}

		if ( $data['name'] === '' ) {
			$errors['name'] = __( 'Podaj imię i nazwisko.', 'sell-ai-returns' );
		} elseif ( mb_strlen( $data['name'] ) > self::MAX_NAME ) {
			$errors['name'] = sprintf(
				/* translators: %d: maks. liczba znaków */
				__( 'Imię i nazwisko jest zbyt długie (maks. %d znaków).', 'sell-ai-returns' ),
				self::MAX_NAME
			);
		}

		$email_err = self::validate_email( $data['email'] );
		if ( $email_err ) {
			$errors['email'] = $email_err;
		}

		if ( mb_strlen( $data['notes'] ) > self::MAX_NOTES ) {
			$errors['notes'] = sprintf(
				/* translators: %d: maks. liczba znaków */
				__( 'Uwagi są zbyt długie (maks. %d znaków).', 'sell-ai-returns' ),
				self::MAX_NOTES
			);
		}

		return $errors;
	}

	/**
	 * Check the items chosen on the statement against what the order still allows.
	 *
	 * @param  array<int, mixed> $selected      Decoded items_json: [ { item_id, qty }, … ].
	 * @param  array<int, int>   $withdrawable  SellAI_Returns_Withdrawal::withdrawable_items().
	 * @return array<int, int>|null             item_id => quantity, or null if any entry is invalid.
	 */
	public static function validate_withdrawal_items( array $selected, array $withdrawable ): ?array {
		$items = [];

		foreach ( $selected as $entry ) {
			$item_id = is_array( $entry ) ? ( $entry['item_id'] ?? null ) : null;
			$qty     = is_array( $entry ) ? ( $entry['qty'] ?? null ) : null;

			if ( ! is_int( $item_id ) || ! is_int( $qty ) || isset( $items[ $item_id ] )
				|| $qty < 1 || $qty > ( $withdrawable[ $item_id ] ?? 0 ) ) {
				return null;
			}

			$items[ $item_id ] = $qty;
		}

		return $items !== [] ? $items : null;
	}

	// ── Order identification ─────────────────────────────────────────────────

	/** Case-insensitive, timing-safe email comparison; an empty address never matches. */
	public static function emails_match( string $expected, string $given ): bool {
		return $expected !== '' && hash_equals( strtolower( $expected ), strtolower( $given ) );
	}

	/** Timing-safe WooCommerce order key comparison; an empty key never matches. */
	public static function order_key_matches( string $expected, string $given ): bool {
		return $expected !== '' && hash_equals( $expected, $given );
	}

	/** WooCommerce order keys ("wc_order_…") only contain letters, digits and underscores. */
	public static function sanitize_order_key( string $key ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_]/', '', $key );
	}

	// ── File validation ───────────────────────────────────────────────────────

	/**
	 * Validate the attachments entry from $_FILES.
	 *
	 * @param  array<string, mixed> $files  $_FILES['attachments']
	 * @return string[]                     Error messages (empty = valid).
	 */
	public static function validate_files( array $files ): array {
		if ( empty( $files['name'][0] ) ) {
			return [];
		}

		$count  = count( $files['name'] );
		$errors = [];

		if ( $count > self::MAX_ATTACHMENTS ) {
			return [ sprintf(
				/* translators: %d: maks. liczba załączników */
				__( 'Możesz przesłać maksymalnie %d pliki/plików.', 'sell-ai-returns' ),
				self::MAX_ATTACHMENTS
			) ];
		}

		for ( $i = 0; $i < $count; $i++ ) {
			$err_code = (int) $files['error'][ $i ];

			if ( $err_code === UPLOAD_ERR_NO_FILE ) {
				continue;
			}

			if ( $err_code !== UPLOAD_ERR_OK ) {
				$errors[] = sprintf(
					/* translators: 1: nazwa pliku, 2: kod błędu */
					__( 'Nie udało się przesłać pliku „%1$s" (błąd przesyłania %2$d).', 'sell-ai-returns' ),
					sanitize_file_name( $files['name'][ $i ] ),
					$err_code
				);
				continue;
			}

			if ( (int) $files['size'][ $i ] > self::MAX_FILE_SIZE ) {
				$errors[] = sprintf(
					/* translators: %s: nazwa pliku */
					__( 'Plik „%s" jest za duży. Maks. rozmiar to 5 MB.', 'sell-ai-returns' ),
					sanitize_file_name( $files['name'][ $i ] )
				);
			}

			$ext = strtolower( (string) pathinfo( $files['name'][ $i ], PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, self::ALLOWED_EXTENSIONS, true ) ) {
				$errors[] = sprintf(
					/* translators: %s: nazwa pliku */
					__( 'Niedozwolony typ pliku „%s". Dozwolone: jpg, png, webp, gif, pdf.', 'sell-ai-returns' ),
					sanitize_file_name( $files['name'][ $i ] )
				);
			}
		}

		return $errors;
	}
}
