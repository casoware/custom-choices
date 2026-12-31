<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\EarlierBuild;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Quote\ChoiceText;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\Presentation;
use Casoware\CustomChoices\Quote\PriceText;

/**
 * Every difference between a configured product of an earlier order and what the same choices buy now, in words.
 *
 * Amounts are compared before coupons, as the shop displays them now. What is wrong with the choices themselves, such
 * as a part that is out of stock, is said by the form.
 */
final class ReorderChanges {
	/**
	 * @param Offer                                   $offer   For the choices that are left.
	 * @param list<array{path: string, text: string}> $removed Choices that the form had to leave out, see Dependents.
	 * @param list<array{path: string, text: string}> $adjusted Numbers that took the only value there is now.
	 * @return array{order: string, texts: list<string>}
	 */
	public static function of( EarlierBuild $build, Offer $offer, array $removed, array $adjusted = array() ): array {
		$gone  = array_column( $removed, 'path' );
		$texts = array_column( $removed, 'text' );

		array_push( $texts, ...self::host( $build, $offer ), ...self::answers( $build, $offer, $gone ) );

		// Without a price there are no lines to compare. The form says why at each choice, except where it has no field.
		$rest = $offer->is_valid() ? self::lines( $build, $offer, $gone ) : array( ...array_column( $adjusted, 'text' ), __( 'It cannot be ordered like this at the moment. Please check the choices below.', 'casoware-custom-choices' ) );
		array_push( $texts, ...$rest );

		return array(
			'order' => $build->order,
			'texts' => array_values( array_unique( $texts ) ),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function host( EarlierBuild $build, Offer $offer ): array {
		$host = array_column( $build->lines, null, 'path' )[ Group::HOST ] ?? null;

		return null === ( $host['product']['variationId'] ?? null ) || null === $offer->plan || null !== $offer->plan->selection->variation_id
			? array()
			: array(
				sprintf(
					/* translators: %s: name of a product, with the attributes that were ordered. */
					__( '%s is not available now. Please choose another version of the product.', 'casoware-custom-choices' ),
					$host['name']
				),
			);
	}

	/**
	 * @param list<string> $gone Paths of controls whose answers were left out with a reason. Gets those without one.
	 * @return list<string>
	 */
	private static function answers( EarlierBuild $build, Offer $offer, array &$gone ): array {
		$texts   = array();
		$current = array_column( $offer->plan->answers ?? array(), null, 'path' );
		$asked   = array_column( array_filter( $offer->plan?->form() ?? array(), static fn( array $control ): bool => $control['visible'] && $control['enabled'] ), 'path' );

		foreach ( $build->answers as $before ) {
			// The order only knows that there was one.
			if ( true === ( $before['erased'] ?? false ) ) {
				$texts[] = sprintf(
					in_array( $before['path'], $asked, true )
						/* translators: %s: a question. */
						? __( '%s: your answer is no longer stored with the order. Please enter it again.', 'casoware-custom-choices' )
						/* translators: %s: a question. */
						: __( '%s: your answer could not be taken over.', 'casoware-custom-choices' ),
					$before['label']
				);
				continue;
			}

			$old = AnswerText::of( $before, $build->currency, $build->decimals );
			$new = isset( $current[ $before['path'] ] ) ? AnswerText::of( $current[ $before['path'] ]->to_array(), $build->currency, $build->decimals ) : '';

			if ( $old === $new || '' === $old || false === $before['value'] || in_array( strtok( $before['path'], '/' ), $gone, true ) ) {
				continue;
			}

			if ( '' === $new ) {
				$gone[]  = (string) strtok( $before['path'], '/' );
				$texts[] = false === ( $before['private'] ?? true )
					? sprintf(
						/* translators: 1: a question, 2: the answer in an earlier order. */
						__( '%1$s: "%2$s" could not be taken over.', 'casoware-custom-choices' ),
						$before['label'],
						$old
					)
					: sprintf(
						/* translators: %s: a question. */
						__( '%s: your answer could not be taken over.', 'casoware-custom-choices' ),
						$before['label']
					);
			} else {
				/* translators: 1: a question, 2: the answer as it is called now, 3: as it was called. */
				$texts[] = sprintf( __( '%1$s: "%2$s" instead of "%3$s"', 'casoware-custom-choices' ), $before['label'], $new, $old );
			}
		}

		return $texts;
	}

	/**
	 * @param list<string> $gone
	 * @return list<string>
	 */
	private static function lines( EarlierBuild $build, Offer $offer, array $gone ): array {
		$texts  = array();
		$plan   = $offer->plan;
		$before = array_column( $build->lines, null, 'path' );
		$after  = array_column( array_map( static fn( object $line ): array => $line->to_array(), $plan->lines ?? array() ), null, 'path' );
		$prices = new PriceText( $build->decimals );
		$amount = static fn( array $line ): int => $prices->displayed( $line['amount'], self::id( $line ) );

		$names = self::choices( $build, $offer );
		$name  = static fn( array $line, int $time = 0 ): string => $names[ $line['path'] ][ $time ] ?? $line['name'];

		foreach ( $before as $path => $line ) {
			// With a choice that was just named, its products go without saying.
			if ( ! isset( $after[ $path ] ) && ! in_array( strtok( $path, '/' ), $gone, true ) && ! in_array( $line['node'], $gone, true ) ) {
				/* translators: %s: name of a product. */
				$texts[] = sprintf( __( 'No longer included: %s', 'casoware-custom-choices' ), $name( $line, 1 ) );
			}
		}

		$is_comparable = null !== $plan && array( $plan->prices->currency, $plan->prices->decimals, $plan->prices->tax_included ) === array( $build->currency, $build->decimals, $build->tax_included );

		if ( ! $is_comparable ) {
			$texts[] = __( 'The shop calculates its prices in another way now. The prices of your order cannot be compared with them.', 'casoware-custom-choices' );
		}

		$more = array();

		foreach ( $after as $path => $line ) {
			$old = $before[ $path ] ?? null;

			if ( null === $old ) {
				/* translators: %s: name of a product. */
				$texts[] = sprintf( __( 'New: %s', 'casoware-custom-choices' ), $name( $line ) );
				continue;
			}

			if ( self::id( $old ) !== self::id( $line ) || array() !== array_diff_assoc( (array) $old['product']['attributes'], (array) $line['product']['attributes'] ) ) {
				$texts[] = isset( $names[ $path ] )
					/* translators: %s: a choice. */
					? sprintf( __( '%s has changed.', 'casoware-custom-choices' ), $name( $line ) )
					/* translators: 1: name of a product, 2: the product that was ordered. */
					: sprintf( __( '%1$s instead of %2$s', 'casoware-custom-choices' ), $line['name'], $old['name'] );
			}

			if ( $old['units'] !== $line['units'] ) {
				/* translators: 1: name of a product, 2 and 3: number of units. */
				$texts[] = sprintf( __( '%1$s: %2$s units instead of %3$s', 'casoware-custom-choices' ), $name( $line ), number_format_i18n( $line['units'] ), number_format_i18n( $old['units'] ) );
			}

			if ( $is_comparable && isset( $names[ $path ] ) && null !== ChoiceText::control_of( $path, $plan )?->reference ) {
				$more[ $name( $line ) ] = ( $more[ $name( $line ) ] ?? 0 ) + $amount( $line ) - $amount( $old );
			} elseif ( $is_comparable && $amount( $old ) !== $amount( $line ) ) {
				$texts[] = self::price( $name( $line ), $prices->write( $amount( $line ) ), $prices->write( $amount( $old ) ) );
			}
		}

		foreach ( array_filter( $more ) as $choice => $difference ) {
			$texts[] = $prices->changed( (string) $choice, $difference );
		}

		$totals = array_map( static fn( array $lines ): int => array_sum( array_map( $amount, $lines ) ), array( $after, $before ) );

		if ( $is_comparable && $totals[0] !== $totals[1] ) {
			$texts[] = self::price( __( 'Subtotal', 'casoware-custom-choices' ), ...array_map( $prices->write( ... ), $totals ) );
		}

		return $texts;
	}

	/**
	 * What the shopper calls the products that an answer adds, now and as it was ordered. Their names are not known on the
	 * page.
	 *
	 * @return array<string, array{string, string}> By path.
	 */
	private static function choices( EarlierBuild $build, Offer $offer ): array {
		$names   = array();
		$picked  = array_column( json_decode( $build->selection, true )['choices'] ?? array(), 'path' );
		$items   = array_column( array_filter( $build->lines, static fn( array $line ): bool => $line['asItem'] ?? false ), 'path' );
		$answers = array_column( $build->answers, null, 'path' );

		foreach ( $build->lines as $line ) {
			if ( null === Presentation::shown_in( $line['path'], $picked, $items ) ) {
				continue;
			}

			$owner  = Group::owner_of( $line['path'] );
			$answer = $answers[ ( Group::HOST === $owner ? '' : "$owner/" ) . $line['node'] ] ?? null;
			$labels = null === $answer || false !== ( $answer['private'] ?? true ) ? '' : implode( ', ', $answer['labels'] );
			/* translators: 1: a question, 2: the answer. */
			$before = '' === $labels ? $line['label'] : sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $line['label'], $labels );

			$names[ $line['path'] ] = array( $before, $before );
		}

		foreach ( $offer->plan->lines ?? array() as $line ) {
			$is_choice = null !== Presentation::shown_in( $line->path, array_column( $offer->plan->selection->choices, 'path' ), $offer->plan->items() );
			$text      = $is_choice ? ChoiceText::of( $line->path, $offer->plan )?->text() : null;

			if ( null !== $text ) {
				$names[ $line->path ] = array( $text, $names[ $line->path ][1] ?? $text );
			} elseif ( ! $is_choice && isset( $names[ $line->path ] ) ) {
				// A choice then, an item now.
				$names[ $line->path ][0] = $line->name;
			}
		}

		return $names;
	}

	private static function price( string $what, string $now, string $before ): string {
		/* translators: 1: name of a product, 2: price now, 3: price in an earlier order. */
		return sprintf( __( '%1$s: %2$s instead of %3$s', 'casoware-custom-choices' ), $what, $now, $before );
	}

	/**
	 * @param array<string, mixed> $line
	 */
	private static function id( array $line ): int {
		return $line['product']['variationId'] ?? $line['product']['productId'];
	}
}
