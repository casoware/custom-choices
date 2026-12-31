<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\QuoteService;

/**
 * The defaults of the merchant, for questions that come into view: when the form opens, and whenever an answer shows a
 * question that was not there. A question that is in view belongs to the shopper, who may have emptied it.
 *
 * Only the form does this. A selection that comes without an answer is bought, or refused, without it.
 */
final readonly class Defaults {
	/** A default can show another question. What comes after the last round stays empty. */
	private const MAX_ROUNDS = 10;

	/** Questions whose defaults are looked at alone. A crafted request cannot ask for more work than that. */
	private const MAX_COMPARED = 20;

	public function __construct( private QuoteService $quotes, private Dependents $dependents ) {}

	/**
	 * @param string|null  $group The group in the cart that is edited.
	 * @param list<string> $shown Paths of the controls that the shopper has seen already.
	 * @return array{Submission, Offer} With the defaults, and what it costs then.
	 */
	public function fill( Submission $submission, Offer $offer, ?string $group, array $shown ): array {
		for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {
			$controls = array_values( array_filter( $offer->plan?->form() ?? array(), static fn( array $control ): bool => $control['visible'] && ! in_array( $control['path'], $shown, true ) ) );
			$filled   = $this->with( $controls, $submission, $group );

			if ( null === $filled ) {
				// One of them does not go with what the shopper chose. The others can.
				foreach ( array_slice( $controls, 0, self::MAX_COMPARED ) as $control ) {
					$alone  = $this->with( array( $control ), $filled[0] ?? $submission, $group );
					$filled = $alone ?? $filled;
				}
			}

			if ( null === $filled ) {
				break;
			}

			list( $submission, $offer ) = $filled;

			array_push( $shown, ...array_column( $controls, 'path' ) );
		}

		return array( $submission, $offer );
	}

	/**
	 * A default can rule out another one, which then goes. It never takes an answer away that was there before.
	 *
	 * @param list<array<string, mixed>> $controls
	 * @return array{Submission, Offer}|null Null when nothing can be preselected.
	 */
	private function with( array $controls, Submission $submission, ?string $group ): ?array {
		$filled = $submission->with_defaults( $controls );

		if ( null === $filled ) {
			return null;
		}

		list( $left, $offer ) = $this->dependents->clear( $filled, $this->quotes->quote( $filled->json(), $group ), $group );

		return $left->contains( $submission ) ? array( $left, $offer ) : null;
	}
}
