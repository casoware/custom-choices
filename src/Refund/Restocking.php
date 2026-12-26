<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Lease;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\StorageFailure;
use Throwable;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WC_Product;

/**
 * Puts returned units back into stock, once, whoever else gives units of the order back at the same time.
 *
 * WooCommerce counts for each item how many units it took from stock. It reads that number, changes the stock and then
 * writes the number, so two processes can give the same units back. Here the number and the stock change together or not
 * at all, and only while the number is high enough. And a cancellation, which gives everything back, waits until this
 * is done, or the other way round.
 */
final class Restocking {
	/** Seconds. Other plugins listen to each change of the stock, and can be slow. */
	private const LEASE = 60;
	private const WAIT  = 15;

	/** How often the number of units is read again after somebody else has changed it. */
	private const TRIES = 3;

	/** @var array<int, Lease> By order. Static: whatever happens inside of our turn belongs to it. */
	private static array $turns = array();

	/** @var array<int, true> Orders whose turn began with a cancellation. */
	private static array $cancelled = array();

	private readonly SnapshotRepository $snapshots;

	public function __construct( private readonly Leases $leases ) {
		$this->snapshots = new SnapshotRepository();
	}

	public function register(): void {
		add_filter( 'woocommerce_can_restore_order_stock', array( $this, 'before_cancellation' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'after_cancellation' ), PHP_INT_MIN );
		add_action( 'woocommerce_create_refund', array( $this, 'before_refund' ), PHP_INT_MAX, 2 );
	}

	/**
	 * A refund returns units, before anybody is asked for the money. Those that are in stock because an earlier refund of
	 * the item failed are its units. Not when WooCommerce puts all of its units back itself: then they are others.
	 */
	public function before_refund( mixed $refund, mixed $wanted ): void {
		$order = $refund instanceof WC_Order_Refund && 0 !== $refund->get_id() ? wc_get_order( $refund->get_parent_id() ) : null;

		if ( ! $order instanceof WC_Order || ( null === RefundNote::of( $refund ) && ! empty( $wanted['restock_items'] ) ) ) {
			return;
		}

		foreach ( $refund->get_items() as $returned ) {
			$item = $order->get_item( absint( $returned->get_meta( '_refunded_item_id' ) ), false );

			if ( $item instanceof WC_Order_Item_Product ) {
				Restocked::claim( $order, $item, $refund->get_id(), absint( $returned->get_quantity() ) );
			}
		}
	}

	/** WooCommerce is about to give back what it took for an order, and reads the items next. */
	public function before_cancellation( mixed $is_allowed, mixed $order ): mixed {
		if ( ! $is_allowed || ! $order instanceof WC_Order || isset( self::$turns[ $order->get_id() ] ) || array() === $this->snapshots->items( $order ) ) {
			return $is_allowed;
		}

		if ( $this->begin( $order->get_id() ) ) {
			self::$cancelled[ $order->get_id() ] = true;
			// A listener can throw, and then nobody says that it is over.
			add_action( 'shutdown', array( $this, 'after_everything' ) );
		}

		$this->read_again( $order );

		return $is_allowed;
	}

	/**
	 * Somebody may have given units of the order back since it was read, with a refund or because staff deleted a line.
	 * That goes for every line, also those of ordinary products: WooCommerce gives all of them back now.
	 */
	private function read_again( WC_Order $order ): void {
		// Of a line that is gone, nothing is taken. Not a whole number: shops can sell a part of a unit.
		$taken  = static fn( ?WC_Order_Item $item ): float => (float) $item?->get_meta( Restock::TAKEN );
		$stored = StoredOrder::read( $order->get_id() )->get_items();

		foreach ( $order->get_items() as $item ) {
			if ( $taken( $stored[ $item->get_id() ] ?? null ) !== $taken( $item ) ) {
				$item->read_meta_data( true );
			}
		}
	}

	public function after_cancellation( mixed $order ): void {
		$order_id = $order instanceof WC_Order ? $order->get_id() : 0;

		if ( isset( self::$cancelled[ $order_id ] ) ) {
			unset( self::$cancelled[ $order_id ] );
			$this->end( $order_id );
		}
	}

	public function after_everything(): void {
		array_map( $this->end( ... ), array_keys( self::$cancelled ) );
		self::$cancelled = array();
	}

	/**
	 * Put units of a refund back that are not in stock yet, for each line at most what WooCommerce still counts as taken.
	 *
	 * @param Account            $account Of the group, as it was when the units were chosen.
	 * @param array<string, int> $units   By path, with those that Restocked knows of already.
	 * @return bool False when it is not certain that all of them are in stock now.
	 */
	public function put_back( int $order_id, int $refund_id, Account $account, array $units ): bool {
		if ( array() === $units ) {
			return true;
		}

		$is_inside = isset( self::$turns[ $order_id ] );

		if ( ! $is_inside && ! $this->begin( $order_id ) ) {
			return false;
		}

		try {
			$is_sure = true;

			foreach ( $units as $path => $count ) {
				$is_sure = $this->put_line_back( $order_id, $refund_id, $account, $path, $count ) && $is_sure;
			}
		} finally {
			if ( ! $is_inside ) {
				$this->end( $order_id );
			}
		}

		return $is_sure;
	}

	private function put_line_back( int $order_id, int $refund_id, Account $account, string $path, int $units ): bool {
		for ( $try = 0; $try < self::TRIES; $try++ ) {
			// Anew for each line: whoever listens to a change of the stock can cancel the order.
			$order = StoredOrder::read( $order_id );
			$item  = $this->snapshots->items( $order )[ $account->group ][ $path ] ?? null;

			if ( null === $item ) {
				return false;
			}

			$taken = Restock::taken_of( $item );
			$count = min( $units - Restocked::of( $item, $refund_id ), $taken );

			if ( $count <= 0 ) {
				return true;
			}

			// The payment provider can have taken minutes, in which somebody changed the product.
			array_map( clean_post_cache( ... ), array_filter( array( $item->get_product_id(), $item->get_variation_id() ) ) );

			if ( ! Restock::is_possible( $account, $path, $item ) ) {
				return false;
			}

			try {
				$this->restock( $order, $refund_id, $item, $count );

				return Restock::taken_of( $item ) === $taken - $count;
			} catch ( NotTaken ) {
				continue;
			} catch ( StorageFailure ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * WooCommerce does it, with its notes and hooks. Only its statement that changes the stock gets company.
	 *
	 * @throws NotTaken When WooCommerce does not count that many units as taken any more. Nothing was changed.
	 */
	private function restock( WC_Order $order, int $refund_id, WC_Order_Item_Product $item, int $count ): void {
		$taken    = Restock::taken_of( $item );
		$product  = $item->get_product();
		$owner_id = $product instanceof WC_Product ? $product->get_stock_managed_by_id() : 0;
		$is_done  = false;
		// Whoever listens to the change can change the stock of the same product, inside of more hooks.
		$depth    = count( $GLOBALS['wp_current_filter'] ) + 1;
		$together = static function ( mixed $sql, mixed $product_id = 0, mixed $stock = null, mixed $operation = '' ) use ( $item, $refund_id, $count, $owner_id, $depth, &$is_done ): mixed {
			if ( $is_done || count( $GLOBALS['wp_current_filter'] ) !== $depth || ! is_string( $sql ) || $owner_id !== (int) $product_id || 'increase' !== $operation ) {
				return $sql;
			}

			$is_done = true;
			self::change( $item->get_id(), $refund_id, $count, $sql );

			// It was sent already.
			return 'DO 0';
		};

		add_filter( 'woocommerce_update_product_stock_query', $together, PHP_INT_MAX, 4 );

		try {
			wc_restock_refunded_items( $order, array( $item->get_id() => array( 'qty' => $count ) ) );
		} finally {
			remove_filter( 'woocommerce_update_product_stock_query', $together, PHP_INT_MAX );

			// Another plugin has changed the stock without that statement.
			if ( ! $is_done && Restock::taken_of( $item ) < $taken ) {
				Restocked::add( $item->get_id(), $refund_id, $taken - Restock::taken_of( $item ) );
			}
		}
	}

	/**
	 * The number of units that were taken for an item, for which refund they went back, and the stock: all, or none. The
	 * first statement locks its row, so nobody else can use the same units.
	 *
	 * @param string $sql Of WooCommerce, or of a plugin that keeps the stock elsewhere.
	 *
	 * @throws NotTaken See restock().
	 */
	private static function change( int $item_id, int $refund_id, int $count, string $sql ): void {
		$database = new Database( $GLOBALS['wpdb'] );
		$database->atomically(
			static function () use ( $database, $item_id, $refund_id, $count, $sql ): void {
				if ( 0 === $database->run( 'UPDATE %i SET meta_value = meta_value - %d WHERE order_item_id = %d AND meta_key = %s AND meta_value >= %d', Database::store_table( 'woocommerce_order_itemmeta' ), $count, $item_id, Restock::TAKEN, $count ) ) {
					throw new NotTaken();
				}

				Restocked::add( $item_id, $refund_id, $count );

				if ( false === $GLOBALS['wpdb']->query( $sql ) ) { // phpcs:ignore WordPress.DB -- Of WooCommerce, which would send it now.
					throw new StorageFailure( 'The stock was not changed.' );
				}
			}
		);
	}

	private function begin( int $order_id ): bool {
		try {
			$turn = $this->leases->acquire( "stock:$order_id", self::LEASE, self::WAIT );
		} catch ( Throwable ) {
			// No cancellation fails because of this.
			$turn = null;
		}

		if ( null === $turn ) {
			return false;
		}

		self::$turns[ $order_id ] = $turn;

		return true;
	}

	private function end( int $order_id ): void {
		$turn = self::$turns[ $order_id ] ?? null;
		unset( self::$turns[ $order_id ] );

		if ( null !== $turn ) {
			$this->leases->release( $turn );
		}
	}
}
