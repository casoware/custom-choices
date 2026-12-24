<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Storage\Database;
use WC_Product;
use WC_Product_Variation;

/**
 * Turns WooCommerce products into the plain data that the evaluator reads.
 *
 * Every call reads the database again, with the same number of statements for ten products as for a hundred. The
 * prices are those of the shop, with the sales and price filters of other extensions; this plugin puts its own
 * amounts only on copies in the cart, so they never come back here.
 */
final readonly class SnapshotBuilder {
	/** Product metadata that holds a SalesMode. */
	public const SALES_MODE = '_cwchoice_sales_mode';

	private ProductRecords $records;

	private ShopFacts $facts;

	public function __construct( Database $database ) {
		$this->records = new ProductRecords( $database );
		$this->facts   = new ShopFacts( $database );
	}

	/**
	 * @param list<int>       $product_ids Products and variations that the definitions and the selection name.
	 *                                     ProductResolver::reachable() lists them. Parents are added here.
	 * @param array<int, int> $cart_units  Units by product or variation in the cart rows that do not belong to the
	 *                                     group being evaluated.
	 */
	public function build( array $product_ids, array $cart_units = array() ): ShopView {
		$records = $this->records->load( array( ...$product_ids, ...array_keys( $cart_units ) ) );
		$prices  = CustomerPrices::read( array_keys( $records ) );
		$axes    = Axes::of( array_filter( $records, static fn( WC_Product $record ): bool => ProductType::Variable === self::type( $record, $records ) ) );
		$found   = $this->facts->variations( array_map( static fn( array $domains ): array => array_map( strval( ... ), array_keys( $domains ) ), $axes ) );
		$shared  = $this->facts->with_shared_sku( array_keys( array_filter( $records, static fn( WC_Product $record ): bool => '' !== self::own_sku( $record ) ) ) );

		$products = array();

		foreach ( $records as $id => $record ) {
			$products[ $id ] = self::product( $record, self::type( $record, $records ), $axes, $found[ $id ] ?? array(), ! isset( $shared[ $id ] ), $prices );
		}

		return new ShopView( new CatalogSnapshot( $products, $this->pools( $products, $records ), self::demand( $products, $cart_units ), $cart_units ), $prices->context );
	}

	/**
	 * @param array<int, array<string, list<string>>> $axes       Of every variable product.
	 * @param array<int, array<string, string|null>>  $variations Of this product.
	 */
	private static function product( WC_Product $record, ProductType $type, array $axes, array $variations, bool $is_sku_unique, CustomerPrices $prices ): Product {
		$id        = $record->get_id();
		$parent_id = $record instanceof WC_Product_Variation ? $record->get_parent_id() : null;
		$decimals  = $prices->context->decimals;

		// A variable product answers with the lowest price of its variations, which is not a price of its own.
		$active = ProductType::Variable === $type ? null : ShopNumber::amount( $record->get_price(), $decimals );

		return new Product(
			$id,
			$type,
			$record->get_name(),
			$parent_id,
			self::own_sku( $record ),
			'publish' === $record->get_status(),
			// Without a price WooCommerce refuses the sale as well. The evaluator reports that by its own name.
			'' === (string) $record->get_price() || $record->is_purchasable(),
			self::sales_mode( $id ),
			null === $active ? null : $prices->amounts[ $id ] ?? $active,
			ProductType::Variable === $type ? null : ShopNumber::amount( $record->get_regular_price(), $decimals ),
			null !== $active && $record->is_on_sale(),
			$record->managing_stock() ? $record->get_stock_managed_by_id() : null,
			match ( true ) {
				! $record->is_in_stock()                                       => StockStatus::OutOfStock,
				StockStatus::OnBackorder->value === $record->get_stock_status() => StockStatus::OnBackorder,
				default                                                        => StockStatus::InStock,
			},
			$record->is_sold_individually(),
			$axes[ $id ] ?? array(),
			$record instanceof WC_Product_Variation ? Axes::of_variation( $record, $axes[ $parent_id ] ?? array() ) : array(),
			$variations,
			! $record->needs_shipping(),
			ShopNumber::grams( $record->get_weight(), (string) get_option( 'woocommerce_weight_unit' ) ),
			(string) $record->get_tax_class(),
			absint( $record->get_image_id() ) ?: null, // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			$is_sku_unique
		);
	}

	/**
	 * A variation below anything but a variable product belongs to an extension with its own cart logic, or its
	 * parent was changed to another type. Neither can be sold here.
	 *
	 * @param array<int, WC_Product> $records
	 */
	private static function type( WC_Product $record, array $records ): ProductType {
		$type = ProductType::tryFrom( $record->get_type() ) ?? ProductType::Other;

		return ProductType::Variation === $type && ProductType::Variable->value !== ( $records[ $record->get_parent_id() ] ?? null )?->get_type() ? ProductType::Other : $type;
	}

	/**
	 * As stored on this record. For display WooCommerce gives a variation without a SKU the one of its parent.
	 */
	private static function own_sku( WC_Product $record ): string {
		return trim( (string) $record->get_sku( 'edit' ) );
	}

	/**
	 * A value that is not a mode closes every channel: it must not put a component on sale.
	 */
	private static function sales_mode( int $id ): ?SalesMode {
		$mode = get_post_meta( $id, self::SALES_MODE, true );

		return '' === $mode ? null : ( is_string( $mode ) ? SalesMode::tryFrom( $mode ) : null ) ?? SalesMode::Disabled;
	}

	/**
	 * @param array<int, Product>    $products
	 * @param array<int, WC_Product> $records
	 * @return array<int, StockPool>
	 */
	private function pools( array $products, array $records ): array {
		$owners = array();

		foreach ( $products as $id => $product ) {
			if ( null !== $product->stock_owner_id ) {
				$owners[ $product->stock_owner_id ] = $records[ $product->stock_owner_id ] ?? $records[ $id ];
			}
		}

		$held  = $this->facts->held_units( array_keys( $owners ) );
		$pools = array();

		foreach ( $owners as $id => $record ) {
			$backorders   = 'notify' === $record->get_backorders() ? Backorders::Notify : Backorders::Yes;
			$pools[ $id ] = new StockPool( $id, (int) floor( (float) $record->get_stock_quantity() ) - ( $held[ $id ] ?? 0 ), $record->backorders_allowed() ? $backorders : Backorders::No );
		}

		return $pools;
	}

	/**
	 * What the other cart rows take from each stock owner.
	 *
	 * @param array<int, Product> $products
	 * @param array<int, int>     $cart_units
	 * @return array<int, int>
	 */
	private static function demand( array $products, array $cart_units ): array {
		$demand = array();

		foreach ( $cart_units as $id => $units ) {
			$owner = ( $products[ $id ] ?? null )?->stock_owner_id;

			if ( null !== $owner ) {
				$demand[ $owner ] = ( $demand[ $owner ] ?? 0 ) + $units;
			}
		}

		return $demand;
	}
}
