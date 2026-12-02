<?php
/**
 * General plugin settings page.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAI_Returns_Settings {

	const OPTION_KEY   = 'sellai_returns_settings';
	const PAGE_SLUG    = 'sellai-returns-settings';
	const NONCE_ACTION = 'sellai_returns_save_settings';

	public static function init(): void {
		add_action( 'admin_menu',                              [ __CLASS__, 'register_menu' ] );
		add_action( 'admin_post_sellai_returns_save_settings', [ __CLASS__, 'handle_save' ] );
		add_action( 'wp_ajax_sellai_returns_email_preview',    [ __CLASS__, 'ajax_email_preview' ] );
	}

	public static function register_menu(): void {
		add_submenu_page(
			'sellai-returns',
			__( 'Ustawienia', 'sell-ai-returns' ),
			__( 'Ustawienia', 'sell-ai-returns' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		// phpcs:disable WordPress.Security.NonceVerification
		$tab     = sanitize_key( wp_unslash( $_POST['tab'] ?? 'email' ) );
		$current = (array) get_option( self::OPTION_KEY, [] );

		switch ( $tab ) {
			case 'email':
				$current['email_accent_color'] = sanitize_hex_color( wp_unslash( $_POST['email_accent_color'] ?? '' ) );
				$current['email_header_title'] = sanitize_text_field( wp_unslash( $_POST['email_header_title'] ?? '' ) );
				$current['email_footer_text']  = sanitize_text_field( wp_unslash( $_POST['email_footer_text'] ?? '' ) );
				$current['merchant_email']     = sanitize_email( wp_unslash( $_POST['merchant_email'] ?? '' ) );
				break;

			case 'wyglad':
				$current['form_accent_color']        = sanitize_hex_color( wp_unslash( $_POST['form_accent_color'] ?? '' ) );
				$current['returns_page_id']          = absint( $_POST['returns_page_id'] ?? 0 );
				$current['delete_data_on_uninstall'] = ! empty( $_POST['delete_data_on_uninstall'] ) ? '1' : '0';
				break;

			case 'numeracja':
				$prefix = strtoupper( preg_replace( '/[^A-Z0-9\-_]/i', '', sanitize_text_field( wp_unslash( $_POST['number_prefix'] ?? '' ) ) ) );
				$current['number_prefix']       = $prefix ?: 'ZWR';
				$current['number_include_year'] = ! empty( $_POST['number_include_year'] ) ? '1' : '0';
				$current['number_separator']    = substr( sanitize_text_field( wp_unslash( $_POST['number_separator'] ?? '-' ) ), 0, 3 ) ?: '-';
				$current['number_padding']      = (string) max( 1, min( 10, absint( $_POST['number_padding'] ?? 6 ) ) );
				break;

			case 'prawne':
				$current['withdrawal_detect_virtual'] = ! empty( $_POST['withdrawal_detect_virtual'] ) ? '1' : '0';
				$raw_cats = isset( $_POST['withdrawal_exempt_categories'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['withdrawal_exempt_categories'] ) ) : [];
				$current['withdrawal_exempt_categories'] = $raw_cats;
				$raw_tags = isset( $_POST['withdrawal_exempt_tags'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['withdrawal_exempt_tags'] ) ) : [];
				$current['withdrawal_exempt_tags'] = $raw_tags;

				$current['withdrawal_enabled']             = ! empty( $_POST['withdrawal_enabled'] ) ? '1' : '0';
				$current['withdrawal_account_buttons']     = ! empty( $_POST['withdrawal_account_buttons'] ) ? '1' : '0';
				$current['withdrawal_email_link']          = ! empty( $_POST['withdrawal_email_link'] ) ? '1' : '0';
				$current['withdrawal_guest_code']          = ! empty( $_POST['withdrawal_guest_code'] ) ? '1' : '0';
				$current['withdrawal_window_days']         = (string) max(
					SellAI_Returns_Withdrawal::MIN_WINDOW_DAYS,
					min( SellAI_Returns_Withdrawal::MAX_WINDOW_DAYS, absint( $_POST['withdrawal_window_days'] ?? SellAI_Returns_Withdrawal::DEFAULT_WINDOW_DAYS ) )
				);
				$current['withdrawal_button_label']        = mb_substr( sanitize_text_field( wp_unslash( $_POST['withdrawal_button_label'] ?? '' ) ), 0, 80 );
				$current['withdrawal_return_instructions'] = sanitize_textarea_field( wp_unslash( $_POST['withdrawal_return_instructions'] ?? '' ) );
				break;

			case 'zwroty-srodkow':
				$mode = sanitize_key( wp_unslash( $_POST['refund_mode'] ?? 'off' ) );
				$current['refund_mode'] = in_array( $mode, [ 'off', 'manual', 'auto' ], true ) ? $mode : 'off';
				$auto_status = sanitize_key( wp_unslash( $_POST['refund_auto_status'] ?? '' ) );
				$current['refund_auto_status']    = in_array( $auto_status, SellAI_Returns_Refunds::auto_statuses(), true ) ? $auto_status : SellAI_Returns_Request::STATUS_ACCEPTED;
				$current['refund_restock']        = ! empty( $_POST['refund_restock'] ) ? '1' : '0';
				$current['refund_amount']         = ! empty( $_POST['refund_amount'] ) ? '1' : '0';
				$current['refund_auto_from_base'] = ! empty( $_POST['refund_auto_from_base'] ) ? '1' : '0';
				$raw_reasons = isset( $_POST['refund_restock_reasons'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['refund_restock_reasons'] ) ) : [];
				$current['refund_restock_reasons'] = array_values( array_intersect( $raw_reasons, SellAI_Returns_Form_Validator::VALID_REASONS ) );
				break;

		}
		// phpcs:enable

		/**
		 * Let Pro persist its own settings-tab fields (e.g. Base. integration).
		 *
		 * @param array<string,mixed> $current Settings about to be saved.
		 * @param string              $tab     Active tab slug.
		 */
		$current = (array) apply_filters( 'sellai_returns_settings_save', $current, $tab );

		update_option( self::OPTION_KEY, $current );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=' . $tab . '&saved=1' ) );
		exit;
	}

	public static function ajax_email_preview(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ), '', [ 'response' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview
		$type   = sanitize_key( wp_unslash( $_GET['type'] ?? 'customer' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview
		$color  = sanitize_hex_color( wp_unslash( $_GET['color'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview
		$title  = sanitize_text_field( wp_unslash( $_GET['title'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview
		$footer = sanitize_text_field( wp_unslash( $_GET['footer'] ?? '' ) );

		$mock                 = new SellAI_Returns_Request();
		$mock->id             = 42;
		$mock->order_id       = 1001;
		$mock->customer_name  = 'Jan Kowalski';
		$mock->customer_email = 'jan@example.com';
		$mock->deadline_at    = new DateTimeImmutable( '+14 days', new DateTimeZone( 'UTC' ) );

		if ( in_array( $type, [ 'withdrawal', 'withdrawal_merchant' ], true ) ) {
			$products = [
				[ 'name' => __( 'Kurtka przeciwdeszczowa, rozmiar M', 'sell-ai-returns' ), 'qty_selected' => 1 ],
				[ 'name' => __( 'Czapka wełniana', 'sell-ai-returns' ), 'qty_selected' => 2 ],
			];
			$mock->request_type  = SellAI_Returns_Request::TYPE_RETURN;
			$mock->legal_basis   = SellAI_Returns_Request::BASIS_WITHDRAWAL;
			$mock->products_json = (string) wp_json_encode( $products );
			$mock->description   = SellAI_Returns_Form::withdrawal_statement( $mock->customer_name, $products, '1001', wp_date( 'd.m.Y', strtotime( '-7 days' ) ) );
		} else {
			$mock->request_type = SellAI_Returns_Request::TYPE_COMPLAINT;
			$mock->legal_basis  = SellAI_Returns_Request::BASIS_WARRANTY;
			$mock->description  = __( 'Zamek w kurtce przestał działać po tygodniu użytkowania.', 'sell-ai-returns' );
		}

		$html = SellAI_Returns_Mailer::render_email_preview( $mock, $type, $color, $title, $footer );
		header( 'Content-Type: text/html; charset=UTF-8' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $html;
		exit;
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification
		$tab   = sanitize_key( wp_unslash( $_GET['tab'] ?? 'email' ) );
		$saved = ! empty( $_GET['saved'] );
		// phpcs:enable

		$s = (array) get_option( self::OPTION_KEY, [] );

		$email_accent_color = $s['email_accent_color'] ?? '#D4855E';
		$email_header_title = $s['email_header_title'] ?? '';
		$email_footer_text  = $s['email_footer_text']  ?? '';
		$merchant_email     = $s['merchant_email']     ?? '';
		$form_accent_color  = $s['form_accent_color']  ?? '#D4855E';
		$returns_page_id    = (int) ( $s['returns_page_id'] ?? 0 );
		$number_prefix      = $s['number_prefix']      ?? 'ZWR';
		$number_include_year = ( $s['number_include_year'] ?? '1' ) === '1';
		$number_separator   = $s['number_separator']   ?? '-';
		$number_padding     = (int) ( $s['number_padding'] ?? 6 );

		$withdrawal_detect_virtual    = ( $s['withdrawal_detect_virtual'] ?? '1' ) === '1';
		$withdrawal_exempt_categories = array_map( 'intval', (array) ( $s['withdrawal_exempt_categories'] ?? [] ) );
		$withdrawal_exempt_tags       = array_map( 'intval', (array) ( $s['withdrawal_exempt_tags'] ?? [] ) );

		$withdrawal_enabled             = ( $s['withdrawal_enabled'] ?? '1' ) === '1';
		$withdrawal_account_buttons     = ( $s['withdrawal_account_buttons'] ?? '1' ) === '1';
		$withdrawal_email_link          = ( $s['withdrawal_email_link'] ?? '1' ) === '1';
		$withdrawal_guest_code          = ( $s['withdrawal_guest_code'] ?? '0' ) === '1';
		$withdrawal_window_days         = (int) ( $s['withdrawal_window_days'] ?? SellAI_Returns_Withdrawal::DEFAULT_WINDOW_DAYS );
		$withdrawal_button_label        = (string) ( $s['withdrawal_button_label'] ?? '' );
		$withdrawal_return_instructions = (string) ( $s['withdrawal_return_instructions'] ?? '' );

		$delete_data_on_uninstall = ( $s['delete_data_on_uninstall'] ?? '0' ) === '1';

		$tabs = [
			'email'      => __( 'Szablony e-mail', 'sell-ai-returns' ),
			'wyglad'     => __( 'Wygląd formularza', 'sell-ai-returns' ),
			'numeracja'  => __( 'Numeracja zgłoszeń', 'sell-ai-returns' ),
			'prawne'     => __( 'Prawo konsumenckie', 'sell-ai-returns' ),
			'zwroty-srodkow' => __( 'Zwrot środków i stany', 'sell-ai-returns' ),
			'licencja'   => __( 'Licencja Pro', 'sell-ai-returns' ),
		];

		/**
		 * Filter the settings tabs. Pro adds 'integracje' (Base.) here.
		 *
		 * @param array<string,string> $tabs slug => label
		 */
		$tabs = (array) apply_filters( 'sellai_returns_admin_settings_tabs', $tabs );

		$preview_urls = [];
		foreach ( [ 'customer', 'merchant', 'withdrawal', 'withdrawal_merchant' ] as $preview_type ) {
			$preview_urls[ $preview_type ] = add_query_arg( [
				'action' => 'sellai_returns_email_preview',
				'type'   => $preview_type,
				'color'  => rawurlencode( $email_accent_color ),
				'title'  => rawurlencode( $email_header_title ),
				'footer' => rawurlencode( $email_footer_text ),
			], admin_url( 'admin-ajax.php' ) );
		}
		?>
		<div class="wrap sellai-returns-admin-wrap">

			<div class="sa-topbar">
				<div class="sa-topbar-left">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sellai-returns' ) ); ?>" class="sa-topbar-back">
						&larr; <?php esc_html_e( 'Zgłoszenia', 'sell-ai-returns' ); ?>
					</a>
					<h1><?php esc_html_e( 'Ustawienia', 'sell-ai-returns' ); ?></h1>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Ustawienia zapisane.', 'sell-ai-returns' ); ?></p>
				</div>
			<?php endif; ?>

			<?php self::render_nginx_notice(); ?>

			<nav class="nav-tab-wrapper" style="margin-bottom:20px;">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=' . $slug ) ); ?>"
					   class="nav-tab<?php echo $tab === $slug ? ' nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( $tab === 'licencja' ) : ?>

				<?php if ( class_exists( 'SellAI_Returns_License_Admin' ) ) : ?>
					<?php SellAI_Returns_License_Admin::render_tab_content(); ?>
				<?php else : ?>
					<?php
					$pro_installed = SellAI_Returns_Pro_Detector::is_installed();
					$pro_active    = $pro_installed && SellAI_Returns_Pro_Detector::is_active();
					$license_url   = (string) apply_filters( 'sellai_returns_license_page_url', admin_url( 'admin.php?page=sellai-returns-license' ) );
					$shop_url      = 'https://trysellai.com/zwroty-reklamacje-woocommerce';
					?>
					<div class="sa-card" style="max-width:620px;">
						<h2><?php esc_html_e( 'Status Sell.AI Returns Pro', 'sell-ai-returns' ); ?></h2>
						<div class="sellai-pro-status-row">
							<div class="sellai-pro-status-icon <?php echo $pro_installed ? 'sellai-pro-status-icon--ok' : 'sellai-pro-status-icon--off'; ?>">
								<?php echo $pro_installed ? '✓' : '○'; ?>
							</div>
							<div>
								<strong><?php esc_html_e( 'Wtyczka Pro', 'sell-ai-returns' ); ?></strong><br>
								<span style="font-size:12px;color:#777;"><?php echo $pro_installed ? esc_html__( 'Sell.AI Returns Pro jest zainstalowana i aktywna.', 'sell-ai-returns' ) : esc_html__( 'Sell.AI Returns Pro nie jest zainstalowana.', 'sell-ai-returns' ); ?></span>
							</div>
						</div>
						<div class="sellai-pro-status-row">
							<div class="sellai-pro-status-icon <?php echo $pro_active ? 'sellai-pro-status-icon--ok' : ( $pro_installed ? 'sellai-pro-status-icon--warn' : 'sellai-pro-status-icon--off' ); ?>">
								<?php echo $pro_active ? '✓' : ( $pro_installed ? '!' : '○' ); ?>
							</div>
							<div>
								<strong><?php esc_html_e( 'Licencja', 'sell-ai-returns' ); ?></strong><br>
								<span style="font-size:12px;color:#777;">
									<?php
									if ( $pro_active ) {
										esc_html_e( 'Licencja aktywna — wszystkie funkcje Pro odblokowane.', 'sell-ai-returns' );
									} elseif ( $pro_installed ) {
										esc_html_e( 'Wtyczka Pro zainstalowana, ale licencja nie jest aktywna.', 'sell-ai-returns' );
									} else {
										esc_html_e( 'Brak wtyczki Pro — licencja nie dotyczy.', 'sell-ai-returns' );
									}
									?>
								</span>
							</div>
						</div>
						<?php if ( ! $pro_installed ) : ?>
							<div style="margin-top:20px;">
								<p style="font-size:13px;color:#555;margin-bottom:6px;"><strong><?php esc_html_e( 'Funkcje Pro:', 'sell-ai-returns' ); ?></strong></p>
								<ul style="font-size:13px;color:#555;margin:0 0 16px 18px;line-height:1.7;">
									<li><?php esc_html_e( 'Analiza AI zgłoszeń — typ, ryzyko nadużycia, wstępna ocena prawna i rekomendacja', 'sell-ai-returns' ); ?></li>
									<li><?php esc_html_e( 'Projekty odpowiedzi e-mail do klienta przygotowane przez AI', 'sell-ai-returns' ); ?></li>
									<li><?php esc_html_e( 'Wybór dostawcy AI: OpenAI lub Anthropic', 'sell-ai-returns' ); ?></li>
									<li><?php esc_html_e( 'Dwukierunkowa integracja z Base.', 'sell-ai-returns' ); ?></li>
								</ul>
								<a href="<?php echo esc_url( $shop_url ); ?>" target="_blank" rel="noopener noreferrer" class="sa-btn sa-btn--primary">
									<?php esc_html_e( 'Kup Sell.AI Returns Pro →', 'sell-ai-returns' ); ?>
								</a>
							</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>

			<?php else : ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sellai_returns_save_settings">
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>

				<?php if ( $tab === 'email' ) : ?>

				<div style="display:grid;grid-template-columns:1fr 340px;gap:20px;align-items:start;">
					<div>
						<div class="sa-card">
							<h2><?php esc_html_e( 'Identyfikacja sklepu w e-mailach', 'sell-ai-returns' ); ?></h2>
							<table class="form-table">
								<tr>
									<th scope="row"><label for="email_header_title"><?php esc_html_e( 'Nazwa sklepu w nagłówku', 'sell-ai-returns' ); ?></label></th>
									<td>
										<input type="text" id="email_header_title" name="email_header_title" value="<?php echo esc_attr( $email_header_title ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
										<p class="description"><?php esc_html_e( 'Puste = używa nazwy strony WordPress.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="email_footer_text"><?php esc_html_e( 'Tekst stopki', 'sell-ai-returns' ); ?></label></th>
									<td>
										<input type="text" id="email_footer_text" name="email_footer_text" value="<?php echo esc_attr( $email_footer_text ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) . ' — ' . get_bloginfo( 'url' ) ); ?>">
										<p class="description"><?php esc_html_e( 'Puste = nazwa sklepu + adres strony.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="merchant_email"><?php esc_html_e( 'E-mail do powiadomień', 'sell-ai-returns' ); ?></label></th>
									<td>
										<input type="email" id="merchant_email" name="merchant_email" value="<?php echo esc_attr( $merchant_email ); ?>" class="regular-text" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
										<p class="description"><?php esc_html_e( 'Adres, na który trafiają powiadomienia o nowych zgłoszeniach. Puste = adres administratora.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
							</table>
						</div>
						<div class="sa-card">
							<h2><?php esc_html_e( 'Kolor akcentu e-maili', 'sell-ai-returns' ); ?></h2>
							<table class="form-table">
								<tr>
									<th scope="row"><label for="email_accent_color"><?php esc_html_e( 'Kolor nagłówka', 'sell-ai-returns' ); ?></label></th>
									<td>
										<div style="display:flex;align-items:center;gap:10px;">
											<input type="color" id="email_accent_color" name="email_accent_color" value="<?php echo esc_attr( $email_accent_color ); ?>" style="width:48px;height:36px;padding:2px;border:1px solid #ccc;border-radius:4px;cursor:pointer;">
											<code id="email-color-code"><?php echo esc_html( $email_accent_color ); ?></code>
										</div>
										<p class="description"><?php esc_html_e( 'Kolor tła nagłówka w e-mailach transakcyjnych.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
							</table>
						</div>
					</div>
					<div>
						<div class="sa-card" style="padding:0;overflow:hidden;">
							<div style="padding:12px 16px;border-bottom:1px solid #e0e0e0;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.4px;color:#888;"><?php esc_html_e( 'Podgląd nagłówka', 'sell-ai-returns' ); ?></div>
							<div id="email-preview-header" style="background:<?php echo esc_attr( $email_accent_color ); ?>;padding:20px 24px;">
								<div id="email-preview-title" style="color:#fff;font-size:17px;font-weight:700;font-family:Arial,sans-serif;"><?php echo esc_html( $email_header_title ?: get_bloginfo( 'name' ) ); ?></div>
							</div>
							<div style="padding:16px 24px;background:#fff;font-size:13px;color:#555;font-family:Arial,sans-serif;line-height:1.5;"><?php esc_html_e( 'Dziękujemy — otrzymaliśmy Twoje zgłoszenie…', 'sell-ai-returns' ); ?></div>
							<div id="email-preview-footer" style="background:#f9f9f9;padding:10px 24px;text-align:center;border-top:1px solid #eee;">
								<div id="email-preview-footer-text" style="color:#aaa;font-size:11px;font-family:Arial,sans-serif;"><?php echo esc_html( $email_footer_text ?: get_bloginfo( 'name' ) . ' — ' . get_bloginfo( 'url' ) ); ?></div>
							</div>
						</div>
						<div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
							<a id="preview-customer-btn" data-preview-type="customer" href="<?php echo esc_url( $preview_urls['customer'] ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd e-mail klienta', 'sell-ai-returns' ); ?> ↗</a>
							<a id="preview-merchant-btn" data-preview-type="merchant" href="<?php echo esc_url( $preview_urls['merchant'] ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd powiadomienia', 'sell-ai-returns' ); ?> ↗</a>
							<a data-preview-type="withdrawal" href="<?php echo esc_url( $preview_urls['withdrawal'] ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd: potwierdzenie odstąpienia', 'sell-ai-returns' ); ?> ↗</a>
							<a data-preview-type="withdrawal_merchant" href="<?php echo esc_url( $preview_urls['withdrawal_merchant'] ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd: powiadomienie o odstąpieniu', 'sell-ai-returns' ); ?> ↗</a>
						</div>
					</div>
				</div>

				<?php elseif ( $tab === 'wyglad' ) : ?>

				<div style="display:grid;grid-template-columns:1fr 300px;gap:20px;align-items:start;">
					<div>
						<div class="sa-card">
							<h2><?php esc_html_e( 'Kolor akcentu formularza', 'sell-ai-returns' ); ?></h2>
							<p style="font-size:13px;color:#666;margin-bottom:20px;"><?php esc_html_e( 'Główny kolor przycisków, ramek zaznaczenia i akcentów w formularzu zgłoszenia na stronie sklepu.', 'sell-ai-returns' ); ?></p>
							<table class="form-table">
								<tr>
									<th scope="row"><label for="form_accent_color"><?php esc_html_e( 'Kolor główny', 'sell-ai-returns' ); ?></label></th>
									<td>
										<div style="display:flex;align-items:center;gap:10px;">
											<input type="color" id="form_accent_color" name="form_accent_color" value="<?php echo esc_attr( $form_accent_color ); ?>" style="width:48px;height:36px;padding:2px;border:1px solid #ccc;border-radius:4px;cursor:pointer;">
											<code id="form-color-code"><?php echo esc_html( $form_accent_color ); ?></code>
										</div>
									</td>
								</tr>
							</table>
						</div>

						<div class="sa-card">
							<h2><?php esc_html_e( 'Integracja z WooCommerce — Moje konto', 'sell-ai-returns' ); ?></h2>
							<p style="font-size:13px;color:#666;margin-bottom:20px;">
								<?php esc_html_e( 'Po wybraniu strony z formularzem, przycisk „Zwrót / Reklamacja” pojawi się przy zrealizowanych zamówieniach klienta (Moje konto → Zamówienia).', 'sell-ai-returns' ); ?>
							</p>
							<table class="form-table">
								<tr>
									<th scope="row"><label for="returns_page_id"><?php esc_html_e( 'Strona formularza zwrotu', 'sell-ai-returns' ); ?></label></th>
									<td>
										<select id="returns_page_id" name="returns_page_id" class="regular-text">
											<option value="0"><?php esc_html_e( '— wybierz stronę —', 'sell-ai-returns' ); ?></option>
											<?php foreach ( get_pages( [ 'post_status' => 'publish', 'sort_column' => 'post_title' ] ) as $page ) : ?>
												<option value="<?php echo (int) $page->ID; ?>" <?php selected( $returns_page_id, $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?></option>
											<?php endforeach; ?>
										</select>
										<p class="description"><?php esc_html_e( 'Strona ze shortcode [sellai_returns_form]. Puste = brak przycisku w Moim koncie.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
							</table>
						</div>

						<div class="sa-card">
							<h2><?php esc_html_e( 'Bezpieczeństwo danych', 'sell-ai-returns' ); ?></h2>
							<table class="form-table">
								<tr>
									<th scope="row"><?php esc_html_e( 'Usuń dane przy odinstalowaniu', 'sell-ai-returns' ); ?></th>
									<td>
										<label>
											<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $delete_data_on_uninstall ); ?>>
											<?php esc_html_e( 'Usuń wszystkie zgłoszenia, załączniki, tabele i ustawienia po usunięciu wtyczki', 'sell-ai-returns' ); ?>
										</label>
										<p class="description" style="color:#c0392b;"><?php esc_html_e( 'Uwaga: tej operacji nie można cofnąć. Domyślnie wyłączone — dane zostają zachowane po odinstalowaniu.', 'sell-ai-returns' ); ?></p>
									</td>
								</tr>
							</table>
						</div>
					</div>

					<div>
						<div class="sa-card" style="padding:0;overflow:hidden;">
							<div style="padding:12px 16px;border-bottom:1px solid #e0e0e0;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.4px;color:#888;"><?php esc_html_e( 'Podgląd', 'sell-ai-returns' ); ?></div>
							<div style="padding:20px;">
								<button id="form-preview-btn" type="button" style="background:<?php echo esc_attr( $form_accent_color ); ?>;color:#fff;border:none;padding:9px 20px;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;width:100%;margin-bottom:12px;"><?php esc_html_e( 'Wyślij zgłoszenie', 'sell-ai-returns' ); ?> ✓</button>
								<div style="height:4px;border-radius:4px;background:#e5e7eb;overflow:hidden;margin-bottom:12px;"><div id="form-preview-bar" style="height:4px;width:50%;background:<?php echo esc_attr( $form_accent_color ); ?>;transition:background .2s;"></div></div>
								<label style="display:flex;align-items:center;gap:8px;padding:10px 12px;border:2px solid <?php echo esc_attr( $form_accent_color ); ?>;border-radius:6px;font-size:13px;background:<?php echo esc_attr( self::hex_tint( $form_accent_color, 0.08 ) ); ?>;">
									<input id="form-preview-radio" type="radio" checked style="accent-color:<?php echo esc_attr( $form_accent_color ); ?>;">
									<?php esc_html_e( 'Zaznaczone pole', 'sell-ai-returns' ); ?>
								</label>
							</div>
						</div>
					</div>
				</div>

				<?php elseif ( $tab === 'numeracja' ) : ?>

				<div class="sa-card">
					<h2><?php esc_html_e( 'Format numeru zgłoszenia', 'sell-ai-returns' ); ?></h2>
					<p style="font-size:13px;color:#666;margin-bottom:20px;"><?php esc_html_e( 'Numer pojawia się w e-mailach, panelu admina oraz u klientów. Zmiana formatu nie wpływa na stare zgłoszenia.', 'sell-ai-returns' ); ?></p>
					<table class="form-table">
						<tr>
							<th scope="row"><label for="number_prefix"><?php esc_html_e( 'Prefiks', 'sell-ai-returns' ); ?></label></th>
							<td><input type="text" id="number_prefix" name="number_prefix" value="<?php echo esc_attr( $number_prefix ); ?>" class="small-text" maxlength="10" placeholder="ZWR"><p class="description"><?php esc_html_e( 'Tylko litery, cyfry, myślnik, podkreślenie. Maks. 10 znaków.', 'sell-ai-returns' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="number_separator"><?php esc_html_e( 'Separator', 'sell-ai-returns' ); ?></label></th>
							<td><input type="text" id="number_separator" name="number_separator" value="<?php echo esc_attr( $number_separator ); ?>" style="width:50px;" maxlength="3" placeholder="-"></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Rok w numerze', 'sell-ai-returns' ); ?></th>
							<td><label><input type="checkbox" id="number_include_year" name="number_include_year" value="1" <?php checked( $number_include_year ); ?>><?php esc_html_e( 'Dodaj rok (np. ZWR-2025-000001)', 'sell-ai-returns' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="number_padding"><?php esc_html_e( 'Długość numeru (zera wiodące)', 'sell-ai-returns' ); ?></label></th>
							<td><input type="number" id="number_padding" name="number_padding" value="<?php echo (int) $number_padding; ?>" min="1" max="10" style="width:60px;"><p class="description"><?php esc_html_e( 'Liczba cyfr ID (wypełnianych zerami). Np. 6 → 000042.', 'sell-ai-returns' ); ?></p></td>
						</tr>
					</table>
					<div style="margin-top:16px;padding:14px 18px;background:#f6f7f7;border-radius:6px;border:1px solid #e0e0e0;">
						<div style="font-size:12px;color:#888;margin-bottom:6px;"><?php esc_html_e( 'Podgląd formatu:', 'sell-ai-returns' ); ?></div>
						<div id="number-preview" style="font-family:monospace;font-size:20px;font-weight:700;color:#374151;"></div>
					</div>
				</div>

				<?php elseif ( $tab === 'prawne' ) : ?>

				<div class="sa-card">
					<h2><?php esc_html_e( 'Odstąpienie od umowy', 'sell-ai-returns' ); ?></h2>
					<p style="font-size:13px;color:#666;margin-bottom:20px;"><?php esc_html_e( 'Klient może odstąpić od umowy online, bez podawania przyczyny: wybiera produkty i potwierdza oświadczenie, a wtyczka od razu wysyła mu potwierdzenie z datą i godziną. Odstąpienia trafiają na tę samą listę zgłoszeń co reklamacje.', 'sell-ai-returns' ); ?></p>
					<?php if ( $returns_page_id <= 0 ) : ?>
						<div class="notice notice-warning inline" style="margin:0 0 16px;"><p>
							<?php esc_html_e( 'Najpierw wybierz stronę z formularzem zgłoszeń — bez niej przyciski i linki nie będą wyświetlane.', 'sell-ai-returns' ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=wyglad' ) ); ?>"><?php esc_html_e( 'Przejdź do ustawień wyglądu formularza →', 'sell-ai-returns' ); ?></a>
						</p></div>
					<?php endif; ?>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Funkcja odstąpienia', 'sell-ai-returns' ); ?></th>
							<td><label><input type="checkbox" name="withdrawal_enabled" value="1" <?php checked( $withdrawal_enabled ); ?>><?php esc_html_e( 'Włącz odstąpienie od umowy online', 'sell-ai-returns' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="withdrawal_button_label"><?php esc_html_e( 'Napis przycisku', 'sell-ai-returns' ); ?></label></th>
							<td>
								<input type="text" id="withdrawal_button_label" name="withdrawal_button_label" value="<?php echo esc_attr( $withdrawal_button_label ); ?>" class="regular-text" maxlength="80" placeholder="<?php echo esc_attr( SellAI_Returns_Withdrawal::default_button_label() ); ?>">
								<p class="description"><?php esc_html_e( 'Zostaw puste, aby użyć domyślnego napisu. Przepisy wymagają, by przycisk jednoznacznie wskazywał odstąpienie od umowy — zmieniaj go ostrożnie.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Gdzie pokazywać', 'sell-ai-returns' ); ?></th>
							<td>
								<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="withdrawal_account_buttons" value="1" <?php checked( $withdrawal_account_buttons ); ?>><?php esc_html_e( 'Przycisk przy zamówieniach w Moim koncie', 'sell-ai-returns' ); ?></label>
								<label style="display:block;"><input type="checkbox" name="withdrawal_email_link" value="1" <?php checked( $withdrawal_email_link ); ?>><?php esc_html_e( 'Link w e-mailach do klienta i na stronie podziękowania za zamówienie', 'sell-ai-returns' ); ?></label>
								<p class="description"><?php esc_html_e( 'Link z e-maila otwiera formularz od razu dla danego zamówienia — również klientom bez konta.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="withdrawal_window_days"><?php esc_html_e( 'Jak długo pokazywać przycisk', 'sell-ai-returns' ); ?></label></th>
							<td>
								<input type="number" id="withdrawal_window_days" name="withdrawal_window_days" value="<?php echo (int) $withdrawal_window_days; ?>" min="<?php echo (int) SellAI_Returns_Withdrawal::MIN_WINDOW_DAYS; ?>" max="<?php echo (int) SellAI_Returns_Withdrawal::MAX_WINDOW_DAYS; ?>" style="width:70px;">
								<?php esc_html_e( 'dni po zmianie statusu na „Zrealizowane”', 'sell-ai-returns' ); ?>
								<p class="description"><?php esc_html_e( 'Przed zrealizowaniem zamówienia przycisk jest dostępny zawsze. WooCommerce nie zna daty doręczenia, a ustawowe 14 dni liczy się od doręczenia — dlatego domyślnie 30 dni, z zapasem na czas dostawy.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Klienci bez konta', 'sell-ai-returns' ); ?></th>
							<td>
								<label><input type="checkbox" name="withdrawal_guest_code" value="1" <?php checked( $withdrawal_guest_code ); ?>><?php esc_html_e( 'Wymagaj kodu z e-maila, gdy klient wpisuje numer zamówienia ręcznie', 'sell-ai-returns' ); ?></label>
								<p class="description"><?php esc_html_e( 'Domyślnie wystarczy numer zamówienia i adres e-mail z zamówienia. Klienci otwierający link z e-maila nigdy nie muszą podawać kodu.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="withdrawal_return_instructions"><?php esc_html_e( 'Instrukcja odesłania towaru', 'sell-ai-returns' ); ?></label></th>
							<td>
								<textarea id="withdrawal_return_instructions" name="withdrawal_return_instructions" rows="5" class="large-text" placeholder="<?php esc_attr_e( 'Np. adres do odesłania, kto ponosi koszt przesyłki, termin 14 dni na odesłanie towaru.', 'sell-ai-returns' ); ?>"><?php echo esc_textarea( $withdrawal_return_instructions ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Pokazywana klientowi po złożeniu oświadczenia i w e-mailu z potwierdzeniem.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="sa-card">
					<h2><?php esc_html_e( 'Wyjątki od prawa odstąpienia (art. 38 UPC)', 'sell-ai-returns' ); ?></h2>
					<p style="font-size:13px;color:#666;margin-bottom:20px;"><?php esc_html_e( 'Dla zaznaczonych typów produktów formularz zablokuje opcję "Odstąpienie od umowy (14 dni)" i wyświetli klientowi odpowiedni komunikat. Rękojmia i inne tryby pozostają dostępne.', 'sell-ai-returns' ); ?></p>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Produkty wirtualne / cyfrowe', 'sell-ai-returns' ); ?></th>
							<td>
								<label><input type="checkbox" name="withdrawal_detect_virtual" value="1" <?php checked( $withdrawal_detect_virtual ); ?>><?php esc_html_e( 'Automatycznie blokuj odstąpienie dla produktów oznaczonych jako Wirtualny lub Pobieralny w WooCommerce', 'sell-ai-returns' ); ?></label>
								<p class="description"><?php esc_html_e( 'Art. 38 pkt 13 — treści cyfrowe niedostarczane na nośniku materialnym.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label><?php esc_html_e( 'Kategorie wyłączone z odstąpienia', 'sell-ai-returns' ); ?></label></th>
							<td>
								<?php $all_cats = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name' ] ); ?>
								<?php if ( is_array( $all_cats ) && ! empty( $all_cats ) ) : ?>
									<div style="max-height:200px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:8px 12px;background:#fff;">
										<?php foreach ( $all_cats as $cat ) : ?>
											<label style="display:block;padding:3px 0;font-size:13px;"><input type="checkbox" name="withdrawal_exempt_categories[]" value="<?php echo (int) $cat->term_id; ?>" <?php checked( in_array( (int) $cat->term_id, $withdrawal_exempt_categories, true ) ); ?>><?php echo esc_html( $cat->name ); ?></label>
										<?php endforeach; ?>
									</div>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Brak kategorii produktów w sklepie.', 'sell-ai-returns' ); ?></p>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'Art. 38 pkt 3 — produkty niestandardowe, wytworzone wg specyfikacji lub spersonalizowane.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label><?php esc_html_e( 'Tagi wyłączone z odstąpienia', 'sell-ai-returns' ); ?></label></th>
							<td>
								<?php $all_tags = get_terms( [ 'taxonomy' => 'product_tag', 'hide_empty' => false, 'orderby' => 'name' ] ); ?>
								<?php if ( is_array( $all_tags ) && ! empty( $all_tags ) ) : ?>
									<div style="max-height:200px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:8px 12px;background:#fff;">
										<?php foreach ( $all_tags as $tag ) : ?>
											<label style="display:block;padding:3px 0;font-size:13px;"><input type="checkbox" name="withdrawal_exempt_tags[]" value="<?php echo (int) $tag->term_id; ?>" <?php checked( in_array( (int) $tag->term_id, $withdrawal_exempt_tags, true ) ); ?>><?php echo esc_html( $tag->name ); ?></label>
										<?php endforeach; ?>
									</div>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Brak tagów produktów w sklepie.', 'sell-ai-returns' ); ?></p>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'Tagi możesz użyć dla produktów higienicznych (art. 38 pkt 5), szybko psujących się (pkt 4) itp.', 'sell-ai-returns' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<?php elseif ( $tab === 'zwroty-srodkow' ) : ?>
				<?php self::render_refunds_tab(); ?>

				<?php elseif ( $tab === 'integracje' ) : ?>
				<?php do_action( 'sellai_returns_settings_render_tab_integracje', $s ); ?>
			<?php endif; ?>

			<?php submit_button( __( 'Zapisz ustawienia', 'sell-ai-returns' ) ); ?>
			</form>

		<?php endif; ?>

		</div>
		<?php
	}

	/**
	 * Settings tab: WooCommerce refund + restock.
	 */
	private static function render_refunds_tab(): void {
		$r       = SellAI_Returns_Refunds::settings();
		$reasons = SellAI_Returns_Request_Detail::reason_labels();
		$base_on = class_exists( 'SellAI_Returns_BaseLinker' );
		?>
		<div class="sa-card">
			<h2><?php esc_html_e( 'Zwrot środków i przywracanie stanów magazynowych', 'sell-ai-returns' ); ?></h2>
			<p style="font-size:13px;color:#666;margin-bottom:20px;"><?php esc_html_e( 'Po uznaniu zgłoszenia wtyczka może utworzyć zwrot (refund) w zamówieniu WooCommerce i przywrócić zwrócone produkty na stan. Każde zgłoszenie jest zwracane tylko raz — kolejne kliknięcia lub zmiany statusu nie tworzą podwójnych zwrotów.', 'sell-ai-returns' ); ?></p>
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Tryb działania', 'sell-ai-returns' ); ?></th>
					<td>
						<fieldset>
							<label style="display:block;margin-bottom:6px;"><input type="radio" name="refund_mode" value="off" <?php checked( $r['mode'], 'off' ); ?>> <?php esc_html_e( 'Wyłączone — zwroty środków i stany obsługuję w innym narzędziu (np. Base., ERP) lub ręcznie w WooCommerce', 'sell-ai-returns' ); ?></label>
							<label style="display:block;margin-bottom:6px;"><input type="radio" name="refund_mode" value="manual" <?php checked( $r['mode'], 'manual' ); ?>> <?php esc_html_e( 'Przycisk „Zwróć środki i przywróć stan” w szczegółach zgłoszenia', 'sell-ai-returns' ); ?></label>
							<label style="display:block;"><input type="radio" name="refund_mode" value="auto" <?php checked( $r['mode'], 'auto' ); ?>> <?php esc_html_e( 'Automatycznie po zmianie statusu zgłoszenia (przycisk pozostaje dostępny)', 'sell-ai-returns' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'W trybie „Wyłączone” wtyczka nie tworzy zwrotów w zamówieniach i nie zmienia stanów magazynowych — panel zwrotu w zgłoszeniu jest ukryty.', 'sell-ai-returns' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="refund_auto_status"><?php esc_html_e( 'Status wyzwalający (tryb automatyczny)', 'sell-ai-returns' ); ?></label></th>
					<td>
						<select id="refund_auto_status" name="refund_auto_status">
							<option value="<?php echo esc_attr( SellAI_Returns_Request::STATUS_ACCEPTED ); ?>" <?php selected( $r['auto_status'], SellAI_Returns_Request::STATUS_ACCEPTED ); ?>><?php esc_html_e( 'Zaakceptowane', 'sell-ai-returns' ); ?></option>
							<option value="<?php echo esc_attr( SellAI_Returns_Request::STATUS_CLOSED ); ?>" <?php selected( $r['auto_status'], SellAI_Returns_Request::STATUS_CLOSED ); ?>><?php esc_html_e( 'Zamknięte', 'sell-ai-returns' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Reklamacje bez wybranego sposobu rozpatrzenia (zwrot pieniędzy / obniżenie ceny) są pomijane i wymagają ręcznej decyzji. Przy naprawie i wymianie nie ma zwrotu środków.', 'sell-ai-returns' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Co robić', 'sell-ai-returns' ); ?></th>
					<td>
						<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="refund_restock" value="1" <?php checked( $r['restock'] ); ?>> <?php esc_html_e( 'Przywracaj stan magazynowy zwróconych produktów', 'sell-ai-returns' ); ?></label>
						<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="refund_amount" value="1" <?php checked( $r['amount'] ); ?>> <?php esc_html_e( 'Zwracaj kwotę (refund w zamówieniu WooCommerce)', 'sell-ai-returns' ); ?></label>
						<label style="display:block;color:#888;">
							<input type="checkbox" disabled>
							<?php esc_html_e( 'Zwracaj środki przez bramkę płatności (jeśli ją obsługuje)', 'sell-ai-returns' ); ?>
							<span class="sa-pill" style="background:#fef3c7;color:#92400e;margin-left:6px;"><?php esc_html_e( 'Wkrótce w Pro', 'sell-ai-returns' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( 'Zwrot jest rejestrowany w WooCommerce jako ręczny — pieniądze przelewasz klientowi samodzielnie. Gdy zwracasz tylko stan, powstaje refund na 0 zł z ilościami, dzięki czemu WooCommerce i inne wtyczki magazynowe widzą zwrócone sztuki.', 'sell-ai-returns' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Przywracaj stan dla powodów', 'sell-ai-returns' ); ?></th>
					<td>
						<?php foreach ( $reasons as $slug => $label ) : ?>
							<label style="display:block;padding:2px 0;"><input type="checkbox" name="refund_restock_reasons[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $r['restock_reasons'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Domyślnie towar wadliwy, uszkodzony w transporcie i reklamacje brakujących elementów nie wracają na stan. W panelu zgłoszenia możesz to zmienić dla każdej pozycji.', 'sell-ai-returns' ); ?></p>
					</td>
				</tr>
				<?php if ( $base_on ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Integracja Base.', 'sell-ai-returns' ); ?></th>
					<td>
						<label><input type="checkbox" name="refund_auto_from_base" value="1" <?php checked( $r['auto_from_base'] ); ?>> <?php esc_html_e( 'Uruchamiaj tryb automatyczny także przy zmianie statusu pobranej z Base.', 'sell-ai-returns' ); ?></label>
						<p class="description"><?php esc_html_e( 'Włącz tylko wtedy, gdy Base. nie przywraca stanów samodzielnie — inaczej stan zostanie przywrócony podwójnie.', 'sell-ai-returns' ); ?></p>
					</td>
				</tr>
				<?php endif; ?>
			</table>
		</div>
		<?php
	}

	public static function get( string $key, string $default = '' ): string {
		static $cache = null;
		if ( $cache === null ) {
			$cache = (array) get_option( self::OPTION_KEY, [] );
		}
		return (string) ( $cache[ $key ] ?? $default );
	}

	public static function form_color_css(): string {
		$color = self::get( 'form_accent_color', '#D4855E' );
		if ( ! preg_match( '/^#[0-9A-Fa-f]{6}$/', $color ) || strtolower( $color ) === '#d4855e' ) {
			return '';
		}
		$dark  = self::hex_darken( $color, 0.12 );
		$light = self::hex_tint( $color, 0.12 );
		$h = ltrim( $color, '#' );
		$r = hexdec( substr( $h, 0, 2 ) );
		$g = hexdec( substr( $h, 2, 2 ) );
		$b = hexdec( substr( $h, 4, 2 ) );
		return ".sar-wizard{--sar-primary:{$color};--sar-primary-dark:{$dark};--sar-primary-light:{$light};--sar-primary-ring:rgba({$r},{$g},{$b},.2);}";
	}

	public static function hex_darken( string $hex, float $amount ): string {
		$hex = ltrim( $hex, '#' );
		$f   = 1 - $amount;
		return sprintf( '#%02x%02x%02x',
			(int) max( 0, round( hexdec( substr( $hex, 0, 2 ) ) * $f ) ),
			(int) max( 0, round( hexdec( substr( $hex, 2, 2 ) ) * $f ) ),
			(int) max( 0, round( hexdec( substr( $hex, 4, 2 ) ) * $f ) )
		);
	}

	public static function hex_tint( string $hex, float $opacity ): string {
		$hex = ltrim( $hex, '#' );
		return sprintf( '#%02x%02x%02x',
			(int) min( 255, round( 255 - ( 255 - hexdec( substr( $hex, 0, 2 ) ) ) * $opacity ) ),
			(int) min( 255, round( 255 - ( 255 - hexdec( substr( $hex, 2, 2 ) ) ) * $opacity ) ),
			(int) min( 255, round( 255 - ( 255 - hexdec( substr( $hex, 4, 2 ) ) ) * $opacity ) )
		);
	}

	/**
	 * Nginx ignores the .htaccess that denies direct access to the attachments folder.
	 */
	private static function render_nginx_notice(): void {
		$server = sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? '' ) );
		if ( ! current_user_can( 'manage_options' ) || stripos( $server, 'nginx' ) === false ) {
			return;
		}

		$uploads  = wp_upload_dir( null, false );
		$location = (string) wp_parse_url( trailingslashit( (string) $uploads['baseurl'] ) . SellAI_Returns_Attachments::DIR . '/', PHP_URL_PATH );
		?>
		<div class="notice notice-warning inline">
			<p>
				<strong><?php esc_html_e( 'Serwer Nginx — załączniki chronione tylko losowymi nazwami plików', 'sell-ai-returns' ); ?></strong><br>
				<?php esc_html_e( 'Nginx nie odczytuje pliku .htaccess, który blokuje bezpośredni dostęp do folderu z załącznikami zgłoszeń. Dodaj do konfiguracji serwera regułę:', 'sell-ai-returns' ); ?>
			</p>
			<p><code><?php echo esc_html( 'location ^~ ' . $location . ' { deny all; }' ); ?></code></p>
		</div>
		<?php
	}

	private static function sanitize_hex( string $color ): string {
		$color = trim( $color );
		return preg_match( '/^#[0-9A-Fa-f]{6}$/', $color ) ? strtolower( $color ) : '#d4855e';
	}
}
