<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Storage\Database;
use WC_Coupon;
use WC_Product;

/**
 * Where taxes and coupons of the shop do something with a definition that its author may not expect. Every choice is a
 * product and a row of its own, so WooCommerce taxes it at its own rate, and a coupon counts it on its own.
 *
 * It looks at some hosts and at the newest coupons, because the editor asks after every change.
 */
final readonly class PriceWarnings {
	private const HOSTS = 25;

	private const COUPONS = 100;

	public function __construct( private Database $database ) {}

	/**
	 * @return list<PriceWarning>
	 */
	public function of( Definition $definition ): array {
		$hosts = $this->hosts( $definition );
		$parts = self::parts( $definition );

		return array() === $hosts || array() === $parts ? array() : array( ...self::taxes( $hosts, $parts ), ...self::coupons( $hosts, $parts ) );
	}

	/**
	 * @return list<WC_Product>
	 */
	private function hosts( Definition $definition ): array {
		$page = ( new TargetsChange( $this->database, $definition->id, $definition ) )->page( 0, self::HOSTS );

		return self::products( array_map( static fn( HostChange $host ): int => $host->variation_id ?? $host->product_id, array_values( array_filter( $page->hosts, static fn( HostChange $host ): bool => isset( $host->after->revisions[ $definition->id ] ) ) ) ) );
	}

	/**
	 * Products that become rows of the configured product. One that is only offered as an item of its own is bought like
	 * any other.
	 *
	 * @return list<array{WC_Product, bool}> With whether the price of the main product includes it everywhere.
	 */
	private static function parts( Definition $definition ): array {
		$included = array();

		foreach ( $definition->all_nodes() as $node ) {
			$offers = $node instanceof ProductNode && LinkMode::Independent !== $node->link ? array_map( static fn( Definition\ProductRef $product ): array => array( $product, $node->price ), $node->products ) : array();

			foreach ( $node->binding_sets() as $bindings ) {
				array_push( $offers, ...array_map( static fn( Definition\Binding $binding ): array => array( $binding->product, $binding->price ), array_values( $bindings ) ) );
			}

			foreach ( $offers as list( $product, $price ) ) {
				$included[ $product->concrete_id() ] = ( $included[ $product->concrete_id() ] ?? true ) && PriceMode::Included === $price->mode;
			}
		}

		return array_map( static fn( WC_Product $product ): array => array( $product, $included[ $product->get_id() ] ), self::products( array_keys( $included ) ) );
	}

	/**
	 * @param list<int> $ids
	 * @return list<WC_Product>
	 */
	private static function products( array $ids ): array {
		_prime_post_caches( $ids );

		return array_values( array_filter( array_map( wc_get_product( ... ), $ids ), static fn( mixed $product ): bool => $product instanceof WC_Product ) );
	}

	/**
	 * @param list<WC_Product>              $hosts
	 * @param list<array{WC_Product, bool}> $parts
	 * @return list<PriceWarning>
	 */
	private static function taxes( array $hosts, array $parts ): array {
		if ( ! wc_tax_enabled() ) {
			return array();
		}

		$tax_of = static fn( WC_Product $product ): string => $product->is_taxable() ? 'class ' . $product->get_tax_class() : '';
		$usual  = array_map( $tax_of, $hosts );
		$names  = array();

		foreach ( $parts as list( $product, $is_included ) ) {
			if ( array( $tax_of( $product ) ) !== array_values( array_unique( array( $tax_of( $product ), ...$usual ) ) ) ) {
				$names[ $is_included ? 'included_tax' : 'other_tax' ][] = $product->get_name();
			}
		}

		return self::warnings( $names );
	}

	/**
	 * @param list<WC_Product>              $hosts
	 * @param list<array{WC_Product, bool}> $parts
	 * @return list<PriceWarning>
	 */
	private static function coupons( array $hosts, array $parts ): array {
		// Nothing can be taken off a product that costs nothing.
		$paid  = array_column( array_filter( $parts, static fn( array $part ): bool => ! $part[1] ), 0 );
		$names = array();

		// A code is not for everybody who may write definitions.
		if ( array() === $paid || ! wc_coupons_enabled() || ! current_user_can( 'edit_shop_coupons' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
			return array();
		}

		foreach ( self::valid_coupons() as $coupon ) {
			$codes = $coupon->is_type( wc_get_product_coupon_types() ) ? self::by_product( $coupon, $hosts, $paid ) : self::by_cart( $coupon, $hosts, $paid );

			foreach ( $codes as $code ) {
				$names[ $code ][] = $coupon->get_code();
			}
		}

		return self::warnings( $names );
	}

	/**
	 * @return list<WC_Coupon>
	 */
	private static function valid_coupons(): array {
		$ids = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'publish',
				'numberposts' => self::COUPONS,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'fields'      => 'ids',
			)
		);
		_prime_post_caches( $ids, false );

		return array_values(
			array_filter(
				array_map( static fn( int $id ): WC_Coupon => new WC_Coupon( $id ), $ids ),
				static fn( WC_Coupon $coupon ): bool => ( null === $coupon->get_date_expires() || $coupon->get_date_expires()->getTimestamp() > Clock::now()->getTimestamp() ) && ( 0 === (int) $coupon->get_usage_limit() || $coupon->get_usage_count() < $coupon->get_usage_limit() )
			)
		);
	}

	/**
	 * A coupon that WooCommerce applies to some products of the cart.
	 *
	 * @param list<WC_Product> $hosts
	 * @param list<WC_Product> $parts
	 * @return list<string>
	 */
	private static function by_product( WC_Coupon $coupon, array $hosts, array $parts ): array {
		$is_for  = static fn( WC_Product $product ): bool => $coupon->is_valid_for_product( $product );
		$is_host = array() !== array_filter( $hosts, $is_for );
		$count   = count( array_filter( $parts, $is_for ) );
		$is_many = ( $is_host ? 1 : 0 ) + $count > 1;

		return array_keys(
			array_filter(
				array(
					'coupon_main_only'    => $is_host && 0 === $count,
					'coupon_choices_only' => ! $is_host && $count > 0,
					'coupon_some_choices' => $is_host && $count > 0 && $count < count( $parts ),
					'coupon_each'         => $is_many && $coupon->is_type( 'fixed_product' ),
					'coupon_items'        => $is_many && $coupon->get_limit_usage_to_x_items() > 0,
				)
			)
		);
	}

	/**
	 * A coupon for the whole cart, which WooCommerce refuses as soon as one excluded product is in it.
	 *
	 * @param list<WC_Product> $hosts
	 * @param list<WC_Product> $parts
	 * @return list<string>
	 */
	private static function by_cart( WC_Coupon $coupon, array $hosts, array $parts ): array {
		$is_excluded = static fn( WC_Product $product ): bool => ( $coupon->get_exclude_sale_items() && $product->is_on_sale() )
			|| array() !== array_intersect( array( $product->get_id(), $product->get_parent_id() ), $coupon->get_excluded_product_ids() )
			|| array() !== array_intersect( wc_get_product_cat_ids( 0 === $product->get_parent_id() ? $product->get_id() : $product->get_parent_id() ), $coupon->get_excluded_product_categories() );

		return array_filter( $hosts, $is_excluded ) !== $hosts && array() !== array_filter( $parts, $is_excluded ) ? array( 'coupon_refused' ) : array();
	}

	/**
	 * @param array<string, non-empty-list<string>> $names By code.
	 * @return list<PriceWarning>
	 */
	private static function warnings( array $names ): array {
		return array_map( static fn( string $code ): PriceWarning => new PriceWarning( $code, array_values( array_unique( $names[ $code ] ) ) ), array_keys( $names ) );
	}
}
