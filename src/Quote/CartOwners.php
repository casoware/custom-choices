<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\OtherOwners;
use WC_Cart;
use WeakMap;

/**
 * Whether another plugin charges for the main products of the groups in the cart.
 *
 * The groups are evaluated one after the other. The first question therefore reads the answers for all of them, so that
 * a long cart costs as many statements as a short one. Each answer is given out once: whoever evaluates a group again
 * later in the request, for example to change it, reads the store again.
 */
final class CartOwners {
	/** @var WeakMap<WC_Cart, array<string, bool>> Answers that nobody has asked for yet, by group and product. */
	private WeakMap $answers;

	public function __construct( private readonly OtherOwners $owners ) {
		$this->answers = new WeakMap();
	}

	/**
	 * @param int    $product_id The main product of the group.
	 * @param string $group_id   The group can also be one that was removed.
	 */
	public function charge_for( int $product_id, string $group_id ): bool {
		if ( null === WC()->cart ) {
			return array() !== $this->owners->charging_for( array( $product_id ) );
		}

		$cart    = WC()->cart;
		$key     = "$group_id $product_id";
		$answers = $this->answers[ $cart ] ?? array();

		if ( ! isset( $answers[ $key ] ) ) {
			$hosts   = array( $key => $product_id ) + self::hosts( $cart );
			$owned   = $this->owners->charging_for( array_values( array_unique( $hosts ) ) );
			$answers = array_map( static fn( int $id ): bool => in_array( $id, $owned, true ), $hosts );
		}

		$is_owned = $answers[ $key ];
		unset( $answers[ $key ] );
		$this->answers[ $cart ] = $answers;

		return $is_owned;
	}

	/**
	 * @return array<string, int> Product by group and product, of every row that belongs to a group.
	 */
	private static function hosts( WC_Cart $cart ): array {
		$hosts = array();

		foreach ( $cart->cart_contents as $row ) {
			$group = CartRows::group_of( $row );

			// Only the row of the main product keeps the selection.
			if ( null !== $group && isset( $row[ CartRows::KEY ]['selection'] ) ) {
				$hosts[ "$group {$row['product_id']}" ] = (int) $row['product_id'];
			}
		}

		return $hosts;
	}
}
