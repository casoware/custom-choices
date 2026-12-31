<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\QuoteService;

/**
 * Takes answers out of the form that other answers made impossible: of a control that a rule hides or disables, and
 * options and products that a rule refuses or that are no longer offered. Each comes with the reason for the shopper.
 *
 * It never puts another choice in the place of one, and it leaves alone whatever is only wrong or out of stock. A
 * purchase with such an answer is refused all the same; this is only about what the form shows next.
 *
 * The one exception is a number of units that only the merchant decides. The form has no field for it, so an older
 * number takes the value of today, and the shopper reads it.
 *
 * @phpstan-type Refusal array{path: string, option: string|null, choices: string|null, text: string, preset?: string}
 * @phpstan-type Removed array{path: string, text: string, preset?: string}
 */
final readonly class Dependents {
	/** Each round takes out at least one answer. What is left after the last one is refused with its message. */
	private const MAX_ROUNDS = 10;

	/** Rounds that look at each refusal alone. A crafted request cannot ask for more work than that. */
	private const MAX_COMPARING = 3;

	/** Refusals that are looked at alone. More of them at once come from one rule, or from no form at all. */
	private const MAX_COMPARED = 20;

	public function __construct( private QuoteService $quotes ) {}

	/**
	 * @param string|null $group The group in the cart that is edited.
	 * @return array{Submission, Offer, list<Removed>, list<Removed>} What is left, what it costs, what went, and the units
	 *                                                                that took the only number there is. An answer that went
	 *                                                                with its question, and was no more than the default,
	 *                                                                has its path as `preset`.
	 */
	public function clear( Submission $submission, Offer $offer, ?string $group ): array {
		$removed  = array();
		$adjusted = array();

		for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {
			$refusals = self::refusals( $submission, $offer );

			if ( array() === $refusals ) {
				$units = self::outdated_units( $submission, $offer );

				if ( array() === $units ) {
					break;
				}

				foreach ( $units as $path => list( $number, $text ) ) {
					$submission = $submission->with_units( $path, $number );
					$adjusted[] = array(
						'path' => (string) strtok( $path, '/' ),
						'text' => $text,
					);
				}

				$offer = $this->quotes->quote( $submission->json(), $group );
				continue;
			}

			foreach ( $round < self::MAX_COMPARING ? $this->certain( $refusals, $submission, $group ) : $refusals as $refusal ) {
				$submission = self::without( $submission, $refusal );
				$removed[]  = array(
					'path' => (string) strtok( $refusal['path'], '/' ),
					'text' => $refusal['text'],
				) + array_intersect_key( $refusal, array( 'preset' => true ) );
			}

			$offer = $this->quotes->quote( $submission->json(), $group );
		}

		return array( ...$this->clear_attributes( $submission, $offer, $group, $removed ), $adjusted );
	}

	/**
	 * Chosen products with another number of units than the only one that is possible.
	 *
	 * @return array<string, array{int, string}> That number and what to say, by path.
	 */
	private static function outdated_units( Submission $submission, Offer $offer ): array {
		$found = array();

		foreach ( $offer->plan?->form() ?? array() as $control ) {
			$units = $control['units'] ?? null;

			if ( null === $units || $units['min'] !== $units['max'] || ! $control['visible'] || ! $control['enabled'] ) {
				continue;
			}

			foreach ( $submission->choices( $control['path'] ) as $path => $choice ) {
				$old = $choice->units ?? null;

				if ( $old === $units['min'] || ! is_int( $old ) ) {
					continue;
				}

				$name   = self::part( $control['label'], $control['multiple'] ? self::product_of( $choice, $control['products'] )['name'] ?? '' : '' );
				$found += array(
					$path => array(
						$units['min'],
						sprintf(
							'host' === $units['per']
								/* translators: 1: name of a choice, 2: number of units now, 3: number of units before. */
								? __( '%1$s: %2$s for each main product instead of %3$s', 'casoware-custom-choices' )
								/* translators: 1: name of a choice, 2: number of units now, 3: number of units before. */
								: __( '%1$s: %2$s in total instead of %3$s', 'casoware-custom-choices' ),
							$name,
							number_format_i18n( $units['min'] ),
							number_format_i18n( $old )
						),
					),
				);
			}
		}

		return $found;
	}

	/**
	 * The refusals that do not depend on another refused answer. When A excludes B and B excludes C, then C can stay
	 * as soon as B is gone.
	 *
	 * @param non-empty-list<Refusal> $refusals
	 * @return non-empty-list<Refusal>
	 */
	private function certain( array $refusals, Submission $submission, ?string $group ): array {
		if ( 1 === count( $refusals ) || count( $refusals ) > self::MAX_COMPARED ) {
			return $refusals;
		}

		$certain = array();

		foreach ( $refusals as $index => $refusal ) {
			$rest = array_reduce( array_values( array_diff_key( $refusals, array( $index => true ) ) ), self::without( ... ), $submission );

			// Without the others, another rule can be the reason.
			foreach ( self::refusals( $rest, $this->quotes->quote( $rest->json(), $group ) ) as $still ) {
				if ( array( $refusal['path'], $refusal['option'] ) === array( $still['path'], $still['option'] ) ) {
					$certain[] = $still;
				}
			}
		}

		return array() === $certain ? array( $refusals[0] ) : $certain;
	}

	/**
	 * Attributes of a product that no answer adds any more, such as its color.
	 *
	 * @param list<Removed> $removed
	 * @return array{Submission, Offer, list<Removed>}
	 */
	private function clear_attributes( Submission $submission, Offer $offer, ?string $group, array $removed ): array {
		$given = $submission->attributes_of_answers();

		if ( null === $offer->plan || array() === $given ) {
			return array( $submission, $offer, $removed );
		}

		$added = array();

		foreach ( $offer->plan->form() as $control ) {
			$slash = strrpos( $control['path'], '/' );
			$scope = false === $slash ? '' : substr( $control['path'], 0, $slash + 1 );

			foreach ( self::added_products( $control, $submission->answer( $control['path'] ) ) as $product ) {
				$added[] = $scope . $product['role'];
			}
		}

		$stale = array_diff_key( $given, array_flip( $added ) );

		if ( array() === $stale ) {
			return array( $submission, $offer, $removed );
		}

		// With an answer that was just named, its attributes go without saying.
		foreach ( array() === $removed ? $stale : array() as $axes ) {
			foreach ( $axes as $axis ) {
				$removed[] = array(
					'path' => '',
					'text' => self::text( wc_attribute_label( $axis ), __( 'belongs to a product that is not chosen.', 'casoware-custom-choices' ) ),
				);
			}
		}

		$submission = $submission->with_attributes_of( $added );

		return array( $submission, $this->quotes->quote( $submission->json(), $group ), $removed );
	}

	/**
	 * @param array<string, mixed> $control
	 * @return list<array<string, mixed>>
	 */
	private static function added_products( array $control, mixed $answer ): array {
		if ( ! $control['visible'] || ! self::is_answer( $answer ) ) {
			return array();
		}

		if ( isset( $control['options'] ) ) {
			return array_merge( ...array_column( array_filter( $control['options'], static fn( array $option ): bool => in_array( $option['id'], (array) $answer, true ) ), 'products' ) );
		}

		// Zero units of a product are none.
		return array_values( array_filter( in_array( $control['kind'], FormView::LISTS, true ) ? array() : $control['products'] ?? array(), static fn( array $product ): bool => 'answer' !== $product['per'] || 1 === preg_match( '/[1-9]/', (string) $answer ) ) );
	}

	/**
	 * In display order.
	 *
	 * @return list<Refusal>
	 */
	private static function refusals( Submission $submission, Offer $offer ): array {
		$form     = array_column( $offer->plan?->form() ?? array(), null, 'path' );
		$refusals = array();
		$inside   = array();

		foreach ( $offer->plan->controls ?? array() as $view ) {
			$control = $form[ $view->path ];
			$answer  = $submission->answer( $view->path );
			$choices = in_array( $view->kind, FormView::LISTS, true ) ? $submission->choices( $view->path ) : array();

			// Questions about a product go with it.
			if ( array() !== array_filter( $inside, static fn( string $path ): bool => str_starts_with( $view->path, "$path/" ) ) ) {
				continue;
			}

			if ( ! $view->visible || ! $view->enabled ) {
				if ( array() !== $choices ) {
					$inside[]   = $view->path;
					$refusals[] = self::refusal( $view->path, null, $view->path, self::text( $view->label, $view->reason ) );
				} elseif ( self::is_answer( $answer ) ) {
					$refusals[] = self::refusal( $view->path, null, null, self::text( $view->label, $view->reason ) ) + ( ! $view->visible && $view->is_as_preset ? array( 'preset' => $view->path ) : array() );
				}

				continue;
			}

			foreach ( isset( $control['options'] ) && self::is_answer( $answer ) ? array_filter( (array) $answer, is_string( ... ) ) : array() as $id ) {
				$option = array_column( $control['options'], null, 'id' )[ $id ] ?? null;

				if ( null === $option || ! $option['enabled'] ) {
					$refusals[] = self::refusal( $view->path, $id, null, self::text( self::part( $view->label, $option['label'] ?? '' ), $option['reason'] ?? $view->hidden_options[ $id ] ?? self::withdrawn() ) );
				}
			}

			foreach ( $choices as $path => $choice ) {
				$product = self::product_of( $choice, $control['products'] );

				if ( null === $product || ! $product['enabled'] ) {
					$inside[]   = $path;
					$refusals[] = self::refusal( $path, null, $path, self::text( self::part( $view->label, $product['name'] ?? '' ), $product['reason'] ?? self::withdrawn() ) );
				}
			}
		}

		return $refusals;
	}

	/**
	 * @return Refusal
	 */
	private static function refusal( string $path, ?string $option, ?string $choices, string $text ): array {
		return array(
			'path'    => $path,
			'option'  => $option,
			'choices' => $choices,
			'text'    => $text,
		);
	}

	/**
	 * @param Refusal $refusal
	 */
	private static function without( Submission $submission, array $refusal ): Submission {
		return null === $refusal['choices'] ? $submission->without_answer( $refusal['path'], $refusal['option'] ) : $submission->without_choices( $refusal['choices'] );
	}

	/**
	 * @param list<array<string, mixed>> $products Of the slot.
	 * @return array<string, mixed>|null
	 */
	private static function product_of( object $choice, array $products ): ?array {
		foreach ( $products as $product ) {
			if ( ( $choice->productId ?? null ) === $product['productId'] && ( $choice->variationId ?? null ) === $product['variationId'] ) {
				return $product;
			}
		}

		return null;
	}

	/** "Off" is nothing that a rule would have to refuse. */
	private static function is_answer( mixed $answer ): bool {
		return is_string( $answer ) ? '' !== trim( $answer ) : ! in_array( $answer, array( null, false, array() ), true );
	}

	private static function part( string $label, string $name ): string {
		/* translators: 1: name of a list of options or products, 2: one of them. */
		return '' === $name ? $label : sprintf( __( '%1$s – %2$s', 'casoware-custom-choices' ), $label, $name );
	}

	private static function withdrawn(): string {
		return __( 'no longer offered.', 'casoware-custom-choices' );
	}

	/**
	 * @param string $reason Of the rule, which may have none.
	 */
	private static function text( string $label, string $reason ): string {
		/* translators: 1: a choice that was removed, 2: why. */
		return sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $label, '' === $reason ? __( 'not possible with your other choices.', 'casoware-custom-choices' ) : $reason );
	}
}
