<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\NativeEdits;
use Casoware\CustomChoices\Quote\CartRows;
use Casoware\CustomChoices\Quote\QuoteService;
use ReflectionProperty;
use RuntimeException;

/**
 * The cart engine of the running plugin, with its hooks, and what is in the cart. A second set of objects would not
 * know about the first.
 */
final class LiveCart {
	public static function groups(): GroupCart {
		$edits = null;

		foreach ( $GLOBALS['wp_filter']['woocommerce_cart_item_restored']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$owner = is_array( $callback['function'] ) ? $callback['function'][0] : null;
				$edits = $owner instanceof NativeEdits ? $owner : $edits;
			}
		}

		return self::part( $edits ?? throw new RuntimeException( 'The plugin does not listen to the cart.' ), 'groups' );
	}

	public static function quotes(): QuoteService {
		return self::part( self::groups(), 'quotes' );
	}

	/** Put a selection into the cart as a shopper who sees the current price. */
	public static function add( string $selection, ?string $request_id = null ): Group {
		$outcome = self::groups()->add( $request_id ?? wp_generate_uuid4(), $selection, self::fingerprint( $selection ) );

		return $outcome->group ?? throw new RuntimeException( (string) wp_json_encode( $outcome->rejection?->details() ) );
	}

	/** Of the current offer. */
	public static function fingerprint( string $selection, ?string $group_id = null ): string {
		return (string) self::quotes()->quote( $selection, $group_id )->plan?->quote_fingerprint;
	}

	/**
	 * What WooCommerce charges for each row of a group: path, product or variation, units, minor units.
	 *
	 * @return array<string, list<array{string, int, float|int, int}>> By group ID, in the order of the cart.
	 */
	public static function rows(): array {
		$rows = array();

		foreach ( WC()->cart->get_cart() as $row ) {
			$group = CartRows::group_of( $row );

			if ( null !== $group ) {
				$rows[ $group ][] = array( $row[ CartRows::KEY ]['path'], $row['variation_id'] ?: $row['product_id'], $row['quantity'], self::minor( $row['line_subtotal'] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			}
		}

		return $rows;
	}

	/**
	 * Units by product or variation of the rows without a group.
	 *
	 * @return array<int, float|int>
	 */
	public static function retail(): array {
		$units = array();

		foreach ( WC()->cart->get_cart() as $row ) {
			if ( null === CartRows::group_of( $row ) ) {
				$units[ $row['variation_id'] ?: $row['product_id'] ] = $row['quantity']; // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			}
		}

		return $units;
	}

	/** Cart key of a row. */
	public static function key( string $group_id, string $path ): string {
		foreach ( WC()->cart->get_cart() as $key => $row ) {
			if ( ( $row[ CartRows::KEY ]['group'] ?? null ) === $group_id && $path === $row[ CartRows::KEY ]['path'] ) {
				return $key;
			}
		}

		throw new RuntimeException( "No row $path" );
	}

	/** Minor units. */
	public static function minor( float|string $amount ): int {
		return (int) round( (float) $amount * 10 ** wc_get_price_decimals() );
	}

	private static function part( object $owner, string $name ): mixed {
		return ( new ReflectionProperty( $owner, $name ) )->getValue( $owner );
	}
}
