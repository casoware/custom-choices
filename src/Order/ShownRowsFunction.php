<?php
/**
 * The function for plugins that show a cart or an order in their own way. It is there from `plugins_loaded` at priority
 * 20 on, when the shop meets the requirements of the plugin.
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Order\ShownItems;
use Casoware\CustomChoices\Order\ShownRows;
use Casoware\CustomChoices\Order\SnapshotRepository;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cwchoice_shown_rows' ) ) {
	/**
	 * The rows that a shopper sees as one: a product, and then the products that are only there as its choices. Add up
	 * their amounts, and leave out a row with an empty answer.
	 *
	 * @param array<string, mixed>|WC_Order_Item $row A row of the current cart with its `key`, or an item of an order.
	 * @return list<array<string, mixed>>|list<WC_Order_Item> The row first. Only the row itself when nothing is known about
	 *                                                        it. Empty for a product that another row shows as a choice.
	 */
	function cwchoice_shown_rows( array|WC_Order_Item $row ): array {
		return is_array( $row )
			? ShownRows::of_cart( $row )
			: ShownRows::of_order( $row, new ShownItems( new SnapshotRepository() ) );
	}
}
