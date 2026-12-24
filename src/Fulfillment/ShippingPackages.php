<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Abstract_Order;
use WC_Order_Item_Product;

/**
 * What the ways of shipping get to see of a group: the goods as they are packed.
 *
 * | Row       | In the package                                                                                       |
 * |-----------|------------------------------------------------------------------------------------------------------|
 * | installed | Leaves it. Its amounts after coupons go to the row of the host and so to the value of that package.  |
 * |           | Its weight does not: it is part of the weight of the host.                                           |
 * | loose     | Stays, like the host and every ordinary row                                                          |
 * | service   | Leaves it, with its amounts                                                                          |
 *
 * A part of a host that is itself not shipped is packed like a loose one, because nothing else contains it.
 *
 * Only the packages are changed, never the rows of the cart or a product.
 */
final readonly class ShippingPackages {
	/** After extensions that sort the cart into packages. Those that come later get complete packages. */
	private const PRIORITY = 1000;

	/** What WooCommerce calculates for a row; `line_tax_data` has the taxes by rate. */
	private const AMOUNTS = array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax', 'line_tax_data' );

	public function __construct( private SnapshotRepository $snapshots ) {}

	public function register(): void {
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'pack' ), self::PRIORITY );
		add_filter( 'woocommerce_cart_needs_shipping', array( $this, 'cart_needs_shipping' ), self::PRIORITY );
		add_filter( 'woocommerce_order_needs_shipping', array( $this, 'order_needs_shipping' ), self::PRIORITY, 2 );
	}

	/** An extension can hand over anything; what is no package stays as it is. */
	public function pack( mixed $packages ): mixed {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$hosts  = self::hosts( $packages );
		$packed = $packages;
		$moved  = array();

		foreach ( $packages as $index => $package ) {
			foreach ( self::rows( $package ) as $key => $row ) {
				$is_service = self::is( 'virtual', $row );
				$places     = self::is( 'installed', $row ) ? $hosts[ $row['cwchoice']['group'] ] ?? array() : array();

				if ( ! $is_service && array() === $places ) {
					continue;
				}

				unset( $packed[ $index ]['contents'][ $key ] );
				$moved[ $index ] = ( $moved[ $index ] ?? 0.0 ) - (float) ( $row['line_total'] ?? 0 );

				foreach ( $places as list( $place, $host_key, $share ) ) {
					$packed[ $place ]['contents'][ $host_key ] = self::with_amounts( $packed[ $place ]['contents'][ $host_key ], $row, $share );

					$moved[ $place ] = ( $moved[ $place ] ?? 0.0 ) + (float) ( $row['line_total'] ?? 0 ) * $share;
				}
			}
		}

		foreach ( $moved as $index => $amount ) {
			$cost = $packages[ $index ]['contents_cost'] ?? array_sum( array_column( self::rows( $packages[ $index ] ), 'line_total' ) );

			// Without a transfer the value stays as it was, to the last binary digit.
			$packed[ $index ]['contents_cost'] = 0.0 === $amount ? $cost : NumberUtil::round( (float) $cost + $amount, wc_get_rounding_precision() );
		}

		return self::without_emptied( $packed, array_keys( $moved ) );
	}

	/** Services are no reason to ask for an address, even if their product is one that WooCommerce would ship. */
	public function cart_needs_shipping( mixed $needs_shipping ): mixed {
		if ( true !== $needs_shipping ) {
			return $needs_shipping;
		}

		$rows     = WC()->cart->get_cart_contents();
		$services = array_filter( $rows, static fn( array $row ): bool => self::is( 'virtual', $row ) );

		return array() === $services || array() !== array_filter( array_diff_key( $rows, $services ), static fn( array $row ): bool => $row['data']->needs_shipping() );
	}

	/** The same for an order, by what was recorded. */
	public function order_needs_shipping( mixed $needs_shipping, mixed $order ): mixed {
		if ( true !== $needs_shipping || ! $order instanceof WC_Abstract_Order ) {
			return $needs_shipping;
		}

		$has_service = false;

		foreach ( $order->get_items() as $item ) {
			$path = ItemMeta::of( $item )?->path;

			if ( null !== $path && 'virtual' === ( $this->snapshots->of_item( $item )?->lines()[ $path ]['fulfillment'] ?? null ) ) {
				$has_service = true;
			} elseif ( $item instanceof WC_Order_Item_Product ) {
				$product = $item->get_product();

				if ( is_object( $product ) && $product->needs_shipping() ) {
					return true;
				}
			}
		}

		return ! $has_service;
	}

	/**
	 * Where the main products are. An extension can divide the units of a row among packages; each then has its share of
	 * the parts.
	 *
	 * @param array<mixed> $packages
	 * @return array<string, non-empty-list<array{int|string, int|string, float}>> Package, key of the row and share of
	 *                                                                             the units, by group.
	 */
	private static function hosts( array $packages ): array {
		$places = array();

		foreach ( $packages as $index => $package ) {
			foreach ( self::rows( $package ) as $key => $row ) {
				$group = $row['cwchoice']['group'] ?? null;
				$units = (float) ( $row['quantity'] ?? 0 );

				if ( is_string( $group ) && $units > 0 && Group::HOST === ( $row['cwchoice']['path'] ?? null ) ) {
					$places[ $group ][] = array( $index, $key, $units );
				}
			}
		}

		foreach ( $places as $group => $own ) {
			$units            = array_sum( array_column( $own, 2 ) );
			$places[ $group ] = array_map( static fn( array $place ): array => array( $place[0], $place[1], $place[2] / $units ), $own );
		}

		return $places;
	}

	/**
	 * @return array<array<string, mixed>> The rows of a package. None when it is not one.
	 */
	private static function rows( mixed $package ): array {
		$contents = is_array( $package ) ? $package['contents'] ?? null : null;

		return is_array( $contents ) ? array_filter( $contents, is_array( ... ) ) : array();
	}

	/**
	 * Whether a row is a part of a group that is supplied in this way.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function is( string $fulfillment, array $row ): bool {
		$facts = $row['cwchoice'] ?? null;

		return is_array( $facts ) && is_string( $facts['group'] ?? null ) && ( $facts['fulfillment'] ?? null ) === $fulfillment;
	}

	/**
	 * Add the amounts of a part to those of its host, so that the rows of a package still add up to its value.
	 *
	 * @param array<string, mixed> $host
	 * @param array<string, mixed> $part
	 * @return array<string, mixed>
	 */
	private static function with_amounts( array $host, array $part, float $share ): array {
		foreach ( array_intersect( self::AMOUNTS, array_keys( $host ), array_keys( $part ) ) as $name ) {
			$host[ $name ] = self::sum( $host[ $name ], $part[ $name ], $share );
		}

		return $host;
	}

	/** Of two amounts, or of two lists of amounts by key. */
	private static function sum( mixed $amount, mixed $added, float $share ): mixed {
		if ( ! is_array( $amount ) ) {
			return (float) $amount + ( is_scalar( $added ) ? (float) $added * $share : 0.0 );
		}

		foreach ( is_array( $added ) ? $added : array() as $key => $more ) {
			$amount[ $key ] = self::sum( $amount[ $key ] ?? ( is_array( $more ) ? array() : 0.0 ), $more, $share );
		}

		return $amount;
	}

	/**
	 * Drop packages that have nothing left. The last one stays, as WooCommerce has one for a cart without goods, too.
	 *
	 * @param array<mixed>     $packages
	 * @param list<int|string> $changed Keys of the packages that rows were taken from.
	 * @return array<mixed>
	 */
	private static function without_emptied( array $packages, array $changed ): array {
		$kept = $packages;

		foreach ( $changed as $index ) {
			if ( array() === $kept[ $index ]['contents'] && count( $kept ) > 1 ) {
				unset( $kept[ $index ] );
			}
		}

		// Extensions count on the first package having the key 0.
		return array_is_list( $packages ) ? array_values( $kept ) : $kept;
	}
}
