<?php
/**
 * Personal data exporter and eraser (Tools → Export / Erase Personal Data).
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Privacy
 *
 * Requests are matched by the email address they were submitted with.
 * Erasure anonymises the request (it stays in the merchant's records) and
 * permanently deletes its attachments.
 */
class SellAI_Returns_Privacy {

	const PER_PAGE = 20;

	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers',   [ __CLASS__, 'register_eraser' ] );
	}

	/**
	 * @param  array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['sell-ai-returns'] = [
			'exporter_friendly_name' => __( 'Sell.AI Returns — zgłoszenia', 'sell-ai-returns' ),
			'callback'               => [ __CLASS__, 'export' ],
		];
		return $exporters;
	}

	/**
	 * @param  array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['sell-ai-returns'] = [
			'eraser_friendly_name' => __( 'Sell.AI Returns — zgłoszenia', 'sell-ai-returns' ),
			'callback'             => [ __CLASS__, 'erase' ],
		];
		return $erasers;
	}

	// ── Export ────────────────────────────────────────────────────────────────

	/**
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email_address, int $page = 1 ): array {
		$requests = SellAI_Returns_Repository::get_by_email( $email_address, self::PER_PAGE, $page );
		$items    = [];
		$tz       = wp_timezone();

		foreach ( $requests as $request ) {
			$pairs = [
				__( 'Numer zgłoszenia', 'sell-ai-returns' )        => $request->get_formatted_number(),
				__( 'Data i godzina złożenia', 'sell-ai-returns' ) => $request->created_at->setTimezone( $tz )->format( 'd.m.Y H:i' ),
				__( 'Termin odpowiedzi', 'sell-ai-returns' )       => $request->deadline_at?->setTimezone( $tz )->format( 'd.m.Y H:i' ),
				__( 'Data rozpatrzenia', 'sell-ai-returns' )       => $request->resolved_at?->setTimezone( $tz )->format( 'd.m.Y H:i' ),
				__( 'Zamówienie', 'sell-ai-returns' )              => $request->order_id ? '#' . $request->order_id : '',
				__( 'Typ zgłoszenia', 'sell-ai-returns' )          => $request->get_type_label(),
				__( 'Status', 'sell-ai-returns' )                  => $request->get_status_label(),
				__( 'Imię i nazwisko', 'sell-ai-returns' )         => $request->customer_name,
				__( 'E-mail', 'sell-ai-returns' )                  => $request->customer_email,
				__( 'Opis', 'sell-ai-returns' )                    => $request->description,
				__( 'Produkty', 'sell-ai-returns' )                => implode( ', ', array_filter( array_map(
					static fn( $product ) => is_array( $product ) ? (string) ( $product['name'] ?? '' ) : '',
					$request->get_products()
				) ) ),
				__( 'Załączniki', 'sell-ai-returns' )              => implode( ', ', array_map(
					static fn( array $attachment ) => (string) $attachment['file_name'],
					SellAI_Returns_Repository::get_attachments( $request->id )
				) ),
				__( 'Wiadomości od sklepu', 'sell-ai-returns' )    => implode( "\n\n", array_map(
					static fn( array $note ) => (string) $note['content'],
					array_filter(
						SellAI_Returns_Repository::get_notes( $request->id ),
						static fn( array $note ) => ! empty( $note['is_customer_visible'] )
					)
				) ),
			];

			$data = [];
			foreach ( $pairs as $name => $value ) {
				if ( null !== $value && '' !== $value ) {
					$data[] = [ 'name' => $name, 'value' => $value ];
				}
			}

			$items[] = [
				'group_id'    => 'sell-ai-returns',
				'group_label' => __( 'Zgłoszenia zwrotów i reklamacji', 'sell-ai-returns' ),
				'item_id'     => 'sell-ai-returns-' . $request->id,
				'data'        => $data,
			];
		}

		return [
			'data' => $items,
			'done' => count( $requests ) < self::PER_PAGE,
		];
	}

	// ── Erase ─────────────────────────────────────────────────────────────────

	/**
	 * Anonymised rows no longer match the email, so every call reads the first page.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email_address, int $page = 1 ): array {
		$requests = SellAI_Returns_Repository::get_by_email( $email_address, self::PER_PAGE );
		$removed  = false;
		$retained = false;

		foreach ( $requests as $request ) {
			foreach ( SellAI_Returns_Repository::get_attachments( $request->id ) as $attachment ) {
				SellAI_Returns_Repository::delete_attachment( (int) $attachment['id'] );
			}

			$updated = SellAI_Returns_Repository::update( $request->id, [
				'customer_name'  => __( 'Usunięto', 'sell-ai-returns' ),
				'customer_email' => 'deleted-' . $request->id . '@anon.invalid',
				'description'    => __( '[usunięto]', 'sell-ai-returns' ),
			] );

			if ( $updated ) {
				$removed = true;
			} else {
				$retained = true;
			}
		}

		return [
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained
				? [ __( 'Nie udało się zanonimizować części zgłoszeń Sell.AI Returns.', 'sell-ai-returns' ) ]
				: [],
			'done'           => $retained || count( $requests ) < self::PER_PAGE,
		];
	}
}
