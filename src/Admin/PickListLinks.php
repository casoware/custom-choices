<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use WC_Order;

/** The ways from the orders of WooCommerce to the pick lists: an action for chosen orders, and a button on each. */
final class PickListLinks {
	private const ACTION = 'cwchoice_pick_list';

	/** The list of orders in tables of their own, and in the table of posts. */
	private const LISTS = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	public function register(): void {
		foreach ( self::LISTS as $screen ) {
			add_filter( "bulk_actions-$screen", array( $this, 'offer' ) );
			add_filter( "handle_bulk_actions-$screen", array( $this, 'open' ), 10, 3 );
		}

		add_action( 'woocommerce_order_item_add_action_buttons', array( $this, 'button' ) );
	}

	/**
	 * @param array<string, mixed> $actions
	 * @return array<string, mixed>
	 */
	public function offer( array $actions ): array {
		return current_user_can( PickListPage::CAPABILITY ) ? $actions + array( self::ACTION => __( 'Pick lists and build sheets', 'casoware-custom-choices' ) ) : $actions;
	}

	/**
	 * WooCommerce and WordPress have checked the nonce, and go where this says.
	 *
	 * @param mixed      $url
	 * @param mixed      $action
	 * @param array<int> $ids    Of the chosen orders.
	 */
	public function open( mixed $url, mixed $action, array $ids ): mixed {
		if ( self::ACTION !== $action || array() === $ids || ! current_user_can( PickListPage::CAPABILITY ) ) {
			return $url;
		}

		$ids = array_map( absint( ... ), $ids );
		sort( $ids );

		return PickListPage::url( array( 'orders' => implode( ',', $ids ) ) );
	}

	public function button( mixed $order ): void {
		if ( ! $order instanceof WC_Order || ! current_user_can( PickListPage::CAPABILITY ) || ! in_array( $order->get_status(), OrderStatuses::chosen(), true ) ) {
			return;
		}

		printf( '<a class="button" href="%s">%s</a>', esc_url( PickListPage::url( array( 'orders' => (string) $order->get_id() ) ) ), esc_html__( 'Pick list', 'casoware-custom-choices' ) );
	}
}
