<?php
/**
 * Transactional email sender for return/complaint events.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Mailer
 *
 * Sends emails for the wizard flow:
 *  1. Verification code  — OTP for wizard step 1.
 *  2. Customer confirmation — acknowledges receipt, states 14-day deadline.
 *  3. Merchant notification — alerts the shop admin with full request details.
 */
class SellAI_Returns_Mailer {

	// ── Public API ────────────────────────────────────────────────────────────

	/**
	 * Send a 6-digit OTP code to the customer's email.
	 */
	public static function send_verification_code( string $email, string $code ): bool {
		$site    = get_bloginfo( 'name' );
		$subject = apply_filters(
			'sellai_returns_verification_email_subject',
			sprintf(
				/* translators: 1: nazwa sklepu, 2: kod */
				__( '[%1$s] Twój kod weryfikacyjny: %2$s', 'sell-ai-returns' ),
				$site,
				$code
			),
			$email
		);

		$html  = apply_filters(
			'sellai_returns_verification_email_body',
			self::verification_body( $email, $code ),
			$email,
			$code
		);

		$plain = implode( "\n\n", [
			__( 'Kod weryfikacyjny:', 'sell-ai-returns' ),
			$code,
			__( 'Kod jest ważny przez 15 minut.', 'sell-ai-returns' ),
		] );

		self::add_plain_text_alt( $plain );
		$result = (bool) wp_mail( $email, $subject, $html, self::html_headers() );
		self::remove_plain_text_alt();

		return $result;
	}

	public static function send_customer_confirmation( SellAI_Returns_Request $request ): bool {
		if ( empty( $request->customer_email ) ) {
			return false;
		}

		$site    = get_bloginfo( 'name' );
		$subject = apply_filters(
			'sellai_returns_customer_email_subject',
			sprintf(
				/* translators: 1: nazwa sklepu, 2: numer zgłoszenia */
				__( '[%1$s] Zgłoszenie nr %2$d przyjęte — odpowiemy w ciągu 14 dni', 'sell-ai-returns' ),
				$site,
				$request->id
			),
			$request
		);

		$body = apply_filters(
			'sellai_returns_customer_email_body',
			self::customer_body( $request ),
			$request
		);

		do_action( 'sellai_returns_before_customer_email', $request );

		return (bool) wp_mail(
			$request->customer_email,
			$subject,
			$body,
			self::html_headers()
		);
	}

	public static function send_merchant_notification( SellAI_Returns_Request $request ): bool {
		$settings_merchant = SellAI_Returns_Settings::get( 'merchant_email', '' );
		$to = apply_filters(
			'sellai_returns_merchant_notification_email',
			$settings_merchant ?: (string) get_option( 'admin_email' ),
			$request
		);

		if ( empty( $to ) ) {
			return false;
		}

		$site    = get_bloginfo( 'name' );
		$subject = apply_filters(
			'sellai_returns_merchant_email_subject',
			sprintf(
				/* translators: 1: nazwa sklepu, 2: typ zgłoszenia, 3: numer */
				__( '[%1$s] Nowe zgłoszenie — %2$s nr %3$d', 'sell-ai-returns' ),
				$site,
				strtolower( $request->get_type_label() ),
				$request->id
			),
			$request
		);

		$body = apply_filters(
			'sellai_returns_merchant_email_body',
			self::merchant_body( $request ),
			$request
		);

		do_action( 'sellai_returns_before_merchant_email', $request );

		return (bool) wp_mail(
			$to,
			$subject,
			$body,
			self::html_headers()
		);
	}

	// ── Email bodies ──────────────────────────────────────────────────────────

	/**
	 * Render a full email HTML for preview (bypasses filters).
	 */
	public static function render_email_preview( SellAI_Returns_Request $mock, string $type, string $color, string $title, string $footer ): string {
		$color  = $color  ?: SellAI_Returns_Settings::get( 'email_accent_color', '#D4855E' );
		$title  = $title  ?: SellAI_Returns_Settings::get( 'email_header_title', '' );
		$footer = $footer ?: SellAI_Returns_Settings::get( 'email_footer_text', '' );

		if ( $type === 'merchant' ) {
			return self::merchant_body( $mock, $color, $title, $footer );
		}
		return self::customer_body( $mock, $color, $title, $footer );
	}

	private static function verification_body( string $email, string $code ): string {
		$color  = SellAI_Returns_Settings::get( 'email_accent_color', '#D4855E' );
		$title  = SellAI_Returns_Settings::get( 'email_header_title', '' );
		$footer = SellAI_Returns_Settings::get( 'email_footer_text', '' );
		$site   = $title ?: (string) get_bloginfo( 'name' );
		$footer_text = $footer ?: ( get_bloginfo( 'name' ) . ' — ' . get_bloginfo( 'url' ) );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:32px 16px;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:6px;overflow:hidden;max-width:600px;">
	<tr><td style="background:<?php echo esc_attr( $color ); ?>;padding:24px 32px;">
		<h1 style="margin:0;color:#ffffff;font-size:20px;"><?php echo esc_html( $site ); ?></h1>
	</td></tr>
	<tr><td style="padding:32px;">
		<h2 style="margin:0 0 16px;font-size:18px;color:#1a1a1a;"><?php esc_html_e( 'Kod weryfikacyjny', 'sell-ai-returns' ); ?></h2>
		<p style="color:#444;line-height:1.6;">
			<?php esc_html_e( 'Aby przejść dalej w formularzu zgłoszenia, wpisz poniższy kod:', 'sell-ai-returns' ); ?>
		</p>
		<div style="text-align:center;margin:28px 0;">
			<span style="display:inline-block;font-size:36px;font-weight:700;letter-spacing:12px;color:#1a1a1a;background:#f5f5f5;padding:16px 28px;border-radius:6px;border:2px dashed <?php echo esc_attr( $color ); ?>;"><?php echo esc_html( $code ); ?></span>
		</div>
		<p style="color:#888;font-size:13px;">
			<?php esc_html_e( 'Kod jest ważny przez 15 minut. Jeśli nie składałeś/aś zgłoszenia, zignoruj tę wiadomość.', 'sell-ai-returns' ); ?>
		</p>
	</td></tr>
	<tr><td style="background:#f9f9f9;padding:16px 32px;text-align:center;">
		<p style="margin:0;color:#aaa;font-size:12px;"><?php echo esc_html( $footer_text ); ?></p>
	</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	private static function customer_body( SellAI_Returns_Request $request, string $color = '', string $title = '', string $footer = '' ): string {
		$color       = $color  ?: SellAI_Returns_Settings::get( 'email_accent_color', '#D4855E' );
		$site        = $title ?: SellAI_Returns_Settings::get( 'email_header_title', '' ) ?: (string) get_bloginfo( 'name' );
		$footer_text = $footer ?: SellAI_Returns_Settings::get( 'email_footer_text', '' ) ?: ( get_bloginfo( 'name' ) . ' — ' . get_bloginfo( 'url' ) );
		$deadline    = $request->deadline_at
			? esc_html( $request->deadline_at->setTimezone( wp_timezone() )->format( get_option( 'date_format', 'd.m.Y' ) ) )
			: '—';
		$submitted_at  = $request->created_at->setTimezone( wp_timezone() )->format( 'd.m.Y H:i' );
		$contact_email = SellAI_Returns_Settings::get( 'merchant_email', '' ) ?: (string) get_option( 'admin_email' );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:32px 16px;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:6px;overflow:hidden;max-width:600px;">
	<tr><td style="background:<?php echo esc_attr( $color ); ?>;padding:24px 32px;">
		<h1 style="margin:0;color:#ffffff;font-size:20px;"><?php echo esc_html( $site ); ?></h1>
	</td></tr>
	<tr><td style="padding:32px;">
		<h2 style="margin:0 0 16px;font-size:18px;color:#1a1a1a;">
			<?php
			printf(
				/* translators: %s: numer zgłoszenia */
				esc_html__( 'Zgłoszenie %s przyjęte', 'sell-ai-returns' ),
				esc_html( $request->get_formatted_number() )
			);
			?>
		</h2>
		<p style="color:#444;line-height:1.6;">
			<?php esc_html_e( 'Dziękujemy — otrzymaliśmy Twoje zgłoszenie i odpowiemy w ciągu 14 dni.', 'sell-ai-returns' ); ?>
		</p>
		<table width="100%" cellpadding="8" cellspacing="0" style="border:1px solid #e5e5e5;border-radius:4px;margin:24px 0;">
			<?php self::email_row( __( 'Numer zgłoszenia', 'sell-ai-returns' ), esc_html( $request->get_formatted_number() ) ); ?>
			<?php self::email_row( __( 'Data i godzina złożenia', 'sell-ai-returns' ), $submitted_at ); ?>
			<?php self::email_row( __( 'Zamówienie', 'sell-ai-returns' ), '#' . $request->order_id ); ?>
			<?php self::email_row( __( 'Typ zgłoszenia', 'sell-ai-returns' ), $request->get_type_label() ); ?>
			<?php self::email_row( __( 'Termin odpowiedzi', 'sell-ai-returns' ), $deadline ); ?>
		</table>
		<?php if ( ! empty( $request->description ) ) : ?>
		<p style="color:#444;font-size:14px;"><strong><?php esc_html_e( 'Twój opis:', 'sell-ai-returns' ); ?></strong><br>
		<?php echo nl2br( esc_html( $request->description ) ); ?></p>
		<?php endif; ?>
		<p style="color:#888;font-size:13px;margin-top:32px;">
			<?php
			printf(
				/* translators: %s: adres e-mail administratora */
				esc_html__( 'Pytania? Odpowiedz na ten e-mail lub skontaktuj się z nami pod adresem %s.', 'sell-ai-returns' ),
				esc_html( $contact_email )
			);
			?>
		</p>
	</td></tr>
	<tr><td style="background:#f9f9f9;padding:16px 32px;text-align:center;">
		<p style="margin:0;color:#aaa;font-size:12px;"><?php echo esc_html( $footer_text ); ?></p>
	</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	private static function merchant_body( SellAI_Returns_Request $request, string $color = '', string $title = '', string $footer = '' ): string {
		$color       = $color  ?: SellAI_Returns_Settings::get( 'email_accent_color', '#D4855E' );
		$site        = $title ?: SellAI_Returns_Settings::get( 'email_header_title', '' ) ?: (string) get_bloginfo( 'name' );
		$footer_text = $footer ?: SellAI_Returns_Settings::get( 'email_footer_text', '' ) ?: ( get_bloginfo( 'name' ) . ' — Sell.AI Returns' );
		$admin_url   = admin_url( 'admin.php?page=sellai-returns&action=view&id=' . $request->id );
		$deadline    = $request->deadline_at
			? esc_html( $request->deadline_at->setTimezone( wp_timezone() )->format( get_option( 'date_format', 'd.m.Y' ) ) )
			: '—';
		$submitted_at = $request->created_at->setTimezone( wp_timezone() )->format( 'd.m.Y H:i' );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:32px 16px;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:6px;overflow:hidden;max-width:600px;">
	<tr><td style="background:<?php echo esc_attr( $color ); ?>;padding:24px 32px;">
		<h1 style="margin:0;color:#ffffff;font-size:20px;"><?php echo esc_html( $site ); ?></h1>
	</td></tr>
	<tr><td style="padding:32px;">
		<h2 style="margin:0 0 16px;font-size:18px;color:#1a1a1a;">
			<?php
			printf(
				/* translators: 1: typ zgłoszenia, 2: numer */
				esc_html__( 'Nowe zgłoszenie — %1$s %2$s', 'sell-ai-returns' ),
				esc_html( strtolower( $request->get_type_label() ) ),
				esc_html( $request->get_formatted_number() )
			);
			?>
		</h2>
		<table width="100%" cellpadding="8" cellspacing="0" style="border:1px solid #e5e5e5;border-radius:4px;margin:0 0 24px;">
			<?php self::email_row( __( 'Klient', 'sell-ai-returns' ), esc_html( $request->customer_name ) . ' &lt;' . esc_html( $request->customer_email ) . '&gt;' ); ?>
			<?php self::email_row( __( 'Zamówienie', 'sell-ai-returns' ), '#' . $request->order_id ); ?>
			<?php self::email_row( __( 'Numer zgłoszenia', 'sell-ai-returns' ), esc_html( $request->get_formatted_number() ) ); ?>
			<?php self::email_row( __( 'Data i godzina złożenia', 'sell-ai-returns' ), $submitted_at ); ?>
			<?php self::email_row( __( 'Typ zgłoszenia', 'sell-ai-returns' ), $request->get_type_label() ); ?>
			<?php self::email_row( __( 'Termin odpowiedzi', 'sell-ai-returns' ), $deadline ); ?>
		</table>
		<?php if ( ! empty( $request->description ) ) : ?>
		<p style="color:#444;font-size:14px;"><strong><?php esc_html_e( 'Opis klienta:', 'sell-ai-returns' ); ?></strong><br>
		<?php echo nl2br( esc_html( $request->description ) ); ?></p>
		<?php endif; ?>
		<p style="margin-top:24px;">
			<a href="<?php echo esc_url( $admin_url ); ?>" style="background:<?php echo esc_attr( $color ); ?>;color:#ffffff;padding:10px 20px;border-radius:4px;text-decoration:none;font-weight:bold;">
				<?php esc_html_e( 'Zobacz w panelu administratora →', 'sell-ai-returns' ); ?>
			</a>
		</p>
	</td></tr>
	<tr><td style="background:#f9f9f9;padding:16px 32px;text-align:center;">
		<p style="margin:0;color:#aaa;font-size:12px;"><?php echo esc_html( $footer_text ); ?></p>
	</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/** @return string[] */
	private static function html_headers(): array {
		$from_name  = (string) get_bloginfo( 'name' );
		$from_email = (string) get_option( 'admin_email' );
		return [
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, $from_email ),
			sprintf( 'Reply-To: %s', $from_email ),
		];
	}

	/** Stores plain-text alternative between add/remove calls. */
	private static string $plain_alt = '';

	private static function add_plain_text_alt( string $plain ): void {
		self::$plain_alt = $plain;
		add_action( 'phpmailer_init', [ self::class, '_set_plain_alt' ] );
	}

	private static function remove_plain_text_alt(): void {
		remove_action( 'phpmailer_init', [ self::class, '_set_plain_alt' ] );
		self::$plain_alt = '';
	}

	/** @internal Called by phpmailer_init action — must be public. */
	public static function _set_plain_alt( \PHPMailer\PHPMailer\PHPMailer $mailer ): void {
		$mailer->AltBody = self::$plain_alt;
	}

	private static function email_row( string $label, string $value ): void {
		?>
		<tr style="border-bottom:1px solid #e5e5e5;">
			<td style="padding:8px 12px;color:#888;font-size:13px;white-space:nowrap;width:40%;"><?php echo esc_html( $label ); ?></td>
			<td style="padding:8px 12px;color:#1a1a1a;font-size:13px;"><?php echo wp_kses( $value, [ 'strong' => [] ] ); ?></td>
		</tr>
		<?php
	}
}
