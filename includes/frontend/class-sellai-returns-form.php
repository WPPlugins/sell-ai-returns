<?php
/**
 * Customer-facing multi-step returns/complaint wizard.
 *
 * Shortcode: [sellai_returns_form]
 *
 * Flow:
 *  Step 1 — Email → send OTP → enter code → pick order
 *  Step 2 — Select products + per-product reason (legal basis is derived)
 *  Step 3 — Description + photo upload
 *  Step 4 — Summary + submit
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Form
 */
class SellAI_Returns_Form {

	const NONCE_ACTION = 'sellai_returns_wizard';
	const NONCE_FIELD  = 'sellai_returns_nonce';

	const AJAX_SEND_CODE   = 'sellai_returns_send_code';
	const AJAX_VERIFY_CODE = 'sellai_returns_verify_code';
	const AJAX_SUBMIT      = 'sellai_returns_submit';
	const AJAX_WC_SESSION  = 'sellai_returns_wc_session';

	// Max WC orders fetched per email (last 2 years).
	const MAX_ORDERS = 20;

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		add_shortcode( 'sellai_returns_form', [ __CLASS__, 'render_shortcode' ] );

		foreach ( [ self::AJAX_SEND_CODE, self::AJAX_VERIFY_CODE, self::AJAX_SUBMIT ] as $action ) {
			add_action( 'wp_ajax_' . $action,        [ __CLASS__, 'dispatch_ajax' ] );
			add_action( 'wp_ajax_nopriv_' . $action, [ __CLASS__, 'dispatch_ajax' ] );
		}

		// WC session init — only for logged-in users (no nopriv needed).
		add_action( 'wp_ajax_' . self::AJAX_WC_SESSION, [ __CLASS__, 'dispatch_ajax' ] );
	}

	// ── Shortcode ─────────────────────────────────────────────────────────────

	/**
	 * @param array<string,string>|string $atts
	 */
	public static function render_shortcode( $atts ): string {
		self::enqueue_assets();

		ob_start();
		self::render_wizard_html();
		return (string) ob_get_clean();
	}

	// ── Assets ────────────────────────────────────────────────────────────────

	private static function enqueue_assets(): void {
		wp_enqueue_style(
			'sellai-returns-form',
			SELLAI_RETURNS_PLUGIN_URL . 'assets/css/frontend-form.css',
			[],
			SELLAI_RETURNS_VERSION
		);

		// Inject custom accent color if set.
		$color_css = SellAI_Returns_Settings::form_color_css();
		if ( $color_css ) {
			wp_add_inline_style( 'sellai-returns-form', $color_css );
		}

		wp_enqueue_script(
			'sellai-returns-form',
			SELLAI_RETURNS_PLUGIN_URL . 'assets/js/frontend-form.js',
			[],
			SELLAI_RETURNS_VERSION,
			true
		);

		wp_localize_script( 'sellai-returns-form', 'SellAiReturnsWizard', [
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( self::NONCE_ACTION ),
			'isLoggedIn' => is_user_logged_in() ? 'yes' : 'no',
			'actions' => [
				'sendCode'   => self::AJAX_SEND_CODE,
				'verifyCode' => self::AJAX_VERIFY_CODE,
				'submit'     => self::AJAX_SUBMIT,
				'wcSession'  => self::AJAX_WC_SESSION,
			],
			'i18n' => [
				'sending'        => __( 'Wysyłanie…', 'sell-ai-returns' ),
				'verifying'      => __( 'Weryfikowanie…', 'sell-ai-returns' ),
				'submitting'     => __( 'Wysyłanie zgłoszenia…', 'sell-ai-returns' ),
				'errorGeneric'   => __( 'Coś poszło nie tak. Spróbuj ponownie.', 'sell-ai-returns' ),
				'noProducts'     => __( 'Wybierz co najmniej jeden produkt.', 'sell-ai-returns' ),
				'noReason'       => __( 'Wybierz powód zwrotu dla każdego zaznaczonego produktu.', 'sell-ai-returns' ),
				'noDescription'  => __( 'Napisz opis zgłoszenia.', 'sell-ai-returns' ),
				'loadingOrder'   => __( 'Wczytywanie zamówienia…', 'sell-ai-returns' ),
				'daysAgo'        => __( 'dni temu', 'sell-ai-returns' ),
				/* translators: %d: number of days since the order was placed */
				'eligibleAlert'  => __( 'Twoje zamówienie ma %d dni — możesz skorzystać z prawa odstąpienia od umowy bez podawania przyczyny (14-dniowy termin).',  'sell-ai-returns' ),
				'qty'            => __( 'Ilość:', 'sell-ai-returns' ),
				/* translators: 1: current step number, 2: total number of steps, 3: step name */
				'stepLabel'      => __( 'Krok %1$d z %2$d: %3$s', 'sell-ai-returns' ),
				'stepNames'      => [
					__( 'Weryfikacja', 'sell-ai-returns' ),
					__( 'Produkty i powód', 'sell-ai-returns' ),
					__( 'Opis i zdjęcia', 'sell-ai-returns' ),
					__( 'Podsumowanie', 'sell-ai-returns' ),
				],
				// Derived legal-basis labels (keyed by Request::BASIS_* slugs) for the summary.
				'basisLabels' => [
					'withdrawal'       => __( 'Odstąpienie od umowy (14 dni)', 'sell-ai-returns' ),
					'warranty'         => __( 'Reklamacja jakościowa (rękojmia)', 'sell-ai-returns' ),
					'transport_damage' => __( 'Uszkodzenie w transporcie', 'sell-ai-returns' ),
					'other'            => __( 'Inne', 'sell-ai-returns' ),
					'mixed'            => __( 'Różne podstawy prawne', 'sell-ai-returns' ),
				],
				'basisSummaryLabel'    => __( 'Podstawa prawna', 'sell-ai-returns' ),
				'withdrawalBlocked'    => __( 'niedostępne — produkt wyłączony (art. 38)', 'sell-ai-returns' ),
				'reasonLabel'          => __( 'Powód dla tego produktu:', 'sell-ai-returns' ),
				'reasonSelect'         => __( 'Wybierz powód…', 'sell-ai-returns' ),
				'reasonDefect'         => __( 'Wada / uszkodzenie towaru', 'sell-ai-returns' ),
				'reasonDamage'         => __( 'Uszkodzenie w transporcie', 'sell-ai-returns' ),
				'reasonWrongItem'      => __( 'Pomyłka — zły towar', 'sell-ai-returns' ),
				'reasonMissingItem'    => __( 'Brakujące elementy / akcesoria', 'sell-ai-returns' ),
				'reasonNotAsDescribed' => __( 'Niezgodność z opisem', 'sell-ai-returns' ),
				'reasonMindChange'     => __( 'Zmiana decyzji (odstąpienie)', 'sell-ai-returns' ),
				'reasonOther'          => __( 'Inne', 'sell-ai-returns' ),

				'withdrawalBlockedVirtual'      => __( 'To zamówienie zawiera produkty cyfrowe lub wirtualne — prawo odstąpienia od umowy nie przysługuje (art. 38 pkt 13 ustawy o prawach konsumenta).', 'sell-ai-returns' ),
				'withdrawalBlockedPersonalized' => __( 'To zamówienie zawiera produkty wytworzone na indywidualne zamówienie lub spersonalizowane — prawo odstąpienia od umowy nie przysługuje (art. 38 pkt 3 ustawy o prawach konsumenta).', 'sell-ai-returns' ),
				'codeResent'                    => __( 'Kod wysłany ponownie.', 'sell-ai-returns' ),
				'withdrawalAvailable'           => __( 'Dostępne odstąpienie (14 dni)', 'sell-ai-returns' ),
				'order'                         => __( 'Zamówienie', 'sell-ai-returns' ),
				/* translators: abbreviation of "pieces", shown after a quantity */
				'pcs'                           => __( 'szt.', 'sell-ai-returns' ),
				'removeFile'                    => __( 'Usuń plik', 'sell-ai-returns' ),
				'summaryEmail'                  => __( 'E-mail', 'sell-ai-returns' ),
				'summaryProducts'               => __( 'Produkty', 'sell-ai-returns' ),
				'summaryDescription'            => __( 'Opis', 'sell-ai-returns' ),
				'summaryPhotos'                 => __( 'Zdjęcia', 'sell-ai-returns' ),
				/* translators: %d: number of attached files */
				'filesCount'                    => __( '%d plik(i)', 'sell-ai-returns' ),
			],
			'currencySymbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'currencyPos'      => get_option( 'woocommerce_currency_pos', 'right' ),
			'priceDecimals'    => (int) get_option( 'woocommerce_price_num_decimals', 2 ),
			'decimalSep'       => get_option( 'woocommerce_price_decimal_sep', ',' ),
			'thousandSep'      => get_option( 'woocommerce_price_thousand_sep', ' ' ),
		] );
	}

	// ── AJAX dispatcher ───────────────────────────────────────────────────────

	public static function dispatch_ajax(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing; each handler verifies the nonce via verify_nonce().
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );

		match ( $action ) {
			self::AJAX_SEND_CODE   => self::handle_send_code(),
			self::AJAX_VERIFY_CODE => self::handle_verify_code(),
			self::AJAX_SUBMIT      => self::handle_submit(),
			self::AJAX_WC_SESSION  => self::handle_wc_session(),
			default                => wp_send_json_error( [ 'message' => __( 'Nieznana akcja.', 'sell-ai-returns' ) ], 400 ),
		};
	}

	// ── Handler: send OTP code ────────────────────────────────────────────────

	private static function handle_send_code(): void {
		self::verify_nonce();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );

		$err = SellAI_Returns_Form_Validator::validate_email( $email );
		if ( $err ) {
			wp_send_json_error( [ 'message' => $err, 'field' => 'email' ], 422 );
		}

		// Rate limit: max 20 code requests per hour per IP, max 5 codes per hour per email.
		if ( self::ip_rate_limited() || SellAI_Returns_Repository::count_tokens_last_hour( $email ) >= 5 ) {
			wp_send_json_error(
				[ 'message' => __( 'Zbyt wiele prób. Odczekaj godzinę i spróbuj ponownie.', 'sell-ai-returns' ) ],
				429
			);
		}

		$token = SellAI_Returns_Repository::create_verification_token( $email );
		SellAI_Returns_Mailer::send_verification_code( $email, $token );

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: %s: email */
				__( 'Kod wysłany na %s. Sprawdź skrzynkę (ważny 15 minut).', 'sell-ai-returns' ),
				$email
			),
		] );
	}

	// ── Handler: verify OTP + return orders ───────────────────────────────────

	private static function handle_verify_code(): void {
		self::verify_nonce();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$code  = preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );

		$email_err = SellAI_Returns_Form_Validator::validate_email( $email );
		if ( $email_err ) {
			wp_send_json_error( [ 'message' => $email_err, 'field' => 'email' ], 422 );
		}

		$code_err = SellAI_Returns_Form_Validator::validate_code_format( $code );
		if ( $code_err ) {
			wp_send_json_error( [ 'message' => $code_err, 'field' => 'code' ], 422 );
		}

		if ( ! SellAI_Returns_Repository::verify_token( $email, $code ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Nieprawidłowy lub wygasły kod. Sprawdź kod lub wyślij nowy.', 'sell-ai-returns' ), 'field' => 'code' ],
				422
			);
		}

		$orders = self::get_orders_for_email( $email );

		if ( empty( $orders ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Nie znaleziono zamówień powiązanych z tym adresem e-mail.', 'sell-ai-returns' ) ],
				404
			);
		}

		// Store verified session (30 min).
		$session_token = wp_generate_password( 40, false );
		set_transient(
			'sellai_returns_session_' . $session_token,
			[
				'email'     => $email,
				'order_ids' => array_column( $orders, 'id' ),
			],
			1800
		);

		wp_send_json_success( [
			'sessionToken' => $session_token,
			'orders'       => $orders,
		] );
	}

	// ── Handler: WC session (logged-in, order_id from URL) ───────────────────

	private static function handle_wc_session(): void {
		self::verify_nonce();

		if ( ! is_user_logged_in() ) {
			wp_send_json_error(
				[ 'message' => __( 'Musisz być zalogowany.', 'sell-ai-returns' ) ],
				403
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification
		$order_id = absint( $_POST['order_id'] ?? 0 );
		if ( ! $order_id ) {
			wp_send_json_error(
				[ 'message' => __( 'Brak identyfikatora zamówienia.', 'sell-ai-returns' ) ],
				422
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error(
				[ 'message' => __( 'Zamówienie nie zostało znalezione.', 'sell-ai-returns' ) ],
				404
			);
		}

		// Verify the order belongs to the current user.
		if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
			wp_send_json_error(
				[ 'message' => __( 'To zamówienie nie należy do Twojego konta.', 'sell-ai-returns' ) ],
				403
			);
		}

		// Only orders placed from this account. Billing emails are never verified by
		// WooCommerce, so they must not be used to pull in other customers' orders;
		// guest orders go through the email-code flow instead.
		$customer_id = get_current_user_id();
		$email       = $order->get_billing_email();
		$orders      = self::get_orders_for_customer( $customer_id );

		$session_token = wp_generate_password( 40, false );
		set_transient(
			'sellai_returns_session_' . $session_token,
			[
				'email'       => $email,
				'customer_id' => $customer_id,
				'order_ids'   => array_column( $orders, 'id' ),
			],
			1800
		);

		wp_send_json_success( [
			'sessionToken' => $session_token,
			'email'        => $email,
			'orders'       => $orders,
		] );
	}

	// ── Handler: final submit ─────────────────────────────────────────────────

	private static function handle_submit(): void {
		self::verify_nonce();

		// phpcs:disable WordPress.Security.NonceVerification
		$data = SellAI_Returns_Form_Validator::sanitize_submission( $_POST );
		// phpcs:enable

		// Verify session.
		$session = get_transient( 'sellai_returns_session_' . $data['session_token'] );
		if ( ! $session || empty( $session['email'] ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Sesja wygasła. Zacznij od nowa i zweryfikuj adres e-mail.', 'sell-ai-returns' ) ],
				403
			);
		}

		$verified_email  = (string) $session['email'];
		$valid_order_ids = array_map( 'intval', (array) $session['order_ids'] );

		// Validate fields.
		$errors = SellAI_Returns_Form_Validator::validate_submission( $data, $valid_order_ids );
		if ( ! empty( $errors ) ) {
			wp_send_json_error( [ 'message' => reset( $errors ), 'errors' => $errors ], 422 );
		}

		// Load the selected order (already checked against the session's order IDs).
		$order = wc_get_order( $data['order_id'] );
		if ( ! $order ) {
			wp_send_json_error( [ 'message' => __( 'Zamówienie nie zostało znalezione.', 'sell-ai-returns' ) ], 422 );
		}

		// Verify ownership: account sessions by customer ID, email-code sessions by billing email.
		$session_customer_id = (int) ( $session['customer_id'] ?? 0 );
		if ( $session_customer_id > 0 ) {
			if ( $session_customer_id !== get_current_user_id() || (int) $order->get_customer_id() !== $session_customer_id ) {
				wp_send_json_error( [ 'message' => __( 'To zamówienie nie należy do Twojego konta.', 'sell-ai-returns' ) ], 403 );
			}
		} elseif ( strtolower( $order->get_billing_email() ) !== strtolower( $verified_email ) ) {
			wp_send_json_error( [ 'message' => __( 'To zamówienie nie należy do podanego adresu e-mail.', 'sell-ai-returns' ) ], 422 );
		}

		// Rebuild the product list from the order — the client only chooses
		// item_id, quantity and reason (reasons checked in validate_submission()).
		$products = self::build_products( $order, (array) json_decode( $data['products_json'], true ) );
		if ( empty( $products ) ) {
			wp_send_json_error( [ 'message' => __( 'Wybrano produkt spoza tego zamówienia.', 'sell-ai-returns' ) ], 422 );
		}

		$reasons = array_column( $products, 'reason' );

		// Block withdrawal (art. 38 UPC) when a "mind_change" (odstąpienie) reason is
		// used on an order that contains products exempt from the right of withdrawal.
		if ( in_array( 'mind_change', $reasons, true ) && self::get_withdrawal_block_reason( $order ) !== '' ) {
			wp_send_json_error( [
				'message' => __( 'Prawo odstąpienia od umowy nie przysługuje dla tego zamówienia — zawiera produkty wyłączone na podstawie art. 38 ustawy o prawach konsumenta. Wybierz inny powód (np. reklamację jakościową).', 'sell-ai-returns' ),
			], 422 );
		}

		// Validate attachments.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above via verify_nonce(); $_FILES sanitized in validate_files().
		$raw_files = $_FILES['attachments'] ?? [];
		if ( ! empty( $raw_files['name'][0] ) ) {
			$file_errors = SellAI_Returns_Form_Validator::validate_files( $raw_files );
			if ( ! empty( $file_errors ) ) {
				wp_send_json_error( [ 'message' => reset( $file_errors ) ], 422 );
			}
		}

		// Derive request_type + legal_basis from per-product reasons (mixed → BASIS_MIXED).
		$fields = SellAI_Returns_Request::reasons_to_fields( $reasons );

		// Resolve customer identity.
		$customer_id    = 0;
		$customer_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$customer_email = $order->get_billing_email();

		if ( is_user_logged_in() ) {
			$user        = wp_get_current_user();
			$customer_id = (int) $user->ID;
		}

		// Legal deadline: 14 days from submission.
		$deadline_at = ( new DateTimeImmutable( '+14 days', new DateTimeZone( 'UTC' ) ) )
			->format( 'Y-m-d H:i:s' );

		do_action( 'sellai_returns_before_request_created', $data );

		$request_id = SellAI_Returns_Repository::insert( [
			'order_id'        => $data['order_id'],
			'customer_id'     => $customer_id,
			'request_type'    => $fields['request_type'],
			'legal_basis'     => $fields['legal_basis'],
			'customer_name'   => $customer_name,
			'customer_email'  => $customer_email,
			'description'     => $data['description'],
			'products_json'   => wp_json_encode( $products, JSON_UNESCAPED_UNICODE ),
			'deadline_at'     => $deadline_at,
		] );

		if ( ! $request_id ) {
			wp_send_json_error( [ 'message' => __( 'Nie udało się zapisać zgłoszenia. Spróbuj ponownie.', 'sell-ai-returns' ) ], 500 );
		}

		// Process attachments.
		if ( ! empty( $raw_files['name'][0] ) ) {
			self::process_attachments( $request_id, $raw_files );
		}

		SellAI_Returns_Repository::log_status_change(
			$request_id,
			'',
			SellAI_Returns_Request::STATUS_PENDING,
			0,
			__( 'Zgłoszenie złożone przez formularz', 'sell-ai-returns' )
		);

		$request = SellAI_Returns_Repository::get( $request_id );
		if ( $request ) {
			SellAI_Returns_Mailer::send_customer_confirmation( $request );
			SellAI_Returns_Mailer::send_merchant_notification( $request );
			do_action( 'sellai_returns_after_request_created', $request_id, $request );
		}

		// Invalidate session after successful submit.
		delete_transient( 'sellai_returns_session_' . $data['session_token'] );

		wp_send_json_success( [
			'message'    => __( 'Zgłoszenie zostało wysłane. Za chwilę otrzymasz e-mail z potwierdzeniem.', 'sell-ai-returns' ),
			'request_id' => $request_id,
		] );
	}

	// ── WooCommerce helpers ───────────────────────────────────────────────────

	/**
	 * Build the stored products list from the order's own line items.
	 *
	 * From the client only item_id, qty_selected and reason are used; everything
	 * else is read from the order. Returns [] if any item_id is not a line item
	 * of this order (or is repeated).
	 *
	 * @param  array<int, mixed> $selected  Decoded products_json from the wizard.
	 * @return array<int, array<string, mixed>>
	 */
	private static function build_products( \WC_Order $order, array $selected ): array {
		$line_items = $order->get_items();
		$products   = [];

		foreach ( $selected as $entry ) {
			$item_id = is_array( $entry ) ? absint( $entry['item_id'] ?? 0 ) : 0;

			if ( ! isset( $line_items[ $item_id ] ) || isset( $products[ $item_id ] ) ) {
				return [];
			}

			$line = self::format_order_item( $order, $line_items[ $item_id ], $item_id );
			$qty  = (int) ( $entry['qty_selected'] ?? $line['qty'] );

			// Same keys (and order) the wizard has always stored — read by the admin
			// view, My Account and the Pro add-on via Request::get_products().
			$products[ $item_id ] = [
				'item_id'      => $line['item_id'],
				'product_id'   => $line['product_id'],
				'variation_id' => $line['variation_id'],
				'name'         => $line['name'],
				'sku'          => $line['sku'],
				'image'        => $line['image'],
				'reason'       => (string) ( $entry['reason'] ?? '' ),
				'qty_ordered'  => $line['qty'],
				'qty_selected' => max( 1, min( $qty, $line['qty'] ) ),
				'price'        => $line['price'],
			];
		}

		return array_values( $products );
	}

	/**
	 * Returns the reason withdrawal is blocked for an order, or '' if allowed.
	 * Possible return values: 'virtual', 'personalized', ''
	 */
	private static function get_withdrawal_block_reason( \WC_Order $order ): string {
		$s              = (array) get_option( SellAI_Returns_Settings::OPTION_KEY, [] );
		$detect_virtual = ( $s['withdrawal_detect_virtual'] ?? '1' ) === '1';
		$exempt_cats    = array_map( 'intval', (array) ( $s['withdrawal_exempt_categories'] ?? [] ) );
		$exempt_tags    = array_map( 'intval', (array) ( $s['withdrawal_exempt_tags'] ?? [] ) );

		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}

			if ( $detect_virtual && ( $product->is_virtual() || $product->is_downloadable() ) ) {
				return 'virtual';
			}

			if ( ! empty( $exempt_cats ) ) {
				$cat_ids = wp_get_post_terms( $product->get_id(), 'product_cat', [ 'fields' => 'ids' ] );
				if ( is_array( $cat_ids ) && array_intersect( $cat_ids, $exempt_cats ) ) {
					return 'personalized';
				}
			}

			if ( ! empty( $exempt_tags ) ) {
				$tag_ids = wp_get_post_terms( $product->get_id(), 'product_tag', [ 'fields' => 'ids' ] );
				if ( is_array( $tag_ids ) && array_intersect( $tag_ids, $exempt_tags ) ) {
					return 'personalized';
				}
			}
		}

		return '';
	}

	/**
	 * Fetch WC orders for an email, formatted for the wizard JSON response.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_orders_for_email( string $email ): array {
		return self::get_eligible_orders( [ 'billing_email' => $email ] );
	}

	/**
	 * Fetch WC orders placed from a WP user account, formatted like get_orders_for_email().
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_orders_for_customer( int $customer_id ): array {
		if ( $customer_id <= 0 ) {
			return [];
		}
		return self::get_eligible_orders( [ 'customer_id' => $customer_id ] );
	}

	/**
	 * Query eligible orders (status, last 2 years) matching $filter and format them.
	 *
	 * @param  array<string, mixed> $filter  Extra wc_get_orders() args, e.g. billing_email or customer_id.
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_eligible_orders( array $filter ): array {
		$wc_orders = wc_get_orders( array_merge( $filter, [
			'status'        => apply_filters( 'sellai_returns_eligible_order_statuses', [ 'wc-completed', 'wc-processing' ] ),
			'limit'         => self::MAX_ORDERS,
			'orderby'       => 'date',
			'order'         => 'DESC',
			'date_after'    => gmdate( 'Y-m-d', strtotime( '-2 years' ) ),
		] ) );

		$result = [];

		foreach ( $wc_orders as $wc_order ) {
			$created_ts = $wc_order->get_date_created() ? $wc_order->get_date_created()->getTimestamp() : 0;
			$days_ago   = $created_ts ? (int) floor( ( time() - $created_ts ) / DAY_IN_SECONDS ) : 999;
			$withdrawal = apply_filters( 'sellai_returns_withdrawal_days', 14 );

			$block_reason = self::get_withdrawal_block_reason( $wc_order );

			$order_data = [
				'id'                       => $wc_order->get_id(),
				'number'                   => $wc_order->get_order_number(),
				'date'                     => $wc_order->get_date_created()
					? $wc_order->get_date_created()->date_i18n( (string) get_option( 'date_format', 'd.m.Y' ) )
					: '',
				'total'                    => html_entity_decode(
					wp_strip_all_tags( $wc_order->get_formatted_order_total() ),
					ENT_QUOTES | ENT_HTML5,
					'UTF-8'
				),
				'days_ago'                 => $days_ago,
				'eligible_for_withdrawal'  => $days_ago <= $withdrawal,
				'withdrawal_blocked'       => $block_reason !== '',
				'withdrawal_block_reason'  => $block_reason,
				'products'                 => [],
			];

			foreach ( $wc_order->get_items() as $item_id => $item ) {
				$order_data['products'][] = self::format_order_item( $wc_order, $item, (int) $item_id );
			}

			$result[] = $order_data;
		}

		return $result;
	}

	/**
	 * Product data for one order line item, as sent to the wizard.
	 *
	 * @param  \WC_Order_Item_Product $item
	 * @return array<string, mixed>
	 */
	private static function format_order_item( \WC_Order $order, $item, int $item_id ): array {
		$product  = $item->get_product();
		$image_id = $product ? $product->get_image_id() : 0;
		$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';

		return [
			'item_id'      => $item_id,
			'product_id'   => (int) $item->get_product_id(),
			'variation_id' => (int) $item->get_variation_id(),
			'name'         => $item->get_name(),
			'qty'          => (int) $item->get_quantity(),
			'price'        => (float) $order->get_item_subtotal( $item, true, true ),
			'sku'          => $product ? $product->get_sku() : '',
			'image'        => $image ?: '',
		];
	}

	// ── File upload helper ────────────────────────────────────────────────────

	/**
	 * @param array<string, mixed> $files  $_FILES['attachments']
	 */
	private static function process_attachments( int $request_id, array $files ): void {
		$count = min( (int) count( $files['name'] ), SellAI_Returns_Form_Validator::MAX_ATTACHMENTS );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( (int) $files['error'][ $i ] !== UPLOAD_ERR_OK || empty( $files['name'][ $i ] ) ) {
				continue;
			}

			$single = [
				'name'     => $files['name'][ $i ],
				'type'     => $files['type'][ $i ],
				'tmp_name' => $files['tmp_name'][ $i ],
				'error'    => $files['error'][ $i ],
				'size'     => $files['size'][ $i ],
			];

			// Private directory + random stored name; the original name is kept for display only.
			$result = SellAI_Returns_Attachments::store_upload( $single );

			if ( $result ) {
				SellAI_Returns_Repository::insert_attachment( $request_id, [
					'file_name'   => sanitize_file_name( (string) $files['name'][ $i ] ),
					'file_path'   => $result['file'],
					'file_url'    => '', // No public URL — served via SellAI_Returns_Attachments::url().
					'file_size'   => (int) $files['size'][ $i ],
					'file_type'   => $result['type'],
					'uploaded_by' => 0,
				] );
			}
		}
	}

	// ── Rate-limit helper ─────────────────────────────────────────────────────

	/**
	 * Count a code request from the client IP; true once it exceeds 20 per hour.
	 * Uses REMOTE_ADDR only — forwarded headers are client-controlled.
	 */
	private static function ip_rate_limited(): bool {
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		if ( '' === $ip ) {
			return false;
		}

		$key   = 'sellai_returns_ip_' . wp_hash( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 20 ) {
			return true;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	// ── Nonce helper ──────────────────────────────────────────────────────────

	private static function verify_nonce(): void {
		$nonce = sanitize_text_field( wp_unslash( $_REQUEST[ self::NONCE_FIELD ] ?? $_REQUEST['nonce'] ?? '' ) );

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Błąd weryfikacji bezpieczeństwa. Odśwież stronę i spróbuj ponownie.', 'sell-ai-returns' ) ],
				403
			);
		}
	}

	// ── Wizard HTML ───────────────────────────────────────────────────────────

	private static function render_wizard_html(): void {
		// phpcs:ignore WordPress.Security.NonceVerification
		$preselect_order_id = absint( $_GET['order_id'] ?? 0 );
		?>
		<div class="sar-wizard" id="sar-wizard"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>"
			data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			<?php if ( $preselect_order_id > 0 ) : ?>data-preselect-order="<?php echo absint( $preselect_order_id ); ?>"<?php endif; ?>>

			<div class="sar-wizard-intro">
				<h2 class="sar-wizard-title"><?php esc_html_e( 'Zgłoś zwrot lub reklamację', 'sell-ai-returns' ); ?></h2>
				<p class="sar-wizard-lead"><?php esc_html_e( 'Wypełnij krótki formularz — zajmie Ci to około 3 minut. Otrzymasz potwierdzenie na e-mail i będziesz mógł śledzić status zgłoszenia.', 'sell-ai-returns' ); ?></p>
			</div>

			<?php /* ── Progress indicator ── */ ?>
			<div class="sar-progress" id="sar-progress" aria-label="<?php esc_attr_e( 'Postęp formularza', 'sell-ai-returns' ); ?>">
				<?php for ( $s = 1; $s <= 4; $s++ ) : ?>
					<div class="sar-step-dot<?php echo $s === 1 ? ' sar-step-dot--active' : ''; ?>" data-step="<?php echo (int) $s; ?>"><?php echo (int) $s; ?></div>
					<?php if ( $s < 4 ) : ?><div class="sar-step-line" data-after="<?php echo (int) $s; ?>"></div><?php endif; ?>
				<?php endfor; ?>
				<span class="sar-step-caption" id="sar-step-caption"></span>
			</div>

			<?php /* ═══════ KROK 1: Weryfikacja ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-1">

				<?php /* Phase 1a: Email */ ?>
				<div id="sar-phase-email">
					<div class="sar-card">
						<h3><?php esc_html_e( 'Podaj swój adres e-mail', 'sell-ai-returns' ); ?></h3>
						<p class="sar-card-help"><?php esc_html_e( 'Wyślemy jednorazowy kod weryfikacyjny. To pozwoli nam dopasować Twoje zamówienia.', 'sell-ai-returns' ); ?></p>
						<div class="sar-field">
							<label for="sar-email"><?php esc_html_e( 'Adres e-mail', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
							<input type="email" id="sar-email" autocomplete="email" required placeholder="jan@przyklad.pl" />
						</div>
					</div>
					<div class="sar-actions sar-actions--right">
						<button type="button" id="sar-btn-send-code" class="sar-btn sar-btn--primary sar-btn--large">
							<?php esc_html_e( 'Wyślij kod →', 'sell-ai-returns' ); ?>
						</button>
					</div>
				</div>

				<?php /* Phase 1b: Code */ ?>
				<div id="sar-phase-code" hidden>
					<div class="sar-card">
						<h3><?php esc_html_e( 'Wprowadź kod weryfikacyjny', 'sell-ai-returns' ); ?></h3>
						<p class="sar-card-help">
							<?php esc_html_e( 'Wysłaliśmy 6-cyfrowy kod na adres', 'sell-ai-returns' ); ?>
							<strong id="sar-email-display"></strong>.
						</p>
						<div class="sar-field">
							<label for="sar-code"><?php esc_html_e( 'Kod weryfikacyjny', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
							<input type="text" id="sar-code" maxlength="6" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" placeholder="000000" />
						</div>
						<p class="sar-hint">
							<?php esc_html_e( 'Nie dostałeś kodu?', 'sell-ai-returns' ); ?>
							<button type="button" id="sar-btn-resend" class="sar-btn-link"><?php esc_html_e( 'Wyślij ponownie', 'sell-ai-returns' ); ?></button>
						</p>
					</div>
					<div class="sar-actions">
						<button type="button" id="sar-btn-back-to-email" class="sar-btn sar-btn--secondary sar-btn--large">
							← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
						</button>
						<button type="button" id="sar-btn-verify-code" class="sar-btn sar-btn--primary sar-btn--large">
							<?php esc_html_e( 'Weryfikuj →', 'sell-ai-returns' ); ?>
						</button>
					</div>
				</div>

				<?php /* Phase 1c: Order selection */ ?>
				<div id="sar-phase-orders" hidden>
					<div class="sar-card">
						<h3><?php esc_html_e( 'Wybierz zamówienie', 'sell-ai-returns' ); ?></h3>
						<p class="sar-card-help">
							<?php esc_html_e( 'Zamówienia powiązane z adresem', 'sell-ai-returns' ); ?>
							<strong id="sar-email-display-2"></strong>
						</p>
						<div id="sar-orders-list" role="radiogroup" aria-label="<?php esc_attr_e( 'Lista zamówień', 'sell-ai-returns' ); ?>"></div>
					</div>
					<div class="sar-actions">
						<button type="button" id="sar-btn-back-to-code" class="sar-btn sar-btn--secondary sar-btn--large">
							← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
						</button>
						<button type="button" id="sar-btn-to-step2" class="sar-btn sar-btn--primary sar-btn--large" disabled>
							<?php esc_html_e( 'Dalej: Produkty →', 'sell-ai-returns' ); ?>
						</button>
					</div>
				</div>

			</div><?php /* end pane-1 */ ?>

			<?php /* ═══════ KROK 2: Produkty + typ ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-2" hidden>

				<div class="sar-card">
					<h3>
						<?php esc_html_e( 'Wybierz produkty z zamówienia', 'sell-ai-returns' ); ?>
						<span id="sar-order-number-label"></span>
					</h3>
					<p class="sar-card-help"><?php esc_html_e( 'Zaznacz produkty, których dotyczy zgłoszenie, i wybierz powód dla każdego z nich', 'sell-ai-returns' ); ?></p>

					<div id="sar-withdrawal-alert" class="sar-alert sar-alert--info" hidden></div>

					<div id="sar-products-list" role="group" aria-label="<?php esc_attr_e( 'Lista produktów', 'sell-ai-returns' ); ?>"></div>

					<p class="sar-card-help" style="margin-top:1em;"><?php esc_html_e( 'Podstawa prawna zgłoszenia (odstąpienie, rękojmia itd.) zostanie ustalona automatycznie na podstawie wybranych powodów.', 'sell-ai-returns' ); ?></p>
				</div>

				<div class="sar-actions">
					<button type="button" id="sar-btn-back-to-step1" class="sar-btn sar-btn--secondary sar-btn--large">
						← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
					</button>
					<button type="button" id="sar-btn-to-step3" class="sar-btn sar-btn--primary sar-btn--large">
						<?php esc_html_e( 'Dalej: Opis i zdjęcia →', 'sell-ai-returns' ); ?>
					</button>
				</div>

			</div><?php /* end pane-2 */ ?>

			<?php /* ═══════ KROK 3: Opis + zdjęcia ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-3" hidden>

				<div class="sar-card">
					<h3><?php esc_html_e( 'Opis zgłoszenia', 'sell-ai-returns' ); ?></h3>
					<p class="sar-card-help"><?php esc_html_e( 'Opisz problem — im więcej szczegółów, tym szybciej pomożemy', 'sell-ai-returns' ); ?></p>
					<textarea id="sar-description" rows="5" maxlength="10000"
						placeholder="<?php esc_attr_e( 'Opisz dokładnie problem, wadę lub powód zgłoszenia…', 'sell-ai-returns' ); ?>"></textarea>
				</div>

				<div class="sar-card">
					<h3><?php esc_html_e( 'Zdjęcia', 'sell-ai-returns' ); ?> <span class="sar-optional">(<?php esc_html_e( 'opcjonalnie', 'sell-ai-returns' ); ?>)</span></h3>
					<p class="sar-card-help"><?php esc_html_e( 'Zdjęcia znacznie przyspieszą rozpatrzenie zgłoszenia', 'sell-ai-returns' ); ?></p>
					<div class="sar-upload-zone" id="sar-upload-zone" role="button" tabindex="0"
						aria-label="<?php esc_attr_e( 'Dodaj zdjęcia', 'sell-ai-returns' ); ?>">
						<div class="sar-upload-icon" aria-hidden="true">📷</div>
						<div class="sar-upload-text"><?php esc_html_e( 'Przeciągnij zdjęcia tutaj lub kliknij', 'sell-ai-returns' ); ?></div>
						<div class="sar-upload-hint"><?php esc_html_e( 'Do 3 plików, maks. 5 MB każdy · JPG, PNG, WebP, PDF', 'sell-ai-returns' ); ?></div>
						<input type="file" id="sar-files" name="attachments[]" multiple
							accept=".jpg,.jpeg,.png,.webp,.gif,.pdf" tabindex="-1" aria-hidden="true">
					</div>
					<div id="sar-file-previews" class="sar-file-previews" aria-live="polite"></div>
				</div>

				<div class="sar-actions">
					<button type="button" id="sar-btn-back-to-step2" class="sar-btn sar-btn--secondary sar-btn--large">
						← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
					</button>
					<button type="button" id="sar-btn-to-step4" class="sar-btn sar-btn--primary sar-btn--large">
						<?php esc_html_e( 'Dalej: Podsumowanie →', 'sell-ai-returns' ); ?>
					</button>
				</div>

			</div><?php /* end pane-3 */ ?>

			<?php /* ═══════ KROK 4: Podsumowanie ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-4" hidden>

				<div class="sar-card">
					<h3><?php esc_html_e( 'Podsumowanie zgłoszenia', 'sell-ai-returns' ); ?></h3>
					<p class="sar-card-help"><?php esc_html_e( 'Sprawdź dane przed wysłaniem', 'sell-ai-returns' ); ?></p>
					<div id="sar-summary"></div>
				</div>

				<div class="sar-actions">
					<button type="button" id="sar-btn-back-to-step3" class="sar-btn sar-btn--secondary sar-btn--large">
						← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
					</button>
					<button type="button" id="sar-btn-submit" class="sar-btn sar-btn--primary sar-btn--large">
						✓ <?php esc_html_e( 'Wyślij zgłoszenie', 'sell-ai-returns' ); ?>
					</button>
				</div>

			</div><?php /* end pane-4 */ ?>

			<?php /* ═══════ Ekran sukcesu ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-success" hidden>
				<div class="sar-card sar-card--success">
					<div class="sar-success-icon" aria-hidden="true">✓</div>
					<h3><?php esc_html_e( 'Zgłoszenie wysłane!', 'sell-ai-returns' ); ?></h3>
					<p id="sar-success-msg"></p>
				</div>
			</div>

			<?php /* ── Global message area ── */ ?>
			<div id="sar-global-msg" aria-live="polite"></div>

		</div><?php /* end .sar-wizard */
	}
}
