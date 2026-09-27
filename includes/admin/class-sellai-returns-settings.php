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

		$mock               = new SellAI_Returns_Request();
		$mock->id           = 42;
		$mock->order_id     = 1001;
		$mock->customer_name  = 'Jan Kowalski';
		$mock->customer_email = 'jan@example.com';
		$mock->request_type = SellAI_Returns_Request::TYPE_RETURN;
		$mock->legal_basis  = SellAI_Returns_Request::BASIS_WITHDRAWAL;
		$mock->description  = __( 'Proszę o przyjęcie zwrotu — zmieniłem zdanie.', 'sell-ai-returns' );
		$mock->deadline_at  = new DateTimeImmutable( '+14 days', new DateTimeZone( 'UTC' ) );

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

		$delete_data_on_uninstall = ( $s['delete_data_on_uninstall'] ?? '0' ) === '1';

		$tabs = [
			'email'      => __( 'Szablony e-mail', 'sell-ai-returns' ),
			'wyglad'     => __( 'Wygląd formularza', 'sell-ai-returns' ),
			'numeracja'  => __( 'Numeracja zgłoszeń', 'sell-ai-returns' ),
			'prawne'     => __( 'Prawo konsumenckie', 'sell-ai-returns' ),
			'licencja'   => __( 'Licencja Pro', 'sell-ai-returns' ),
		];

		/**
		 * Filter the settings tabs. Pro adds 'integracje' (Base.) here.
		 *
		 * @param array<string,string> $tabs slug => label
		 */
		$tabs = (array) apply_filters( 'sellai_returns_admin_settings_tabs', $tabs );

		$preview_url = add_query_arg( [
			'action' => 'sellai_returns_email_preview',
			'type'   => 'customer',
			'color'  => rawurlencode( $email_accent_color ),
			'title'  => rawurlencode( $email_header_title ),
			'footer' => rawurlencode( $email_footer_text ),
		], admin_url( 'admin-ajax.php' ) );

		$preview_merchant_url = add_query_arg( [
			'action' => 'sellai_returns_email_preview',
			'type'   => 'merchant',
			'color'  => rawurlencode( $email_accent_color ),
			'title'  => rawurlencode( $email_header_title ),
			'footer' => rawurlencode( $email_footer_text ),
		], admin_url( 'admin-ajax.php' ) );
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
							<a id="preview-customer-btn" href="<?php echo esc_url( $preview_url ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd e-mail klienta', 'sell-ai-returns' ); ?> ↗</a>
							<a id="preview-merchant-btn" href="<?php echo esc_url( $preview_merchant_url ); ?>" target="_blank" class="button"><?php esc_html_e( 'Podgląd powiadomienia', 'sell-ai-returns' ); ?> ↗</a>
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

				<?php elseif ( $tab === 'integracje' ) : ?>
				<?php do_action( 'sellai_returns_settings_render_tab_integracje', $s ); ?>
			<?php endif; ?>

			<?php submit_button( __( 'Zapisz ustawienia', 'sell-ai-returns' ) ); ?>
			</form>

		<?php endif; ?>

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
