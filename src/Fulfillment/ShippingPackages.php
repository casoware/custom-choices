<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Abstract_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * What the ways of shipping get to see of a group: the goods as they are packed. PackageGroup says how that is.
 *
 * | Row                         | In the package                                                                     |
 * |-----------------------------|------------------------------------------------------------------------------------|
 * | part in the host            | Leaves it. Its amounts after coupons go to the row of the host and so to the value |
 * |                             | of that package. Its weight does not: the weight of the host contains it.          |
 * | host that is a container    | Has a copy of its product with the weight, size and class of the container         |
 * | host that is not shipped    | Leaves it. Its amounts go to the parts that are shipped in its place.              |
 * | service                     | Leaves it, with its amounts                                                        |
 * | everything else             | Stays                                                                              |
 *
 * A part of a host that is itself not shipped is packed like a loose one, because nothing else contains it.
 *
 * Only the packages are changed, never the rows of the cart or a product. The weight of the whole cart, which some ways
 * of shipping read, is told as that of the packages.
 */
final readonly class ShippingPackages {
	/** After extensions that sort the cart into packages. Those that come later get complete packages. */
	private const PRIORITY = 1000;

	/** What WooCommerce calculates for a row; `line_tax_data` has the taxes by rate. */
	private const AMOUNTS = array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax', 'line_tax_data' );

	/** Decimals of a weight in the unit of the shop. What is behind them is noise of the sum. */
	private const WEIGHT_DECIMALS = 9;

	public function __construct( private SnapshotRepository $snapshots ) {}

	public function register(): void {
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'pack' ), self::PRIORITY );
		add_filter( 'woocommerce_cart_contents_weight', array( $this, 'weigh' ) );
		add_filter( 'woocommerce_cart_needs_shipping', array( $this, 'cart_needs_shipping' ), self::PRIORITY );
		add_filter( 'woocommerce_order_needs_shipping', array( $this, 'order_needs_shipping' ), self::PRIORITY, 2 );
	}

	/** An extension can hand over anything; what is no package stays as it is. */
	public function pack( mixed $packages ): mixed {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$rows   = array_map( self::rows( ... ), $packages );
		$groups = PackageGroup::read( $rows, WC()->cart->get_cart_contents() );
		$packed = $packages;
		$moved  = array();

		foreach ( $groups as $group ) {
			if ( null !== $group->outside && array() !== $group->container ) {
				list( $index, $key ) = $group->places[0];

				$packed[ $index ]['contents'][ $key ] = $group->outside;
				$moved[ $index ]                      = ( $moved[ $index ] ?? 0.0 ) + (float) ( $group->outside['line_total'] ?? 0 );
			} elseif ( null !== $group->outside ) {
				self::hand_over( $group->outside, $group->places, $packed, $moved );
			}
		}

		foreach ( $rows as $index => $own ) {
			foreach ( $own as $key => $row ) {
				$group = $groups[ PackageGroup::id( $row ) ?? '' ] ?? null;

				if ( null === $group || ! $group->leaves( $row ) ) {
					continue;
				}

				unset( $packed[ $index ]['contents'][ $key ] );
				$moved[ $index ] = ( $moved[ $index ] ?? 0.0 ) - (float) ( $row['line_total'] ?? 0 );

				if ( $group->counts( $row ) ) {
					self::hand_over( $row, $group->places, $packed, $moved );
				}
			}
		}

		foreach ( $groups as $group ) {
			foreach ( array() === $group->container ? array() : $group->places as list( $index, $key ) ) {
				$packed[ $index ]['contents'][ $key ]['data'] = self::container( $packed[ $index ]['contents'][ $key ]['data'] ?? null, $group->container );
			}
		}

		foreach ( $moved as $index => $amount ) {
			$cost = $packages[ $index ]['contents_cost'] ?? array_sum( array_column( $rows[ $index ], 'line_total' ) );

			// Without a transfer the value stays as it was, to the last binary digit.
			$packed[ $index ]['contents_cost'] = 0.0 === $amount ? $cost : NumberUtil::round( (float) $cost + $amount, wc_get_rounding_precision() );
		}

		return self::without_emptied( $packed, array_keys( $moved ) );
	}

	/**
	 * WooCommerce adds up all rows of the cart, installed parts as well. Rows that belong to no group stay in the sum as
	 * they are, and so does what another extension has changed about it.
	 */
	public function weigh( mixed $weight ): mixed {
		$rows = is_numeric( $weight ) ? array_filter( WC()->cart->get_cart_contents(), static fn( array $row ): bool => null !== PackageGroup::id( $row ) && $row['data'] instanceof WC_Product ) : array();

		if ( array() === $rows ) {
			return $weight;
		}

		$goods  = array_filter( $rows, static fn( array $row ): bool => $row['data']->needs_shipping() );
		$groups = PackageGroup::read( array( $goods ), $rows );
		$change = 0.0;

		foreach ( $rows as $key => $row ) {
			$group  = $groups[ (string) PackageGroup::id( $row ) ] ?? null;
			$is_box = null !== $group && array() !== $group->container && in_array( $key, array_column( $group->places, 1 ), true );
			$counts = $row['data']->has_weight() ? (float) $row['data']->get_weight() : 0.0;
			$packed = match ( true ) {
				$is_box && isset( $group->container['grams'] )               => (float) self::weight( $group->container ),
				$is_box                                                      => (float) $row['data']->get_weight(),
				isset( $goods[ $key ] ) && true !== $group?->leaves( $row ) => $counts,
				default                                                      => 0.0,
			};

			$change += ( $packed - $counts ) * (float) $row['quantity'];
		}

		return 0.0 === $change ? $weight : NumberUtil::round( (float) $weight + $change, self::WEIGHT_DECIMALS );
	}

	/** What is not shipped is no reason to ask for an address, even if its product is one that WooCommerce would ship. */
	public function cart_needs_shipping( mixed $needs_shipping ): mixed {
		if ( true !== $needs_shipping ) {
			return $needs_shipping;
		}

		$rows   = WC()->cart->get_cart_contents();
		$groups = PackageGroup::read( array( $rows ), $rows );
		$goods  = array_filter( $rows, static fn( array $row ): bool => ( $groups[ PackageGroup::id( $row ) ?? '' ] ?? null )?->ships( $row ) ?? true );

		return count( $goods ) === count( $rows ) || array() !== array_filter( $goods, static fn( array $row ): bool => $row['data']->needs_shipping() );
	}

	/** The same for an order, by the parcels that were recorded. */
	public function order_needs_shipping( mixed $needs_shipping, mixed $order ): mixed {
		if ( true !== $needs_shipping || ! $order instanceof WC_Abstract_Order ) {
			return $needs_shipping;
		}

		$is_left_out = false;

		foreach ( $order->get_items() as $item ) {
			$parcel = $this->snapshots->of_item( $item )?->package( ItemMeta::of( $item )->path ?? '' );

			if ( '' === $parcel ) {
				$is_left_out = true;
			} elseif ( null !== $parcel ) {
				return true;
			} elseif ( $item instanceof WC_Order_Item_Product ) {
				$product = $item->get_product();

				if ( is_object( $product ) && $product->needs_shipping() ) {
					return true;
				}
			}
		}

		return ! $is_left_out;
	}

	/**
	 * The product of a host as its container. The product itself and the row in the cart stay as they are.
	 *
	 * @param array<string, mixed> $container See PackageGroup.
	 */
	private static function container( mixed $product, array $container ): mixed {
		if ( ! $product instanceof WC_Product ) {
			return $product;
		}

		$box = clone $product;
		$box->set_virtual( false );

		if ( isset( $container['grams'] ) ) {
			$box->set_weight( self::weight( $container ) );
		}

		if ( isset( $container['size'] ) ) {
			list( $length, $width, $height ) = array_map( static fn( int $millimeters ): float => wc_get_dimension( $millimeters, (string) get_option( 'woocommerce_dimension_unit' ), 'mm' ), $container['size'] );

			$box->set_length( $length );
			$box->set_width( $width );
			$box->set_height( $height );
		}

		if ( isset( $container['shippingClass'] ) ) {
			$box->set_shipping_class_id( $container['shippingClass'] );
		}

		return $box;
	}

	/**
	 * Weight of one container in the unit of the shop. All digits, so that the units together weigh what the plan says.
	 *
	 * @param array<string, mixed> $container With `grams`, see PackageGroup.
	 */
	private static function weight( array $container ): string {
		return rtrim( rtrim( number_format( wc_get_weight( $container['grams'] / $container['containers'], (string) get_option( 'woocommerce_weight_unit' ), 'g' ), 17, '.', '' ), '0' ), '.' );
	}

	/**
	 * Give the amounts of a row that leaves to those that are packed in its place.
	 *
	 * @param array<string, mixed>                       $row
	 * @param list<array{int|string, int|string, float}> $places See PackageGroup.
	 * @param array<mixed>                               $packed Packages.
	 * @param array<float>                               $moved  What the value of each package changes by.
	 */
	private static function hand_over( array $row, array $places, array &$packed, array &$moved ): void {
		foreach ( $places as list( $index, $key, $share ) ) {
			$packed[ $index ]['contents'][ $key ] = self::with_amounts( $packed[ $index ]['contents'][ $key ], $row, $share );
			$moved[ $index ]                      = ( $moved[ $index ] ?? 0.0 ) + (float) ( $row['line_total'] ?? 0 ) * $share;
		}
	}

	/**
	 * @return array<array<string, mixed>> The rows of a package. None when it is not one.
	 */
	private static function rows( mixed $package ): array {
		$contents = is_array( $package ) ? $package['contents'] ?? null : null;

		return is_array( $contents ) ? array_filter( $contents, is_array( ... ) ) : array();
	}

	/**
	 * Add the amounts of a row to those of another one, so that the rows of a package still add up to its value.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $added
	 * @return array<string, mixed>
	 */
	private static function with_amounts( array $row, array $added, float $share ): array {
		foreach ( array_intersect( self::AMOUNTS, array_keys( $row ), array_keys( $added ) ) as $name ) {
			$row[ $name ] = self::sum( $row[ $name ], $added[ $name ], $share );
		}

		return $row;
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
