<?php
/**
 * Core plugin bootstrap class.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Plugin
 *
 * Registers all WordPress hooks.  Admin-only hooks are gated by is_admin().
 */
class SellAI_Returns_Plugin {

	// ── Init ───────────────────────────────────────────────────────────────

	public static function init(): void {
		// Frontend
		SellAI_Returns_Form::init();

		// WooCommerce My Account integration
		SellAI_Returns_WC_Integration::init();
		SellAI_Returns_Withdrawal::init();

		// Authenticated attachment downloads (admin-post.php, admin + customers).
		SellAI_Returns_Attachments::init();

		// Personal data export / erasure (Tools → Export / Erase Personal Data).
		SellAI_Returns_Privacy::init();

		// Daily cleanup (scheduled by the activator / on upgrade).
		add_action( 'sellai_returns_daily_cleanup', [ 'SellAI_Returns_Repository', 'purge_verification_tokens' ] );
		add_action( 'sellai_returns_daily_cleanup', [ 'SellAI_Returns_Attachments', 'migrate_legacy' ], 10, 0 );

		// WooCommerce refunds + restock for accepted requests (auto mode also runs from cron).
		SellAI_Returns_Refunds::init();

		// Admin
		if ( is_admin() ) {
			add_action( 'admin_init',            [ __CLASS__, 'add_privacy_policy_content' ] );
			SellAI_Returns_Request_Detail::init();

			// Register main menu FIRST — add_menu_page must run before add_submenu_page
			// so $admin_page_hooks['sellai-returns'] is populated when submenus calculate
			// their hook names. Wrong order causes a 403/404 on the Settings page.
			add_action( 'admin_menu',            [ __CLASS__, 'register_admin_menu' ] );
			SellAI_Returns_Settings::init();

			add_action( 'admin_init',            [ __CLASS__, 'handle_admin_actions' ] );
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
			// Always register; callback checks Pro state at render time.
			add_action( 'sellai_returns_pro_detail_sidebar_top', [ __CLASS__, 'render_pro_unlock_sidebar' ] );
		}

		add_filter(
			'plugin_action_links_' . SELLAI_RETURNS_PLUGIN_BASE,
			[ __CLASS__, 'action_links' ]
		);
	}

	// ── Admin menu ──────────────────────────────────────────────────────

	public static function register_admin_menu(): void {
		add_menu_page(
			__( 'Sell.AI Returns', 'sell-ai-returns' ),
			__( 'Zwroty/Reklamacje', 'sell-ai-returns' ),
			'manage_woocommerce',
			'sellai-returns',
			[ __CLASS__, 'render_dashboard' ],
			'dashicons-undo',
			58
		);
	}

	// ── Admin routing ───────────────────────────────────────────────────

	public static function render_dashboard(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Nie masz uprawnień do tej strony.', 'sell-ai-returns' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification
		$action = sanitize_key( wp_unslash( $_GET['action'] ?? '' ) );
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable

		if ( $action === 'view' && $id > 0 ) {
			SellAI_Returns_Request_Detail::render( $id );
			return;
		}

		self::render_list_view();
	}

	/**
	 * Handles delete (single + bulk) before page output via admin_init.
	 * Must run early enough to call wp_safe_redirect().
	 */
	public static function handle_admin_actions(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( sanitize_key( wp_unslash( $_REQUEST['page'] ?? '' ) ) !== 'sellai-returns' ) {
			return;
		}
		// phpcs:enable

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? $_REQUEST['action2'] ?? '' ) );
		// phpcs:enable

		// trash = move to bin, restore = bring back, delete = permanent.
		if ( ! in_array( $action, [ 'trash', 'restore', 'delete' ], true ) ) {
			return;
		}

		// Single row action.
		// phpcs:disable WordPress.Security.NonceVerification
		$single_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable

		if ( $single_id > 0 ) {
			check_admin_referer( 'sellai_returns_' . $action . '_' . $single_id );
			self::run_request_action( $action, $single_id );
			wp_safe_redirect( self::request_action_redirect( $action, 1 ) );
			exit;
		}

		// Bulk action from WP_List_Table.
		// phpcs:ignore WordPress.Security.NonceVerification
		$bulk_ids = array_map( 'intval', (array) wp_unslash( $_REQUEST['request'] ?? [] ) );
		if ( ! empty( $bulk_ids ) ) {
			check_admin_referer( 'bulk-requests' );
			foreach ( $bulk_ids as $bulk_id ) {
				self::run_request_action( $action, $bulk_id );
			}
			wp_safe_redirect( self::request_action_redirect( $action, count( $bulk_ids ) ) );
			exit;
		}
	}

	/**
	 * Apply a single trash/restore/delete action to a request.
	 */
	private static function run_request_action( string $action, int $id ): void {
		switch ( $action ) {
			case 'trash':
				SellAI_Returns_Repository::trash( $id );
				break;
			case 'restore':
				SellAI_Returns_Repository::restore( $id );
				break;
			case 'delete':
				SellAI_Returns_Repository::delete( $id );
				/**
				 * Fires after a request is permanently deleted, so Pro can
				 * clean up its own per-request data (e.g. the stored AI
				 * analysis, which is no longer a self-expiring transient).
				 *
				 * @param int $id Deleted request id.
				 */
				do_action( 'sellai_returns_after_request_deleted', $id );
				break;
		}
	}

	/**
	 * Redirect URL after a trash/restore/delete action.
	 */
	private static function request_action_redirect( string $action, int $count ): string {
		$base = 'admin.php?page=sellai-returns';
		switch ( $action ) {
			case 'trash':
				return admin_url( $base . '&trashed=' . $count );
			case 'restore':
				return admin_url( $base . '&view=trash&restored=' . $count );
			case 'delete':
			default:
				return admin_url( $base . '&view=trash&deleted=' . $count );
		}
	}

	// ── List view ─────────────────────────────────────────────────────────

	private static function render_list_view(): void {
		$table = new SellAI_Returns_Requests_Table();
		$table->prepare_items();

		// phpcs:disable WordPress.Security.NonceVerification
		$deleted  = isset( $_GET['deleted'] ) ? absint( wp_unslash( $_GET['deleted'] ) ) : 0;
		$trashed  = isset( $_GET['trashed'] ) ? absint( wp_unslash( $_GET['trashed'] ) ) : 0;
		$restored = isset( $_GET['restored'] ) ? absint( wp_unslash( $_GET['restored'] ) ) : 0;
		// phpcs:enable
		?>
		<div class="wrap sellai-returns-admin-wrap">

			<div class="sa-topbar">
				<div class="sa-topbar-left">
					<img class="sa-topbar-logo" src="<?php echo esc_url( SELLAI_RETURNS_PLUGIN_URL . 'assets/images/plugin-icon.png' ); ?>" width="36" height="36" alt="" />
					<div>
						<h1>
							Sell.AI Returns
							<span class="sa-pill">v<?php echo esc_html( SELLAI_RETURNS_VERSION ); ?></span>
						</h1>
					</div>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( $trashed > 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					/* translators: %d: liczba zgłoszeń przeniesionych do kosza */
					printf( esc_html( _n( 'Przeniesiono %d zgłoszenie do kosza.', 'Przeniesiono %d zgłoszenia/zgłoszeń do kosza.', $trashed, 'sell-ai-returns' ) ), (int) $trashed );
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( $restored > 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					/* translators: %d: liczba przywróconych zgłoszeń */
					printf( esc_html( _n( 'Przywrócono %d zgłoszenie.', 'Przywrócono %d zgłoszenia/zgłoszeń.', $restored, 'sell-ai-returns' ) ), (int) $restored );
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( $deleted > 0 ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %d: liczba usuniętych zgłoszeń */
							esc_html( _n( 'Trwale usunięto %d zgłoszenie.', 'Trwale usunięto %d zgłoszenia/zgłoszeń.', $deleted, 'sell-ai-returns' ) ),
							(int) $deleted
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( SellAI_Returns_Pro_Detector::is_installed() && ! SellAI_Returns_Pro_Detector::is_active() ) : ?>
				<?php
				$license_url = (string) apply_filters(
					'sellai_returns_license_page_url',
					admin_url( 'admin.php?page=sellai-returns-license' )
				);
				?>
				<div class="sellai-pro-notice">
					<span>⚡</span>
					<div>
						<strong><?php esc_html_e( 'Sell.AI Returns Pro zainstalowane', 'sell-ai-returns' ); ?></strong>
						&mdash;
						<?php esc_html_e( 'Licencja nie jest aktywna. Aktywuj ją, aby odblokować analizę AI, integrację Base. i więcej.', 'sell-ai-returns' ); ?>
					</div>
					<a href="<?php echo esc_url( $license_url ); ?>" class="sellai-pro-activate-btn">
						<?php esc_html_e( 'Aktywuj licencję →', 'sell-ai-returns' ); ?>
					</a>
				</div>
			<?php endif; ?>

			<?php /* ── Stat cards ── */ ?>
			<?php
			$count_all      = SellAI_Returns_Repository::count( [] );
			$count_pending  = SellAI_Returns_Repository::count( [ 'status' => SellAI_Returns_Request::STATUS_PENDING ] );
			$count_review   = SellAI_Returns_Repository::count( [ 'status' => SellAI_Returns_Request::STATUS_IN_REVIEW ] );

			$count_month = SellAI_Returns_Repository::count( [ 'date_from' => gmdate( 'Y-m-01 00:00:00' ) ] );

			$stats = [
				[
					'label' => __( 'Łącznie', 'sell-ai-returns' ),
					'value' => $count_all,
					'color' => '#374151',
				],
				[
					'label' => __( 'Ten miesiąc', 'sell-ai-returns' ),
					'value' => $count_month,
					'color' => '#2563eb',
				],
				[
					'label' => __( 'Oczekujące', 'sell-ai-returns' ),
					'value' => $count_pending,
					'color' => '#f39c12',
				],
				[
					'label' => __( 'W trakcie', 'sell-ai-returns' ),
					'value' => $count_review,
					'color' => '#3498db',
				],
			];
			?>
			<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:20px;">
				<?php foreach ( $stats as $stat ) : ?>
				<div class="sa-card" style="padding:16px 20px;margin-bottom:0;">
					<div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:#888;margin-bottom:10px;">
						<?php echo esc_html( $stat['label'] ); ?>
					</div>
					<div style="font-size:28px;font-weight:700;color:<?php echo esc_attr( $stat['color'] ); ?>;line-height:1;">
						<?php echo (int) $stat['value']; ?>
					</div>
				</div>
				<?php endforeach; ?>
			</div>

			<?php $table->views(); ?>

			<form method="get">
				<input type="hidden" name="page" value="sellai-returns">
				<?php $table->search_box( __( 'Szukaj zgłoszeń', 'sell-ai-returns' ), 'request' ); ?>
				<?php $table->display(); ?>
			</form>

		</div>
		<?php
	}

	// ── Assets ───────────────────────────────────────────────────────────────

	public static function enqueue_admin_assets( string $hook ): void {
		if ( strpos( $hook, 'sellai-returns' ) === false ) {
			return;
		}

		// Always load plugin-specific admin styles; optionally depend on Chatbot design system.
		$deps = wp_style_is( 'sellai-admin', 'registered' ) ? [ 'sellai-admin' ] : [];
		wp_enqueue_style(
			'sellai-returns-admin',
			SELLAI_RETURNS_PLUGIN_URL . 'assets/css/admin.css',
			$deps,
			SELLAI_RETURNS_VERSION
		);

		wp_enqueue_script(
			'sellai-returns-admin',
			SELLAI_RETURNS_PLUGIN_URL . 'assets/js/admin-request.js',
			[],
			SELLAI_RETURNS_VERSION,
			true
		);

		// Settings-page live previews (email / appearance / numbering tabs).
		// Self-guards per tab; dynamic values passed via wp_localize_script.
		wp_enqueue_script(
			'sellai-returns-settings-preview',
			SELLAI_RETURNS_PLUGIN_URL . 'assets/js/settings-preview.js',
			[],
			SELLAI_RETURNS_VERSION,
			true
		);
		wp_localize_script(
			'sellai-returns-settings-preview',
			'sellaiReturnsSettings',
			[
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'defaultTitle'  => get_bloginfo( 'name' ),
				'defaultFooter' => get_bloginfo( 'name' ) . ' — ' . get_bloginfo( 'url' ),
			]
		);

		$handle = wp_style_is( 'sellai-admin', 'registered' ) ? 'sellai-admin' : 'sellai-returns-admin';
		wp_add_inline_style( $handle, '
			.wp-list-table .column-request_type { width: 160px; }
			.wp-list-table .column-status        { width: 130px; }
			.wp-list-table .column-deadline_at   { width: 100px; }
			.wp-list-table .column-created_at    { width: 140px; }
		' );
	}

	// ── Pro sidebar placeholder ────────────────────────────────────────────

	public static function render_pro_unlock_sidebar(): void {
		if ( ! SellAI_Returns_Pro_Detector::is_installed() || SellAI_Returns_Pro_Detector::is_active() ) {
			return;
		}

		$license_url = (string) apply_filters(
			'sellai_returns_license_page_url',
			admin_url( 'admin.php?page=sellai-returns-license' )
		);
		?>
		<div class="sa-card sellai-pro-gate-card">
			<div class="sellai-pro-gate-body">
				<h2><?php esc_html_e( 'AI Analiza zgłoszenia', 'sell-ai-returns' ); ?></h2>
				<p style="font-size:13px;color:#888;margin:6px 0 12px;">
					<?php esc_html_e( 'Automatyczna klasyfikacja, ocena zasadności i sugerowana odpowiedź dla klienta.', 'sell-ai-returns' ); ?>
				</p>
				<div style="background:#f5f5f5;border-radius:4px;padding:14px;">
					<div style="height:8px;background:#e0e0e0;border-radius:4px;margin-bottom:8px;"></div>
					<div style="height:8px;background:#e0e0e0;border-radius:4px;width:75%;margin-bottom:8px;"></div>
					<div style="height:8px;background:#e0e0e0;border-radius:4px;width:55%;"></div>
				</div>
			</div>
			<div class="sellai-pro-gate-overlay">
				<span style="font-size:24px;">🔒</span>
				<p style="font-size:13px;font-weight:700;color:#2c3338;">
					<?php esc_html_e( 'Funkcja Pro', 'sell-ai-returns' ); ?>
				</p>
				<p style="font-size:12px;color:#777;max-width:200px;">
					<?php esc_html_e( 'Wtyczka Pro jest zainstalowana — aktywuj licencję, aby odblokować analizę AI.', 'sell-ai-returns' ); ?>
				</p>
				<a href="<?php echo esc_url( $license_url ); ?>" class="sa-btn sa-btn--primary" style="font-size:12px;padding:6px 16px;">
					<?php esc_html_e( 'Aktywuj licencję →', 'sell-ai-returns' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	// ── Privacy policy ────────────────────────────────────────────────────

	/**
	 * Suggested text for Settings → Privacy (Polityka prywatności).
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p>' . esc_html__( 'Gdy składasz zgłoszenie zwrotu lub reklamacji, zapisujemy: imię i nazwisko, adres e-mail, numer zamówienia, wybrane produkty wraz z powodem zgłoszenia, opis zgłoszenia, przesłane załączniki (zdjęcia i dokumenty) oraz historię zmian statusu zgłoszenia.', 'sell-ai-returns' ) . '</p>'
			. '<p>' . esc_html__( 'Aby potwierdzić adres e-mail, wysyłamy jednorazowy kod weryfikacyjny. Kody są ważne 15 minut i są automatycznie usuwane po 24 godzinach.', 'sell-ai-returns' ) . '</p>'
			. '<p>' . esc_html__( 'Dane są przechowywane w bazie danych tego sklepu, a załączniki w prywatnym katalogu na serwerze sklepu. Załączniki są udostępniane wyłącznie obsłudze sklepu oraz zalogowanemu klientowi, który złożył zgłoszenie.', 'sell-ai-returns' ) . '</p>'
			. '<p>' . esc_html__( 'Dane zgłoszenia, w tym załączniki, są usuwane, gdy sklep trwale usunie zgłoszenie.', 'sell-ai-returns' ) . '</p>';

		wp_add_privacy_policy_content( 'Sell.AI Returns', wp_kses_post( $content ) );
	}

	// ── Plugin list link ──────────────────────────────────────────────────

	/**
	 * @param array<string,string> $links
	 * @return array<string,string>
	 */
	public static function action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=sellai-returns' ) ),
			esc_html__( 'Zgłoszenia', 'sell-ai-returns' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}
}
