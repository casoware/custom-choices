<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\Group;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WeakMap;

/**
 * When a product is out of stock, WooCommerce refuses the payment of an order and names it. For one that the customer
 * sees only as a choice, the message names the main product with the question and the answer.
 */
final class PayMessages {
	/** @var WeakMap<WC_Product, string> Names for the message that comes next. */
	private WeakMap $names;

	public function __construct(
		private readonly SnapshotRepository $snapshots,
		private readonly ShownItems $shown,
	) {
		$this->names = new WeakMap();
	}

	public function register(): void {
		// WooCommerce writes its message right after one of these says no.
		add_filter( 'woocommerce_pay_order_product_in_stock', array( $this, 'answer' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_pay_order_product_has_enough_stock', array( $this, 'answer' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_product_get_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'name' ), 10, 2 );
	}

	public function answer( mixed $is_there, mixed $product, mixed $order ): mixed {
		$name = ! $is_there && $product instanceof WC_Product && $order instanceof WC_Order ? $this->name_of( $product, $order ) : '';

		if ( '' !== $name ) {
			$this->names[ $product ] = $name;
		}

		return $is_there;
	}

	/** Once: others may use the same product later in the request. */
	public function name( mixed $name, mixed $product ): mixed {
		if ( ! $product instanceof WC_Product || ! isset( $this->names[ $product ] ) ) {
			return $name;
		}

		$name = $this->names[ $product ];
		unset( $this->names[ $product ] );

		return $name;
	}

	/** Empty for a product that has a row of its own in the order. */
	private function name_of( WC_Product $product, WC_Order $order ): string {
		$name = '';

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || $product->get_id() !== ( $item->get_variation_id() ?: $item->get_product_id() ) ) { // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
				continue;
			}

			$main = $this->shown->shown_in( $item );

			if ( null === $main ) {
				return '';
			}

			$name = '' === $name ? $this->text( $item, $main ) : $name;
		}

		return $name;
	}

	private function text( WC_Order_Item_Product $item, WC_Order_Item_Product $main ): string {
		$path     = ItemMeta::of( $item )->path ?? '';
		$owner    = Group::owner_of( $path );
		$line     = $this->snapshots->of_item( $item )?->lines()[ $path ] ?? array();
		$question = (string) ( $line['label'] ?? '' );
		$options  = array();

		// The label of an option, and never a text that the customer wrote, or a private answer.
		foreach ( $this->snapshots->of_item( $item )?->public_answers() ?? array() as $answer ) {
			if ( ( Group::HOST === $owner ? '' : "$owner/" ) . ( $line['node'] ?? '' ) === $answer['path'] ) {
				$options = $answer['labels'];
			}
		}

		/* translators: 1: a question, 2: the answer. */
		$choice = array() === $options ? $question : sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $question, implode( ', ', $options ) );

		/* translators: 1: name of the main product, 2: a choice that was made for it, such as "Color: Red". */
		return sprintf( __( '%1$s (%2$s)', 'casoware-custom-choices' ), $main->get_name(), $choice );
	}
}
