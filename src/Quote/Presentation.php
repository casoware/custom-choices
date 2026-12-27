<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Evaluation\Occurrence;

/**
 * Whether shoppers see a part as an item, with a row of its own, or as a choice of another row. This is the only place
 * that decides it, and only what they see depends on it: every part is charged, taken from the stock and ordered alike.
 *
 * A product that the shopper picked is an item. A product that an answer adds is a choice: the answer says what it is,
 * and its price is part of the price of the product that the question is about. The question can say that it is an item.
 */
final class Presentation {
	/**
	 * The row that shows a part.
	 *
	 * @param string       $path   Of the part.
	 * @param list<string> $picked Paths of the products that the shopper picked in the same build: the choices of its selection.
	 * @param list<string> $items  Paths of the products whose question says that they are items, see Plan::items().
	 * @return string|null Path of the picked product that the question was about, or of the main product. Null for the main
	 *                     product itself and for an item.
	 */
	public static function shown_in( string $path, array $picked, array $items ): ?string {
		if ( Occurrence::HOST === $path || in_array( $path, $picked, true ) || in_array( $path, $items, true ) ) {
			return null;
		}

		$found = '';

		foreach ( $picked as $other ) {
			$found = str_starts_with( $path, "$other/" ) && strlen( $other ) > strlen( $found ) ? $other : $found;
		}

		return '' === $found ? Occurrence::HOST : $found;
	}
}
