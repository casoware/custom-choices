<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Refund\RefundPlanner;
use WC_Admin_Meta_Boxes;
use WC_Order;
use WC_Order_Item_Product;

/**
 * The lines of a configured product on the order screen while the order can be edited. What was bought is recorded for
 * its number of units, with prices, parts and refunds, so WooCommerce may not change the number of a single line. A
 * deleted main product takes its parts with it. While a refund of the product is open, no line of it can be deleted.
 *
 * WooCommerce checks who asks, and does the work. This only changes what it is asked to do, before it reads it.
 *
 * phpcs:disable WordPress.Security.NonceVerification -- See above.
 * phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Compared as numbers, and handed on as they came.
 */
final class OrderLines {
	public function __construct( private readonly RefundPlanner $planner ) {}

	public function register(): void {
		add_action( 'woocommerce_before_save_order_items', array( $this, 'refuse' ), 10, 2 );
		add_action( 'wp_ajax_woocommerce_calc_line_taxes', array( $this, 'recalculate' ), 1 );
		add_action( 'wp_ajax_woocommerce_remove_order_item', array( $this, 'delete_together' ), 1 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order' ), 1 );
	}

	/**
	 * Whoever saves the items, or adds or deletes one while others are being edited, gets the reason in place of the items.
	 *
	 * @param mixed $items As the form of WooCommerce sends them.
	 */
	public function refuse( mixed $order_id, mixed $items ): void {
		if ( ! wp_doing_ajax() || ! is_array( $items ) ) {
			return;
		}

		$changed = self::changed( (int) $order_id, $items );

		if ( array() !== $changed ) {
			// WooCommerce shows it as plain text.
			wp_send_json_error( array( 'error' => self::reason( $changed ) ) );
		}
	}

	/** "Recalculate" answers with the items alone, so the reason stands above them. */
	public function recalculate(): void {
		if ( ! isset( $_POST['order_id'], $_POST['items'] ) || ! is_string( $_POST['items'] ) || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
			return;
		}

		parse_str( wp_unslash( $_POST['items'] ), $items );
		$changed = self::changed( absint( $_POST['order_id'] ), $items );

		if ( array() !== $changed ) {
			$_POST['items'] = wp_slash( http_build_query( self::with_stored( $items, $changed ) ) );
			printf( '<div class="cwchoice-warning" role="alert"><p><strong>%s</strong></p></div>', esc_html( self::reason( $changed ) ) );
		}
	}

	/** The button that updates the whole order sends the lines, too, whether somebody edited them or not. */
	public function save_order( mixed $order_id ): void {
		$changed = self::changed( (int) $order_id, wp_unslash( $_POST ) );

		if ( array() !== $changed ) {
			$_POST = self::with_stored( $_POST, $changed );
			WC_Admin_Meta_Boxes::add_error( esc_html( self::reason( $changed ) ) );
		}
	}

	/** WooCommerce then returns the stock of each line, and writes a note about each. */
	public function delete_together(): void {
		if ( ! isset( $_POST['order_id'], $_POST['order_item_ids'] ) || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
			return;
		}

		$ids   = array_map( absint( ... ), (array) $_POST['order_item_ids'] );
		$lines = self::lines( absint( $_POST['order_id'] ) );
		$gone  = array();

		foreach ( array_intersect_key( $lines, array_flip( $ids ) ) as $item ) {
			$meta = ItemMeta::of( $item );

			if ( Group::HOST === $meta?->path ) {
				$gone[] = $meta->group;
			}
		}

		$this->refuse_while_open( absint( $_POST['order_id'] ), array_intersect_key( $lines, array_flip( $ids ) ) );

		if ( array() !== $gone ) {
			$parts                   = array_filter( $lines, static fn( WC_Order_Item_Product $item ): bool => in_array( ItemMeta::of( $item )?->group, $gone, true ) );
			$_POST['order_item_ids'] = array_values( array_unique( array( ...$ids, ...array_keys( $parts ) ) ) );
		}
	}

	/**
	 * A refund that may have been paid can only be recorded with its units and stock as long as its lines are there.
	 *
	 * @param array<int, WC_Order_Item_Product> $lines That are to be deleted.
	 */
	private function refuse_while_open( int $order_id, array $lines ): void {
		$order  = array() === $lines ? null : wc_get_order( $order_id );
		$open   = $order instanceof WC_Order ? $this->planner->open_groups( $order ) : array();
		$needed = array_filter( $lines, static fn( WC_Order_Item_Product $item ): bool => in_array( ItemMeta::of( $item )?->group, $open, true ) );

		if ( array() !== $needed ) {
			// WooCommerce shows it as plain text.
			wp_send_json_error(
				array(
					'error' => sprintf(
						/* translators: %s: names of products. */
						__( 'Nothing was deleted. A refund of this product is not finished, and it can only be recorded completely with its items: %s. Open "Refund configured product (answer needed)" and answer first, or wait if somebody is refunding the order right now.', 'casoware-custom-choices' ),
						self::names( $needed )
					),
				)
			);
		}
	}

	/**
	 * Lines of configured products for which the form has another number of units.
	 *
	 * @param array<mixed> $items
	 * @return array<int, WC_Order_Item_Product>
	 */
	private static function changed( int $order_id, array $items ): array {
		$units = is_array( $items['order_item_qty'] ?? null ) ? $items['order_item_qty'] : array();

		return array() === $units ? array() : array_filter(
			self::lines( $order_id ),
			static fn( WC_Order_Item_Product $item ): bool => is_scalar( $units[ $item->get_id() ] ?? null ) && (float) wc_stock_amount( $units[ $item->get_id() ] ) !== (float) $item->get_quantity()
		);
	}

	/**
	 * @return array<int, WC_Order_Item_Product> Of configured products, by ID.
	 */
	private static function lines( int $order_id ): array {
		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order ? array_filter( $order->get_items(), static fn( object $item ): bool => $item instanceof WC_Order_Item_Product && null !== ItemMeta::of( $item ) ) : array();
	}

	/**
	 * The form with the stored units and amounts of some lines. The form had recalculated the amounts for the other units.
	 *
	 * @param array<mixed>                      $items
	 * @param array<int, WC_Order_Item_Product> $lines
	 * @return array<mixed>
	 */
	private static function with_stored( array $items, array $lines ): array {
		foreach ( $lines as $id => $item ) {
			$taxes  = $item->get_taxes( 'edit' );
			$stored = array(
				'order_item_qty'    => (string) $item->get_quantity(),
				'line_total'        => wc_format_localized_price( $item->get_total( 'edit' ) ),
				'line_subtotal'     => wc_format_localized_price( $item->get_subtotal( 'edit' ) ),
				'line_tax'          => array_map( wc_format_localized_price( ... ), $taxes['total'] ?? array() ),
				'line_subtotal_tax' => array_map( wc_format_localized_price( ... ), $taxes['subtotal'] ?? array() ),
			);

			foreach ( $stored as $name => $value ) {
				$items[ $name ]        = is_array( $items[ $name ] ?? null ) ? $items[ $name ] : array();
				$items[ $name ][ $id ] = $value;
			}
		}

		return $items;
	}

	/**
	 * @param array<int, WC_Order_Item_Product> $lines
	 */
	private static function reason( array $lines ): string {
		return sprintf(
			/* translators: %s: names of products. */
			__( 'The quantity was not changed for: %s. These lines belong to a configured product, whose parts, price and refunds are recorded for the number that was bought. For another number, delete the main product here, which removes its parts as well, and order it again on its page in the shop. To take units of a paid order back, use "Refund configured product".', 'casoware-custom-choices' ),
			self::names( $lines )
		);
	}

	/**
	 * @param array<int, WC_Order_Item_Product> $lines
	 */
	private static function names( array $lines ): string {
		return implode( ', ', array_map( static fn( WC_Order_Item_Product $item ): string => $item->get_name(), $lines ) );
	}
}
