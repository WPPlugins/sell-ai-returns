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
	 * @param  array<int, int>|null       $valid_order_ids  Order IDs verified for this session (null = skip check).
	 * @return array<string, string>                field => first error message (empty = valid).
	 */
	public static function validate_submission( array $data, ?array $valid_order_ids = null ): array {
		$errors = [];

		// order_id
		if ( $data['order_id'] <= 0 ) {
			$errors['order_id'] = __( 'Wybierz zamówienie.', 'sell-ai-returns' );
		} elseif ( $valid_order_ids !== null && ! in_array( $data['order_id'], $valid_order_ids, true ) ) {
			$errors['order_id'] = __( 'Nieprawidłowe zamówienie dla tej sesji weryfikacji.', 'sell-ai-returns' );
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
