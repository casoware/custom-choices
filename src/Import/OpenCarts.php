<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Storage\Database;

/** Carts of shoppers who are still buying. */
final readonly class OpenCarts {
	/** Sessions that one statement reads. */
	private const SESSIONS = 1000;

	public function __construct( private Database $database ) {}

	/**
	 * How many sessions that have not expired hold a product, with or without options. A cart is a serialized text, so
	 * the ID stands in it as WooCommerce writes it. A text of a shopper that looks the same is counted too, which only
	 * makes the warning come once too often.
	 *
	 * Saved carts of customers without a session do not count. They are checked again when the customer returns.
	 */
	public function with_product( int $product_id ): int {
		return $this->holding( "%\"product_id\";i:$product_id;%" );
	}

	/** How many such sessions hold a configured product, counted in the same way. */
	public function with_groups(): int {
		return $this->holding( '%"cwchoice";a:%' );
	}

	/** How many such sessions hold a product with choices of the other plugin, which writes an empty list to all others. */
	public function with_old_choices(): int {
		return $this->holding( '%"addons";a:_:{i:%' );
	}

	private function holding( string $pattern ): int {
		$table = Database::store_table( 'woocommerce_sessions' );
		$count = 0;
		$from  = 0;

		do {
			$next   = $this->database->value( 'SELECT session_id FROM %i WHERE session_id >= %d ORDER BY session_id LIMIT 1 OFFSET %d', $table, $from, self::SESSIONS );
			$count += (int) $this->database->value(
				'SELECT COUNT(*) FROM %i WHERE session_id >= %d AND session_id < %d AND session_expiry > %d AND session_value LIKE %s',
				$table,
				$from,
				$next ?? PHP_INT_MAX,
				Clock::now()->getTimestamp(),
				$pattern
			);
			$from   = (int) $next;
		} while ( null !== $next );

		return $count;
	}
}
