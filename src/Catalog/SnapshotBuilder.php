<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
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
		return $this->build_all( array( $product_ids ), array( $cart_units ) )[0];
	}

	/**
	 * Several views of the same moment, with as many statements as one. Each has only its own products.
	 *
	 * @template K of array-key
	 * @param array<K, list<int>>       $product_ids See build().
	 * @param array<K, array<int, int>> $cart_units  By the same key.
	 * @return array<K, ShopView>
	 */
	public function build_all( array $product_ids, array $cart_units ): array {
		$needed  = array_map( static fn( array $ids, array $units ): array => array( ...$ids, ...array_keys( $units ) ), $product_ids, $cart_units );
		$records = $this->records->load( array_merge( ...$needed ) );
		$axes    = Axes::of( array_filter( $records, static fn( WC_Product $record ): bool => ProductType::Variable === self::type( $record, $records ) ) );
		$found   = $this->facts->variations( array_map( static fn( array $domains ): array => array_map( strval( ... ), array_keys( $domains ) ), $axes ) );
		$shared  = $this->facts->with_shared_sku( array_keys( array_filter( $records, static fn( WC_Product $record ): bool => '' !== self::own_sku( $record ) ) ) );
		$held    = $this->facts->held_units( array_values( array_unique( array_filter( array_map( self::stock_owner( ... ), $records ) ) ) ) );
		$views   = array();

		foreach ( array_combine( array_keys( $product_ids ), $needed ) as $key => $ids ) {
			$own      = self::with_parents( $records, $ids );
			$prices   = CustomerPrices::read( array_keys( $own ) );
			$products = array();

			foreach ( $own as $id => $record ) {
				$products[ $id ] = self::product( $record, self::type( $record, $records ), $axes, $found[ $id ] ?? array(), ! isset( $shared[ $id ] ), $prices );
			}

			$views[ $key ] = new ShopView( new CatalogSnapshot( $products, self::pools( $products, $own, $held ), self::demand( $products, $cart_units[ $key ] ), $cart_units[ $key ] ), $prices->context );
		}

		return $views;
	}

	/**
	 * @param array<int, WC_Product> $records
	 * @param list<int>              $ids
	 * @return array<int, WC_Product> Those of the products that are there, and their parents.
	 */
	private static function with_parents( array $records, array $ids ): array {
		$own = array_intersect_key( $records, array_flip( $ids ) );

		foreach ( $own as $record ) {
			$ids[] = $record instanceof WC_Product_Variation ? $record->get_parent_id() : $record->get_id();
		}

		return array_intersect_key( $records, array_flip( $ids ) );
	}

	/** Which product or variation counts the stock of this one. Null when nothing does. */
	private static function stock_owner( WC_Product $record ): ?int {
		return $record->managing_stock() ? $record->get_stock_managed_by_id() : null;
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
			SalesModes::own( $id ),
			null === $active ? null : $prices->amounts[ $id ] ?? $active,
			ProductType::Variable === $type ? null : ShopNumber::amount( $record->get_regular_price(), $decimals ),
			null !== $active && $record->is_on_sale(),
			self::stock_owner( $record ),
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
			$is_sku_unique,
			null !== $active && isset( $prices->amounts[ $id ] ) ? $active : null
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
	 * @param array<int, Product>    $products
	 * @param array<int, WC_Product> $records
	 * @param array<int, int>        $held     Units that unpaid orders hold, by stock owner.
	 * @return array<int, StockPool>
	 */
	private static function pools( array $products, array $records, array $held ): array {
		$owners = array();

		foreach ( $products as $id => $product ) {
			if ( null !== $product->stock_owner_id ) {
				$owners[ $product->stock_owner_id ] = $records[ $product->stock_owner_id ] ?? $records[ $id ];
			}
		}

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
