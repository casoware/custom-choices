<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Gate Q05: what a configured order took from stock comes back once, however it is cancelled or refunded. Two cables
 * in black and one in blue share the stock of their parent; the sleeves and the adapters count their own.
 */
#[Group( 'Q05' )]
final class RestockTest extends StoreTestCase {
	use PlacesOrders;

	/** Cable, adapter, sleeve: in the seeded store, and after the order. */
	private const ON_THE_SHELF = array(
		100 => 10,
		300 => 8,
		601 => 5,
	);
	private const SOLD_DOWN_TO = array(
		100 => 7,
		300 => 6,
		601 => 2,
	);

	/** Products without choices, each with stock of its own. */
	private const ORDINARY = array( 400, 500 );

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$blue                        = json_decode( Selections::cable( 1 ) );
		$blue->variationId           = 102;
		$blue->attributes->pa_finish = 'blue';
		LiveCart::add( (string) wp_json_encode( $blue ) );
		$this->next_request();
	}

	#[DataProvider( 'channels' )]
	public function test_a_cancelled_order_returns_each_unit_once( string $channel ): void {
		$this->assert_stock( self::ON_THE_SHELF, 'Nothing is taken before the order' );
		$order = $this->place( $channel );
		$this->assert_stock( self::SOLD_DOWN_TO, 'Ordered' );
		$this->assertSame(
			array(
				100 => 3,
				300 => 2,
				601 => 3,
			),
			$this->reduced_stock( $order )
		);

		$order->update_status( 'cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'Cancelled' );
		$order->update_status( 'pending' );
		$order->update_status( 'cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'Cancelled again' );

		$order->update_status( 'processing' );
		$this->assert_stock( self::SOLD_DOWN_TO, 'Taken up again, and taken once' );
		$order->update_status( 'cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'Cancelled for good' );
	}

	#[DataProvider( 'channels' )]
	public function test_a_refund_with_restock_returns_each_unit_once( string $channel ): void {
		$order = $this->place( $channel );
		$this->refund( $order, static fn( WC_Order_Item_Product $item ): int => $item->get_quantity(), true );
		$this->assert_stock( self::ON_THE_SHELF, 'Refunded' );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'refunded', $order->get_status() );
		$order->update_status( 'cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'Cancelled after the refund' );
	}

	#[DataProvider( 'channels' )]
	public function test_a_cancellation_after_a_part_of_the_order_returns_the_rest( string $channel ): void {
		$order = $this->place( $channel );
		// One unit of every row, such as one of the two black cables with its sleeve.
		$this->refund( $order, static fn(): int => 1, false );
		// Two cables, two adapters and two sleeves, of which each row has at least one.
		$this->assert_stock(
			array(
				100 => 9,
				300 => 8,
				601 => 4,
			),
			'One unit of every row'
		);

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'The rest' );
	}

	/**
	 * While a cancellation waits for its turn, WooCommerce refunds one of two ordinary units in another request, and staff
	 * delete another ordinary line. The cancellation has read all lines before that.
	 */
	public function test_a_cancellation_returns_of_ordinary_lines_what_is_left_after_its_wait(): void {
		$before = $this->stock_of( self::ORDINARY );
		array_map( static fn( int $id ): mixed => WC()->cart->add_to_cart( $id, 2 ), self::ORDINARY );
		$order = $this->place( 'classic checkout' );
		$this->assertSame( array_map( static fn( int $units ): int => $units - 2, $before ), $this->stock_of( self::ORDINARY ), 'Ordered' );

		$others = function ( bool $is_allowed, WC_Order $cancelled ) use ( &$others ): bool {
			remove_filter( 'woocommerce_can_restore_order_stock', $others, PHP_INT_MIN );
			$cancelled->get_items();
			$cache = clone $GLOBALS['wp_object_cache'];
			wp_cache_flush();
			list( $refunded, $deleted ) = self::ORDINARY;
			$other                      = wc_get_order( $cancelled->get_id() );
			$this->refund( $other, static fn( WC_Order_Item_Product $item ): int => $refunded === $item->get_product_id() ? 1 : 0, false );

			foreach ( $other->get_items() as $item ) {
				if ( $item instanceof WC_Order_Item_Product && $deleted === $item->get_product_id() ) {
					wc_maybe_adjust_line_item_product_stock( $item, 0 );
					$item->delete();
				}
			}

			$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As in another process.

			return $is_allowed;
		};
		add_filter( 'woocommerce_can_restore_order_stock', $others, PHP_INT_MIN, 2 );
		require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		$order->update_status( 'cancelled' );

		wp_cache_flush();
		$this->assertSame( $before, $this->stock_of( self::ORDINARY ), 'Cancelled' );
		$this->assert_stock( self::ON_THE_SHELF, 'The configured products' );
	}

	/**
	 * Refund units of every row and put them back into stock, as staff does.
	 *
	 * @param callable(WC_Order_Item_Product): int $units Of a row.
	 */
	private function refund( WC_Order $order, callable $units, bool $is_whole ): void {
		$lines = array();

		foreach ( $order->get_items() as $id => $item ) {
			$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
			$lines[ $id ] = array( 'qty' => $units( $item ) ) + ( $is_whole ? array(
				'refund_total' => $item->get_total(),
				'refund_tax'   => $item->get_taxes()['total'],
			) : array() );
		}

		$refund = wc_create_refund(
			array(
				'order_id'      => $order->get_id(),
				'amount'        => $is_whole ? $order->get_total() : 0,
				'line_items'    => $lines,
				'restock_items' => true,
			)
		);
		$this->assertNotWPError( $refund );
	}

	private function assertNotWPError( mixed $value ): void {
		$this->assertFalse( is_wp_error( $value ), is_wp_error( $value ) ? $value->get_error_message() : '' );
	}

	/**
	 * @param array<int, int> $expected Units by product.
	 */
	private function assert_stock( array $expected, string $when ): void {
		$this->assertSame( $expected, $this->stock_of( array_keys( $expected ) ), $when );
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, int> Units by product.
	 */
	private function stock_of( array $ids ): array {
		return array_combine( $ids, array_map( static fn( int $id ): int => (int) wc_get_product( $id )->get_stock_quantity(), $ids ) );
	}
}
