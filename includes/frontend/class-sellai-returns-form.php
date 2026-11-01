<?php
/**
 * Customer-facing multi-step returns/complaint wizard.
 *
 * Shortcode: [sellai_returns_form]
 *
 * When the withdrawal module is enabled the customer first chooses between
 * withdrawal (odstąpienie od umowy) and a complaint; otherwise the complaint
 * flow is used directly.
 *
 * Identification (both flows): order key from an email link, the logged-in
 * account, order number + billing email (withdrawal, if allowed in settings)
 * or email → one-time code.
 *
 * Complaint flow:
 *  Step 1 — Identification → pick order
 *  Step 2 — Select products + per-product reason (legal basis is derived)
 *  Step 3 — Description + photo upload
 *  Step 4 — Summary + submit
 *
 * Withdrawal flow:
 *  Step 1 — Identification → pick order
 *  Step 2 — Statement (name, email, items, notes) + confirm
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

	const AJAX_SEND_CODE    = 'sellai_returns_send_code';
	const AJAX_VERIFY_CODE  = 'sellai_returns_verify_code';
	const AJAX_SUBMIT       = 'sellai_returns_submit';
	const AJAX_WC_SESSION   = 'sellai_returns_wc_session';
	const AJAX_KEY_SESSION  = 'sellai_returns_key_session';
	const AJAX_ORDER_LOOKUP = 'sellai_returns_order_lookup';
	const AJAX_WITHDRAW     = 'sellai_returns_withdraw';

	// Verified wizard session (transient) — 30 minutes.
	const SESSION_PREFIX = 'sellai_returns_session_';
	const SESSION_TTL    = 1800;

	// Max WC orders fetched per email (last 2 years).
	const MAX_ORDERS = 20;

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		add_shortcode( 'sellai_returns_form', [ __CLASS__, 'render_shortcode' ] );

		$public_actions = [
			self::AJAX_SEND_CODE,
			self::AJAX_VERIFY_CODE,
			self::AJAX_SUBMIT,
			self::AJAX_KEY_SESSION,
			self::AJAX_ORDER_LOOKUP,
			self::AJAX_WITHDRAW,
		];

		foreach ( $public_actions as $action ) {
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

		// Branch preselected by the link that opened the form (email / My Account).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only UI hint.
		$preselect_mode = sanitize_key( wp_unslash( $_GET['mode'] ?? '' ) );

		// Top-level scalars are cast to strings by wp_localize_script(), hence 'yes'/'no'.
		wp_localize_script( 'sellai-returns-form', 'SellAiReturnsWizard', [
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'nonce'             => wp_create_nonce( self::NONCE_ACTION ),
			'isLoggedIn'        => is_user_logged_in() ? 'yes' : 'no',
			'withdrawalEnabled' => SellAI_Returns_Withdrawal::is_enabled() ? 'yes' : 'no',
			'guestCodeRequired' => SellAI_Returns_Withdrawal::guest_code_required() ? 'yes' : 'no',
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only UI preselection from an email link.
			'preselectMode'     => in_array( $preselect_mode, [ 'withdrawal', 'complaint' ], true ) ? $preselect_mode : '',
			'actions' => [
				'sendCode'    => self::AJAX_SEND_CODE,
				'verifyCode'  => self::AJAX_VERIFY_CODE,
				'submit'      => self::AJAX_SUBMIT,
				'wcSession'   => self::AJAX_WC_SESSION,
				'keySession'  => self::AJAX_KEY_SESSION,
				'orderLookup' => self::AJAX_ORDER_LOOKUP,
				'withdraw'    => self::AJAX_WITHDRAW,
			],
			'i18n' => [
				'sending'        => __( 'Wysyłanie…', 'sell-ai-returns' ),
				'verifying'      => __( 'Weryfikowanie…', 'sell-ai-returns' ),
				'submitting'     => __( 'Wysyłanie zgłoszenia…', 'sell-ai-returns' ),
				'errorGeneric'   => __( 'Coś poszło nie tak. Spróbuj ponownie.', 'sell-ai-returns' ),
				'noProducts'     => __( 'Wybierz co najmniej jeden produkt.', 'sell-ai-returns' ),
				'noReason'       => __( 'Wybierz powód zwrotu dla każdego zaznaczonego produktu.', 'sell-ai-returns' ),
				'noDescription'  => __( 'Napisz opis zgłoszenia.', 'sell-ai-returns' ),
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

				'withdrawalStepNames' => [
					__( 'Zamówienie', 'sell-ai-returns' ),
					__( 'Oświadczenie', 'sell-ai-returns' ),
				],
				'nextProducts'           => __( 'Dalej: Produkty →', 'sell-ai-returns' ),
				'nextStatement'          => __( 'Dalej: Oświadczenie →', 'sell-ai-returns' ),
				'noOrders'               => __( 'Nie znaleziono zamówień, których może dotyczyć zgłoszenie.', 'sell-ai-returns' ),
				'lookupMissing'          => __( 'Podaj numer zamówienia i adres e-mail.', 'sell-ai-returns' ),
				'withdrawalOpenBadge'    => __( 'Możliwe odstąpienie od umowy', 'sell-ai-returns' ),
				'withdrawalHint'         => __( 'Chcesz zrezygnować z zakupu bez podawania przyczyny?', 'sell-ai-returns' ),
				'withdrawalHintLink'     => __( 'Odstąp od umowy →', 'sell-ai-returns' ),
				/* translators: 1: order number, 2: order date */
				'orderHeading'           => __( 'Zamówienie nr %1$s z dnia %2$s', 'sell-ai-returns' ),
				'exemptVirtual'          => __( 'Produkt cyfrowy — odstąpienie nie przysługuje (art. 38 pkt 13)', 'sell-ai-returns' ),
				'exemptOther'            => __( 'Produkt wyłączony z prawa odstąpienia (art. 38)', 'sell-ai-returns' ),
				'alreadyWithdrawn'       => __( 'Już objęte złożonym oświadczeniem', 'sell-ai-returns' ),
				'statement'              => self::statement_templates(),
				'withdrawalSuccessTitle' => __( 'Oświadczenie o odstąpieniu od umowy zostało przyjęte', 'sell-ai-returns' ),
				'requestNumber'          => __( 'Numer zgłoszenia', 'sell-ai-returns' ),
				'submittedAt'            => __( 'Data i godzina złożenia', 'sell-ai-returns' ),
				/* translators: %s: email address */
				'confirmationSentTo'     => __( 'Potwierdzenie wysłaliśmy na: %s', 'sell-ai-returns' ),
				'returnInstructions'     => __( 'Instrukcja odesłania towaru', 'sell-ai-returns' ),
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
			self::AJAX_SEND_CODE    => self::handle_send_code(),
			self::AJAX_VERIFY_CODE  => self::handle_verify_code(),
			self::AJAX_SUBMIT       => self::handle_submit(),
			self::AJAX_WC_SESSION   => self::handle_wc_session(),
			self::AJAX_KEY_SESSION  => self::handle_key_session(),
			self::AJAX_ORDER_LOOKUP => self::handle_order_lookup(),
			self::AJAX_WITHDRAW     => self::handle_withdraw(),
			default                 => wp_send_json_error( [ 'message' => __( 'Nieznana akcja.', 'sell-ai-returns' ) ], 400 ),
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

		wp_send_json_success( [
			'sessionToken' => self::create_session( $email, array_column( $orders, 'id' ) ),
			'orders'       => $orders,
		] );
	}

	// ── Handler: WC session (logged-in; one order from URL or the whole account) ─

	private static function handle_wc_session(): void {
		self::verify_nonce();

		if ( ! is_user_logged_in() ) {
			wp_send_json_error(
				[ 'message' => __( 'Musisz być zalogowany.', 'sell-ai-returns' ) ],
				403
			);
		}

		$customer_id = get_current_user_id();
		$email       = wp_get_current_user()->user_email;

		// phpcs:ignore WordPress.Security.NonceVerification
		$order_id = absint( $_POST['order_id'] ?? 0 );
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				wp_send_json_error(
					[ 'message' => __( 'Zamówienie nie zostało znalezione.', 'sell-ai-returns' ) ],
					404
				);
			}

			// Verify the order belongs to the current user.
			if ( (int) $order->get_customer_id() !== $customer_id ) {
				wp_send_json_error(
					[ 'message' => __( 'To zamówienie nie należy do Twojego konta.', 'sell-ai-returns' ) ],
					403
				);
			}

			$email = $order->get_billing_email();
		}

		// Only orders placed from this account. Billing emails are never verified by
		// WooCommerce, so they must not be used to pull in other customers' orders;
		// guest orders go through the email-code flow instead.
		$orders = self::get_orders_for_customer( $customer_id );
		if ( empty( $orders ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Nie znaleziono zamówień powiązanych z Twoim kontem.', 'sell-ai-returns' ) ],
				404
			);
		}

		wp_send_json_success( [
			'sessionToken' => self::create_session( $email, array_column( $orders, 'id' ), $customer_id ),
			'email'        => $email,
			'orders'       => $orders,
		] );
	}

	// ── Handler: order key from an email link (?order_id=N&key=wc_order_…) ────

	private static function handle_key_session(): void {
		self::verify_nonce();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$key      = SellAI_Returns_Form_Validator::sanitize_order_key( sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ) );
		// phpcs:enable

		$order = $order_id && SellAI_Returns_Withdrawal::is_enabled() ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || ! SellAI_Returns_Form_Validator::order_key_matches( $order->get_order_key(), $key ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Link do zamówienia jest nieprawidłowy lub nieaktualny.', 'sell-ai-returns' ) ],
				403
			);
		}

		self::send_single_order_session( $order );
	}

	// ── Handler: order number + billing email (withdrawal, guests) ────────────

	private static function handle_order_lookup(): void {
		self::verify_nonce();

		if ( ! SellAI_Returns_Withdrawal::is_enabled() || SellAI_Returns_Withdrawal::guest_code_required() ) {
			wp_send_json_error(
				[ 'message' => __( 'Ta metoda weryfikacji nie jest dostępna.', 'sell-ai-returns' ) ],
				403
			);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$number = ltrim( trim( sanitize_text_field( wp_unslash( $_POST['order_number'] ?? '' ) ) ), '#' );
		$email  = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		// phpcs:enable

		if ( $number === '' ) {
			wp_send_json_error( [ 'message' => __( 'Podaj numer zamówienia.', 'sell-ai-returns' ), 'field' => 'order_number' ], 422 );
		}

		$email_err = SellAI_Returns_Form_Validator::validate_email( $email );
		if ( $email_err ) {
			wp_send_json_error( [ 'message' => $email_err, 'field' => 'email' ], 422 );
		}

		if ( self::ip_rate_limited() ) {
			wp_send_json_error(
				[ 'message' => __( 'Zbyt wiele prób. Odczekaj godzinę i spróbuj ponownie.', 'sell-ai-returns' ) ],
				429
			);
		}

		// One message for every mismatch, so the form does not reveal which order numbers exist.
		$order = self::find_order_by_number( $number );
		if ( ! $order
			|| ! in_array( 'wc-' . $order->get_status(), self::order_statuses(), true )
			|| ! SellAI_Returns_Form_Validator::emails_match( $order->get_billing_email(), $email ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Nie znaleziono zamówienia o tym numerze dla podanego adresu e-mail.', 'sell-ai-returns' ) ],
				404
			);
		}

		self::send_single_order_session( $order );
	}

	// ── Handler: final submit ─────────────────────────────────────────────────

	private static function handle_submit(): void {
		self::verify_nonce();

		// phpcs:disable WordPress.Security.NonceVerification
		$data = SellAI_Returns_Form_Validator::sanitize_submission( $_POST );
		// phpcs:enable

		$order = self::load_session_order( $data['session_token'], $data['order_id'] );

		// The wizard only offers eligible orders; enforce it for crafted requests too.
		if ( ! in_array( 'wc-' . $order->get_status(), self::complaint_statuses(), true ) ) {
			wp_send_json_error( [ 'message' => __( 'Dla zamówienia o tym statusie nie można złożyć reklamacji.', 'sell-ai-returns' ) ], 422 );
		}

		// Validate fields.
		$errors = SellAI_Returns_Form_Validator::validate_submission( $data );
		if ( ! empty( $errors ) ) {
			wp_send_json_error( [ 'message' => reset( $errors ), 'errors' => $errors ], 422 );
		}

		// Rebuild the product list from the order — the client only chooses
		// item_id, quantity and reason (reasons checked in validate_submission()).
		$products = self::build_products( $order, (array) json_decode( $data['products_json'], true ) );
		if ( empty( $products ) ) {
			wp_send_json_error( [ 'message' => __( 'Wybrano produkt spoza tego zamówienia.', 'sell-ai-returns' ) ], 422 );
		}

		$reasons = array_column( $products, 'reason' );

		if ( in_array( 'mind_change', $reasons, true ) ) {
			// With the withdrawal module on, withdrawal has its own statement flow (handle_withdraw()).
			if ( SellAI_Returns_Withdrawal::is_enabled() ) {
				wp_send_json_error( [
					'message' => __( 'Aby odstąpić od umowy, wybierz „Odstąpienie od umowy” na początku formularza.', 'sell-ai-returns' ),
				], 422 );
			}

			// Block withdrawal (art. 38 UPC) on an order that contains products exempt from it.
			if ( self::get_withdrawal_block_reason( $order ) !== '' ) {
				wp_send_json_error( [
					'message' => __( 'Prawo odstąpienia od umowy nie przysługuje dla tego zamówienia — zawiera produkty wyłączone na podstawie art. 38 ustawy o prawach konsumenta. Wybierz inny powód (np. reklamację jakościową).', 'sell-ai-returns' ),
				], 422 );
			}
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

		// The request belongs to the order's account (0 for guest orders), never to
		// whoever happens to be logged in — an order key link can be opened by anyone.
		$customer_id    = (int) $order->get_customer_id();
		$customer_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$customer_email = $order->get_billing_email();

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
			'deadline_at'     => self::legal_deadline(),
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
		delete_transient( self::SESSION_PREFIX . $data['session_token'] );

		wp_send_json_success( [
			'message'    => __( 'Zgłoszenie zostało wysłane. Za chwilę otrzymasz e-mail z potwierdzeniem.', 'sell-ai-returns' ),
			'request_id' => $request_id,
		] );
	}

	// ── Handler: withdrawal statement ─────────────────────────────────────────

	private static function handle_withdraw(): void {
		self::verify_nonce();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via verify_nonce().
		$data  = SellAI_Returns_Form_Validator::sanitize_withdrawal( $_POST );
		$order = self::load_session_order( $data['session_token'], $data['order_id'] );

		if ( ! SellAI_Returns_Withdrawal::is_enabled() || ! SellAI_Returns_Withdrawal::in_window( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'Dla tego zamówienia odstąpienie od umowy nie jest już dostępne.', 'sell-ai-returns' ) ], 422 );
		}

		$errors = SellAI_Returns_Form_Validator::validate_withdrawal( $data );
		if ( ! empty( $errors ) ) {
			wp_send_json_error( [ 'message' => reset( $errors ), 'errors' => $errors ], 422 );
		}

		// One statement per order at a time, so two parallel submits cannot both pass
		// the quantity check below.
		self::lock_order( $order->get_id() );

		// Quantities are checked against what earlier statements left, so a repeated
		// submit for the same items fails here.
		$items = SellAI_Returns_Form_Validator::validate_withdrawal_items(
			(array) json_decode( $data['items_json'], true ),
			SellAI_Returns_Withdrawal::withdrawable_items( $order )
		);
		if ( $items === null ) {
			wp_send_json_error( [ 'message' => __( 'Wybrane produkty są już objęte oświadczeniem albo nie podlegają odstąpieniu.', 'sell-ai-returns' ) ], 422 );
		}

		$selected = [];
		foreach ( $items as $item_id => $qty ) {
			$selected[] = [ 'item_id' => $item_id, 'qty_selected' => $qty, 'reason' => 'mind_change' ];
		}

		$products = self::build_products( $order, $selected );
		if ( empty( $products ) ) {
			wp_send_json_error( [ 'message' => __( 'Wybrano produkt spoza tego zamówienia.', 'sell-ai-returns' ) ], 422 );
		}

		$statement = self::withdrawal_statement(
			$data['name'],
			$products,
			(string) $order->get_order_number(),
			self::order_date( $order ),
			$data['notes']
		);

		// Same keys as handle_submit() passes, for listeners of the shared hook.
		$hook_data = [
			'session_token' => $data['session_token'],
			'order_id'      => $order->get_id(),
			'products_json' => wp_json_encode( $selected ),
			'description'   => $statement,
		];

		do_action( 'sellai_returns_before_request_created', $hook_data );

		$request_id = SellAI_Returns_Repository::insert( [
			'order_id'       => $order->get_id(),
			'customer_id'    => (int) $order->get_customer_id(),
			'request_type'   => SellAI_Returns_Request::TYPE_RETURN,
			'legal_basis'    => SellAI_Returns_Request::BASIS_WITHDRAWAL,
			'customer_name'  => $data['name'],
			'customer_email' => $data['email'],
			'description'    => $statement,
			'products_json'  => wp_json_encode( $products, JSON_UNESCAPED_UNICODE ),
			'deadline_at'    => self::legal_deadline(),
		] );

		if ( ! $request_id ) {
			wp_send_json_error( [ 'message' => __( 'Nie udało się zapisać zgłoszenia. Spróbuj ponownie.', 'sell-ai-returns' ) ], 500 );
		}

		SellAI_Returns_Repository::log_status_change(
			$request_id,
			'',
			SellAI_Returns_Request::STATUS_PENDING,
			0,
			__( 'Oświadczenie o odstąpieniu złożone przez formularz', 'sell-ai-returns' )
		);

		$request = SellAI_Returns_Repository::get( $request_id );
		if ( $request ) {
			SellAI_Returns_Mailer::send_customer_confirmation( $request );
			SellAI_Returns_Mailer::send_merchant_notification( $request );
			do_action( 'sellai_returns_after_request_created', $request_id, $request );
		}

		delete_transient( self::SESSION_PREFIX . $data['session_token'] );

		$submitted = $request ? $request->created_at->getTimestamp() : time();

		wp_send_json_success( [
			'message'        => __( 'Oświadczenie o odstąpieniu od umowy zostało przyjęte.', 'sell-ai-returns' ),
			'request_id'     => $request_id,
			'request_number' => $request ? $request->get_formatted_number() : (string) $request_id,
			'submitted_at'   => wp_date( 'd.m.Y H:i', $submitted, wp_timezone() ),
			'email'          => $data['email'],
			'instructions'   => SellAI_Returns_Withdrawal::return_instructions(),
		] );
	}

	/**
	 * Take a per-order MySQL named lock or reject the request. GET_LOCK is atomic
	 * and released automatically when the request's database connection closes,
	 * so a crashed request can never leave the order locked.
	 */
	private static function lock_order( int $order_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- named lock, not a data query.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $wpdb->prefix . 'sellai_withdraw_' . $order_id ) );

		if ( (string) $locked !== '1' ) {
			wp_send_json_error( [ 'message' => __( 'Oświadczenie dla tego zamówienia jest właśnie zapisywane. Odśwież stronę za chwilę.', 'sell-ai-returns' ) ], 409 );
		}
	}

	// ── Session helpers ───────────────────────────────────────────────────────

	/**
	 * Store a verified wizard session and return its token.
	 *
	 * @param int[] $order_ids  Orders the customer may file a request for.
	 * @param int   $customer_id  Set for account sessions: ownership is then checked by customer ID.
	 */
	private static function create_session( string $email, array $order_ids, int $customer_id = 0 ): string {
		$session = [
			'email'     => $email,
			'order_ids' => array_map( 'intval', $order_ids ),
		];
		if ( $customer_id > 0 ) {
			$session['customer_id'] = $customer_id;
		}

		$token = wp_generate_password( 40, false );
		set_transient( self::SESSION_PREFIX . $token, $session, self::SESSION_TTL );

		return $token;
	}

	/**
	 * Respond with a session limited to one order (order key link or order lookup).
	 */
	private static function send_single_order_session( WC_Order $order ): void {
		$email       = $order->get_billing_email();
		$customer_id = (int) $order->get_customer_id();
		$owns_order  = $customer_id > 0 && $customer_id === get_current_user_id();

		wp_send_json_success( [
			'sessionToken' => self::create_session( $email, [ $order->get_id() ], $owns_order ? $customer_id : 0 ),
			'email'        => $email,
			'orders'       => [ self::format_order( $order ) ],
		] );
	}

	/**
	 * Load the order a request is filed for and verify the session may use it.
	 *
	 * Sends a JSON error and exits when the session is missing, the order is not
	 * part of it, or ownership no longer matches.
	 */
	private static function load_session_order( string $session_token, int $order_id ): WC_Order {
		$session = $session_token !== '' ? get_transient( self::SESSION_PREFIX . $session_token ) : false;
		if ( ! is_array( $session ) || empty( $session['email'] ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Sesja wygasła. Zacznij od nowa i zweryfikuj adres e-mail.', 'sell-ai-returns' ) ],
				403
			);
		}

		if ( $order_id <= 0 || ! in_array( $order_id, array_map( 'intval', (array) ( $session['order_ids'] ?? [] ) ), true ) ) {
			wp_send_json_error( [ 'message' => __( 'Nieprawidłowe zamówienie dla tej sesji weryfikacji.', 'sell-ai-returns' ) ], 422 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'Zamówienie nie zostało znalezione.', 'sell-ai-returns' ) ], 422 );
		}

		// Verify ownership: account sessions by customer ID, other sessions by billing email.
		$session_customer_id = (int) ( $session['customer_id'] ?? 0 );
		if ( $session_customer_id > 0 ) {
			if ( $session_customer_id !== get_current_user_id() || (int) $order->get_customer_id() !== $session_customer_id ) {
				wp_send_json_error( [ 'message' => __( 'To zamówienie nie należy do Twojego konta.', 'sell-ai-returns' ) ], 403 );
			}
		} elseif ( ! SellAI_Returns_Form_Validator::emails_match( $order->get_billing_email(), (string) $session['email'] ) ) {
			wp_send_json_error( [ 'message' => __( 'To zamówienie nie należy do podanego adresu e-mail.', 'sell-ai-returns' ) ], 422 );
		}

		return $order;
	}

	// ── Withdrawal statement ──────────────────────────────────────────────────

	/**
	 * Translatable parts of the statement (model form, annex 2 to the Polish
	 * consumer rights act), shared with the wizard's live preview.
	 *
	 * @return array<string, string>
	 */
	private static function statement_templates(): array {
		return [
			'title' => __( 'Oświadczenie o odstąpieniu od umowy', 'sell-ai-returns' ),
			/* translators: %s: customer's full name */
			'intro' => __( 'Ja, %s, niniejszym informuję o moim odstąpieniu od umowy sprzedaży następujących rzeczy:', 'sell-ai-returns' ),
			/* translators: 1: product name, 2: quantity */
			'line'  => __( '- %1$s × %2$d', 'sell-ai-returns' ),
			/* translators: 1: order number, 2: order date */
			'order' => __( 'Zamówienie nr %1$s z dnia %2$s.', 'sell-ai-returns' ),
			/* translators: %s: customer's notes */
			'notes' => __( 'Uwagi: %s', 'sell-ai-returns' ),
		];
	}

	/**
	 * Text of the withdrawal statement, stored as the request description.
	 *
	 * @param array<int, array<string, mixed>> $products  Stored products (name, qty_selected).
	 */
	public static function withdrawal_statement( string $name, array $products, string $order_number, string $order_date, string $notes = '' ): string {
		$t     = self::statement_templates();
		$lines = [ $t['title'], '', sprintf( $t['intro'], $name ) ];

		foreach ( $products as $product ) {
			$lines[] = sprintf( $t['line'], (string) $product['name'], (int) $product['qty_selected'] );
		}

		$lines[] = '';
		$lines[] = sprintf( $t['order'], $order_number, $order_date );

		$text = implode( "\n", $lines );
		if ( $notes !== '' ) {
			$text .= "\n\n" . sprintf( $t['notes'], $notes );
		}

		return $text;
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
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$reason = SellAI_Returns_Withdrawal::item_exemption( $item );
				if ( $reason !== '' ) {
					return $reason;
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
	 * Order statuses a complaint can be filed for ("wc-" prefixed).
	 *
	 * @return string[]
	 */
	private static function complaint_statuses(): array {
		$statuses = (array) apply_filters( 'sellai_returns_eligible_order_statuses', [ 'wc-completed', 'wc-processing' ] );
		return array_map( static fn( $s ) => 'wc-' . preg_replace( '/^wc-/', '', (string) $s ), $statuses );
	}

	/**
	 * Order statuses offered by the wizard: complaint statuses plus, with the
	 * withdrawal module on, orders on hold (withdrawal is possible before shipping).
	 *
	 * @return string[]
	 */
	private static function order_statuses(): array {
		$statuses = self::complaint_statuses();
		if ( SellAI_Returns_Withdrawal::is_enabled() ) {
			$statuses[] = 'wc-on-hold';
		}
		return array_values( array_unique( $statuses ) );
	}

	/**
	 * Query eligible orders (status, last 2 years) matching $filter and format them.
	 *
	 * @param  array<string, mixed> $filter  Extra wc_get_orders() args, e.g. billing_email or customer_id.
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_eligible_orders( array $filter ): array {
		$wc_orders = wc_get_orders( array_merge( $filter, [
			'status'        => self::order_statuses(),
			'limit'         => self::MAX_ORDERS,
			'orderby'       => 'date',
			'order'         => 'DESC',
			'date_created'  => '>' . gmdate( 'Y-m-d', strtotime( '-2 years' ) ),
		] ) );

		return array_map( [ __CLASS__, 'format_order' ], $wc_orders );
	}

	/**
	 * Find an order by the number a customer typed in.
	 */
	private static function find_order_by_number( string $number ): ?WC_Order {
		$order = wc_get_order( absint( $number ) );
		if ( ! $order instanceof WC_Order || (string) $order->get_order_number() !== $number ) {
			$order = null;
		}

		/**
		 * Resolve a customer-entered order number, for shops whose order numbers
		 * differ from order IDs (sequential order number plugins).
		 *
		 * @param WC_Order|null $order   Order whose ID and number both equal $number, or null.
		 * @param string        $number  Order number as entered (without a leading "#").
		 */
		$order = apply_filters( 'sellai_returns_find_order_by_number', $order, $number );

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Order data sent to the wizard.
	 *
	 * @return array<string, mixed>
	 */
	private static function format_order( WC_Order $order ): array {
		$created_ts   = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		$days_ago     = $created_ts ? (int) floor( ( time() - $created_ts ) / DAY_IN_SECONDS ) : 999;
		$withdrawal   = apply_filters( 'sellai_returns_withdrawal_days', 14 );
		$block_reason = self::get_withdrawal_block_reason( $order );
		$withdrawable = SellAI_Returns_Withdrawal::is_enabled() ? SellAI_Returns_Withdrawal::withdrawable_items( $order ) : [];

		$order_data = [
			'id'                       => $order->get_id(),
			'number'                   => $order->get_order_number(),
			'status'                   => $order->get_status(),
			'date'                     => self::order_date( $order ),
			'total'                    => html_entity_decode(
				wp_strip_all_tags( $order->get_formatted_order_total() ),
				ENT_QUOTES | ENT_HTML5,
				'UTF-8'
			),
			'customer_name'            => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'email'                    => $order->get_billing_email(),
			'days_ago'                 => $days_ago,
			'eligible_for_withdrawal'  => $days_ago <= $withdrawal,
			'withdrawal_blocked'       => $block_reason !== '',
			'withdrawal_block_reason'  => $block_reason,
			'withdrawal_open'          => SellAI_Returns_Withdrawal::is_open( $order ),
			'complaint_open'           => in_array( 'wc-' . $order->get_status(), self::complaint_statuses(), true ),
			'products'                 => [],
		];

		foreach ( $order->get_items() as $item_id => $item ) {
			$product = self::format_order_item( $order, $item, (int) $item_id );

			$product['withdrawable_qty'] = $withdrawable[ (int) $item_id ] ?? 0;
			$product['exemption']        = $item instanceof WC_Order_Item_Product ? SellAI_Returns_Withdrawal::item_exemption( $item ) : '';

			$order_data['products'][] = $product;
		}

		return $order_data;
	}

	/**
	 * Order date as shown to the customer (site date format).
	 */
	private static function order_date( WC_Order $order ): string {
		$created = $order->get_date_created();
		return $created ? $created->date_i18n( (string) get_option( 'date_format', 'd.m.Y' ) ) : '';
	}

	/**
	 * Merchant's legal response deadline: 14 days from submission (UTC).
	 */
	private static function legal_deadline(): string {
		return ( new DateTimeImmutable( '+14 days', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );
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
	 * Count a code request or order lookup from the client IP; true once it exceeds 20 per hour.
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
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only preselection from a link; the key is verified server-side in handle_key_session().
		$preselect_order_id = absint( $_GET['order_id'] ?? 0 );
		$order_key          = SellAI_Returns_Form_Validator::sanitize_order_key( sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) ) );
		// phpcs:enable
		$withdrawal_enabled = SellAI_Returns_Withdrawal::is_enabled();
		?>
		<div class="sar-wizard" id="sar-wizard"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>"
			data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			<?php if ( $preselect_order_id > 0 ) : ?>data-preselect-order="<?php echo absint( $preselect_order_id ); ?>"<?php endif; ?>
			<?php if ( $preselect_order_id > 0 && $order_key !== '' ) : ?>data-order-key="<?php echo esc_attr( $order_key ); ?>"<?php endif; ?>>

			<div class="sar-wizard-intro">
				<h2 class="sar-wizard-title"><?php esc_html_e( 'Zgłoś zwrot lub reklamację', 'sell-ai-returns' ); ?></h2>
				<p class="sar-wizard-lead"><?php esc_html_e( 'Wypełnij krótki formularz — zajmie Ci to około 3 minut. Otrzymasz potwierdzenie na e-mail i będziesz mógł śledzić status zgłoszenia.', 'sell-ai-returns' ); ?></p>
			</div>

			<?php /* ── Progress indicator (4 steps for a complaint, the first 2 for withdrawal) ── */ ?>
			<div class="sar-progress" id="sar-progress" aria-label="<?php esc_attr_e( 'Postęp formularza', 'sell-ai-returns' ); ?>">
				<?php for ( $s = 1; $s <= 4; $s++ ) : ?>
					<div class="sar-step-dot<?php echo $s === 1 ? ' sar-step-dot--active' : ''; ?>" data-step="<?php echo (int) $s; ?>"><?php echo (int) $s; ?></div>
					<?php if ( $s < 4 ) : ?><div class="sar-step-line" data-after="<?php echo (int) $s; ?>"></div><?php endif; ?>
				<?php endfor; ?>
				<span class="sar-step-caption" id="sar-step-caption"></span>
			</div>

			<?php if ( $withdrawal_enabled ) : ?>
				<p class="sar-mode-switch" id="sar-mode-switch" hidden>
					<button type="button" class="sar-btn-link" data-mode="complaint"><?php esc_html_e( 'Zamiast tego złóż reklamację', 'sell-ai-returns' ); ?></button>
				</p>

				<?php /* ═══════ Wybór: odstąpienie czy reklamacja ═══════ */ ?>
				<div class="sar-pane" id="sar-pane-mode" hidden>
					<h3 class="sar-mode-heading"><?php esc_html_e( 'Czego dotyczy Twoje zgłoszenie?', 'sell-ai-returns' ); ?></h3>
					<div class="sar-mode-choice">
						<button type="button" class="sar-mode-tile" data-mode="withdrawal">
							<span class="sar-mode-tile-title"><?php esc_html_e( 'Odstąpienie od umowy', 'sell-ai-returns' ); ?></span>
							<span class="sar-mode-tile-desc"><?php esc_html_e( 'Rezygnuję z zakupu — bez podawania przyczyny.', 'sell-ai-returns' ); ?></span>
						</button>
						<button type="button" class="sar-mode-tile" data-mode="complaint">
							<span class="sar-mode-tile-title"><?php esc_html_e( 'Reklamacja lub inny problem', 'sell-ai-returns' ); ?></span>
							<span class="sar-mode-tile-desc"><?php esc_html_e( 'Wada, uszkodzenie, pomyłka, brakujące elementy…', 'sell-ai-returns' ); ?></span>
						</button>
					</div>
				</div>
			<?php endif; ?>

			<?php /* ═══════ KROK 1: Weryfikacja ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-1">

				<?php /* Loading an account or order-key session */ ?>
				<div id="sar-phase-loading" hidden>
					<div class="sar-card sar-card--loading">
						<span class="sar-btn-spinner" aria-hidden="true"></span>
						<?php esc_html_e( 'Wczytywanie zamówienia…', 'sell-ai-returns' ); ?>
					</div>
				</div>

				<?php if ( $withdrawal_enabled && ! SellAI_Returns_Withdrawal::guest_code_required() ) : ?>
					<?php /* Order number + billing email (withdrawal) */ ?>
					<div id="sar-phase-lookup" hidden>
						<div class="sar-card">
							<h3><?php esc_html_e( 'Znajdź swoje zamówienie', 'sell-ai-returns' ); ?></h3>
							<p class="sar-card-help"><?php esc_html_e( 'Podaj numer zamówienia i adres e-mail, na który zostało złożone.', 'sell-ai-returns' ); ?></p>
							<div class="sar-field">
								<label for="sar-lookup-number"><?php esc_html_e( 'Numer zamówienia', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
								<input type="text" id="sar-lookup-number" autocomplete="off" required />
							</div>
							<div class="sar-field">
								<label for="sar-lookup-email"><?php esc_html_e( 'Adres e-mail podany w zamówieniu', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
								<input type="email" id="sar-lookup-email" autocomplete="email" required placeholder="jan@przyklad.pl" />
							</div>
						</div>
						<div class="sar-actions sar-actions--right">
							<button type="button" id="sar-btn-lookup" class="sar-btn sar-btn--primary sar-btn--large">
								<?php esc_html_e( 'Dalej →', 'sell-ai-returns' ); ?>
							</button>
						</div>
					</div>
				<?php endif; ?>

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
						<p class="sar-hint" id="sar-orders-other" hidden>
							<?php esc_html_e( 'Nie ma tu Twojego zamówienia?', 'sell-ai-returns' ); ?>
							<button type="button" id="sar-btn-other-order" class="sar-btn-link"><?php esc_html_e( 'Wyszukaj je inaczej', 'sell-ai-returns' ); ?></button>
						</p>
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

			<?php if ( $withdrawal_enabled ) : ?>
				<?php /* ═══════ Odstąpienie: oświadczenie ═══════ */ ?>
				<div class="sar-pane" id="sar-pane-withdraw" hidden>

					<div id="sar-withdraw-closed" hidden>
						<div class="sar-card">
							<div class="sar-alert sar-alert--warning">
								<span aria-hidden="true">⚠️</span>
								<div><?php esc_html_e( 'Dla tego zamówienia odstąpienie od umowy nie jest już dostępne.', 'sell-ai-returns' ); ?></div>
							</div>
						</div>
						<div class="sar-actions">
							<button type="button" class="sar-btn sar-btn--secondary sar-btn--large sar-btn-back-to-orders">
								← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
							</button>
							<button type="button" class="sar-btn sar-btn--primary sar-btn--large" data-mode="complaint">
								<?php esc_html_e( 'Złóż reklamację', 'sell-ai-returns' ); ?>
							</button>
						</div>
					</div>

					<div id="sar-withdraw-form">
						<div class="sar-card">
							<h3><?php esc_html_e( 'Oświadczenie o odstąpieniu od umowy', 'sell-ai-returns' ); ?></h3>
							<p class="sar-card-help" id="sar-withdraw-order"></p>
							<div class="sar-field">
								<label for="sar-w-name"><?php esc_html_e( 'Imię i nazwisko', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
								<input type="text" id="sar-w-name" autocomplete="name" maxlength="<?php echo (int) SellAI_Returns_Form_Validator::MAX_NAME; ?>" required />
							</div>
							<div class="sar-field">
								<label for="sar-w-email"><?php esc_html_e( 'Adres e-mail do potwierdzenia', 'sell-ai-returns' ); ?> <span aria-hidden="true">*</span></label>
								<input type="email" id="sar-w-email" autocomplete="email" required />
							</div>
						</div>

						<div class="sar-card">
							<h3><?php esc_html_e( 'Produkty', 'sell-ai-returns' ); ?></h3>
							<p class="sar-card-help"><?php esc_html_e( 'Zaznacz produkty, których dotyczy odstąpienie od umowy.', 'sell-ai-returns' ); ?></p>
							<div id="sar-withdraw-items" role="group" aria-label="<?php esc_attr_e( 'Lista produktów', 'sell-ai-returns' ); ?>"></div>
						</div>

						<div class="sar-card">
							<h3><?php esc_html_e( 'Treść oświadczenia', 'sell-ai-returns' ); ?></h3>
							<p class="sar-card-help"><?php esc_html_e( 'Tak będzie brzmiało oświadczenie, które złożysz.', 'sell-ai-returns' ); ?></p>
							<div class="sar-statement-preview" id="sar-statement-preview" aria-live="polite"></div>
							<div class="sar-field">
								<label for="sar-w-notes"><?php esc_html_e( 'Uwagi', 'sell-ai-returns' ); ?> <span class="sar-optional">(<?php esc_html_e( 'opcjonalnie', 'sell-ai-returns' ); ?>)</span></label>
								<textarea id="sar-w-notes" rows="3" maxlength="<?php echo (int) SellAI_Returns_Form_Validator::MAX_NOTES; ?>"></textarea>
							</div>
						</div>

						<div class="sar-actions">
							<button type="button" class="sar-btn sar-btn--secondary sar-btn--large sar-btn-back-to-orders">
								← <?php esc_html_e( 'Wstecz', 'sell-ai-returns' ); ?>
							</button>
							<button type="button" id="sar-btn-withdraw" class="sar-btn sar-btn--primary sar-btn--large" disabled>
								<?php esc_html_e( 'Potwierdź odstąpienie', 'sell-ai-returns' ); ?>
							</button>
						</div>
					</div>

				</div><?php /* end pane-withdraw */ ?>
			<?php endif; ?>

			<?php /* ═══════ Ekran sukcesu ═══════ */ ?>
			<div class="sar-pane" id="sar-pane-success" hidden>
				<div class="sar-card sar-card--success">
					<div class="sar-success-icon" aria-hidden="true">✓</div>
					<h3 id="sar-success-title"><?php esc_html_e( 'Zgłoszenie wysłane!', 'sell-ai-returns' ); ?></h3>
					<p id="sar-success-msg"></p>
					<div class="sar-success-details" id="sar-success-details" hidden></div>
				</div>
			</div>

			<?php /* ── Global message area ── */ ?>
			<div id="sar-global-msg" aria-live="polite"></div>

		</div><?php /* end .sar-wizard */
	}
}
