<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;

/**
 * An offer for the shopper, the same in the page and in the answer of the quote route. Nothing for staff is in it.
 */
final readonly class OfferView {
	/** After this time a client should ask again before it commits. */
	private const TTL_SECONDS = 300;

	public function __construct( private Offer $offer ) {}

	/**
	 * The answer of the quote route.
	 *
	 * @return array<string, mixed>
	 */
	public function quote(): array {
		$plan = $this->offer->plan;

		$quote = null === $plan ? array( 'valid' => false ) : $plan->quote() + array(
			'ttlSeconds' => self::TTL_SECONDS,
			'summary'    => $this->summary(),
			'controls'   => $this->controls(),
		);

		return array_replace( $quote, array( 'issues' => $this->issues() ) );
	}

	/**
	 * The controls in display order. `state` changes when anything about a control or the questions inside it does,
	 * except the answer and how much of a box it fills.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function controls(): array {
		$controls = $this->offer->plan?->form() ?? array();
		$states   = array();

		foreach ( $controls as $control ) {
			$top            = strtok( $control['path'], '/' );
			$states[ $top ] = md5( ( $states[ $top ] ?? '' ) . wp_json_encode( array_diff_key( $control, array( 'filled' => true ) ) ) );
		}

		return array_map( static fn( array $control ): array => $control + array( 'state' => $states[ strtok( $control['path'], '/' ) ] ), $controls );
	}

	/**
	 * The price in lines, as it is displayed: the main product first. What an answer adds is one line with the question
	 * and the answer, however many products that are, and without units, unless the question shows them as items. Null while there is no price.
	 *
	 * @return array{lines: list<array{path: string, label: string, name: string, units: int|null, price: string, notes: list<string>}>, total: string, suffix: string}|null
	 */
	public function summary(): ?array {
		$plan = $this->offer->plan;

		if ( null === $plan || ! $plan->is_valid() ) {
			return null;
		}

		$text    = new PriceText( $plan->prices->decimals );
		$picked  = array_column( $plan->selection->choices, 'path' );
		$items   = $plan->items();
		$amounts = array();
		$lines   = array();

		foreach ( $plan->lines as $line ) {
			$choice         = null === Presentation::shown_in( $line->path, $picked, $items ) ? null : ChoiceText::of( $line->path, $plan );
			$id             = $choice->id ?? "$line->path/";
			$amounts[ $id ] = ( $amounts[ $id ] ?? 0 ) + $text->displayed( $line->amount, $line->product->concrete_id() );
			$notes          = array( ...$lines[ $id ]['notes'] ?? array(), ...self::notes( $line, $text ) );
			$lines[ $id ]   = array(
				'path'  => $lines[ $id ]['path'] ?? $line->path,
				'label' => null === $choice ? $line->label : ( '' === $choice->answer ? '' : $choice->question ),
				'name'  => null === $choice ? $line->name : ( '' === $choice->answer ? $choice->question : $choice->answer ),
				'units' => null === $choice ? $line->units : null,
				'price' => 0 === $amounts[ $id ] && true !== $choice?->has_prices ? __( 'included', 'casoware-custom-choices' ) : $text->write( $amounts[ $id ] ),
				'notes' => array_values( array_unique( $notes ) ),
			);
		}

		return array(
			'lines'  => array_values( $lines ),
			'total'  => $text->write( array_sum( $amounts ) ),
			'suffix' => self::suffix( $plan ),
		);
	}

	/**
	 * What is wrong, with the message for each place. With `soldOut`, no other choice there helps, or nobody can buy the
	 * main product as it is.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function issues(): array {
		return array_map(
			fn( Issue $issue ): array => $issue->to_array() + array(
				'message' => IssueText::all( array( $issue ), $this->offer->plan )[0],
				'place'   => StockIssue::place( $issue, $this->offer->plan ),
				'soldOut' => array() !== OfferedProducts::missing( $issue, $this->offer->plan ) || StockIssue::is_host_sold_out( $issue, $this->offer->plan ),
			),
			$this->offer->issues
		);
	}

	/**
	 * @return list<string>
	 */
	private static function notes( Line $line, PriceText $text ): array {
		$notes = array();
		$saved = -( $line->charges['hostDeal'] ?? 0 );

		if ( $saved > 0 ) {
			/* translators: %s: amount of money. */
			$notes[] = sprintf( __( 'You save %s because of your choices.', 'casoware-custom-choices' ), $text->write( $text->displayed( $saved, $line->product->concrete_id() ) ) );
		}

		if ( $line->independent ) {
			$notes[] = __( 'Added to the cart as an item of its own.', 'casoware-custom-choices' );
		}

		if ( $line->backordered ) {
			$notes[] = __( 'Available on backorder.', 'casoware-custom-choices' );
		}

		return $notes;
	}

	/** The words that the shop adds to its prices. Those with an amount in them would need one per tax rate. */
	private static function suffix( Plan $plan ): string {
		$suffix = wc_tax_enabled() ? (string) get_option( 'woocommerce_price_display_suffix' ) : '';

		return array() === $plan->lines || str_contains( $suffix, '{' ) ? '' : trim( wp_strip_all_tags( $suffix ) );
	}
}
