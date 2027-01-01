# Extend

The hooks on this page are public. Their arguments and results keep their form within a major version.

## Customer prices: `cwchoice_price_context`

Since 0.1.0. The filter gives a customer the prices of a named price list instead of the catalog prices.

```php
add_filter(
	'cwchoice_price_context',
	function ( array $price_list, array $request ): array {
		if ( ! in_array( 'trade_customer', $request['roles'], true ) ) {
			return $price_list;
		}

		return array(
			'name'   => 'trade',
			'prices' => array( 300 => '15.50' ),
		);
	},
	10,
	2
);
```

| Part of the result | Type | Rule |
|---|---|---|
| `name` | string | Up to 100 characters without control characters. Empty for the catalog prices. When it changes, shoppers have to accept their cart again. |
| `prices` | array of strings | Unit prices by product or variation ID, as decimal text in the currency of the request, with or without tax as the shop enters its prices. Not negative; extra decimals are rounded half up. Prices need a name. |

| Part of the request | Type | Meaning |
|---|---|---|
| `product_ids` | list of integers | Products and variations whose prices are needed. Other IDs in the result are ignored. |
| `user_id` | integer | 0 for a guest |
| `roles` | list of strings | Roles of the customer, sorted |
| `currency`, `decimals` | string, integer | Currency of the shop and its number of decimals |
| `tax_included` | boolean | Whether the shop enters prices with tax |
| `tax_exempt` | boolean | Whether the customer pays no tax |

- A price replaces the active price. The regular price, the stock and the sales policy stay as they are.
- An accessory that the shopper buys as [an item of its own](accessories.md) is an ordinary row of the cart. It has the price of the shop, not the one of the list.
- A product without a catalog price stays unavailable, also when the list names it.
- A result that breaks a rule is ignored as a whole. The catalog prices apply, and the WooCommerce log says so under `casoware-custom-choices`.
- The filter runs for every calculation. Read your prices in one query and not one by one.

Price filters of WooCommerce itself, such as `woocommerce_product_get_price`, are respected as well.

## Configured products in orders: `cwchoice_group_recorded_v1`

Since 0.1.0. The action tells other plugins that an order with a configured product was placed, once for each product and revision. It runs a moment later in Action Scheduler, so nothing that a listener does can disturb the checkout.

```php
add_action(
	'cwchoice_group_recorded_v1',
	function ( array $event ): void {
		if ( my_plugin_has_seen( $event['event_id'] ) ) {
			return;
		}

		$group = cwchoice_get_recorded_group( $event['order_id'], $event['group_id'] );

		foreach ( $group['lines'] ?? array() as $line ) {
			my_plugin_plan( $line['product_id'], $line['variation_id'], $line['units'] );
		}
	}
);
```

| Part of the event | Type | Meaning |
|---|---|---|
| `event_id` | string | UUID, always the same for the same event |
| `site_id` | integer | Site in a network, otherwise 1 |
| `order_id`, `group_id` | integer, string | The order and the configured product in it |
| `group_revision` | integer | A higher number for the same group replaces a lower one |
| `item_ids` | list of integers | Order items of the group, the main product first |

- **The same event can come again.** When any listener throws an error, all of them get the event again after 1 minute, 10 minutes, 1 hour, 6 hours and 1 day. Then the plugin gives up and writes to the WooCommerce log. Compare `event_id`.
- Events can arrive in another order than they happened.
- The order may not be paid yet. The event says what was ordered, not that it can be made or sent.

`cwchoice_get_recorded_group( int $order_id, string $group_id )` returns the products and the answers, or `null`. In a request, the user has to be the customer of the order or staff who may edit it. A scheduled action needs no user.

| Part of the result | Meaning |
|---|---|
| `version` | 1. New parts can be added without a new number |
| `order_id`, `group_id`, `group_revision` | As in the event |
| `lines` | The main product first. Each has `path` (its place, unique in the group), `role`, `item_id` (`null` when staff removed the item), `product_id`, `variation_id` (`null` without one), `attributes`, `sku`, `name`, `units` and `fulfillment` (`installed`, `loose`, `virtual`, or `null` for the main product), all as ordered |
| `answers` | Each has `path`, `label`, `type`, `outcome`, `value` and `labels` |

Private answers, prices and customer data are not part of it. An accessory that became [an item of its own](accessories.md) is not either: it is an ordinary item of the order.

## Work orders: `cwchoice_work_order_v1`

Since 0.1.0. The action tells other plugins that there is something to pick and to build, and every correction of it: once for each [revision of an order](picking.md#when-an-order-changes-the-revision). It covers orders with a configured product, as soon as they have one of the [statuses for pick lists](operate.md), and the ordinary products in them. It runs a moment later in Action Scheduler. The plugin sends nothing to anybody; that is up to the listener.

```php
add_action(
	'cwchoice_work_order_v1',
	function ( array $event ): void {
		if ( my_plugin_has_seen( $event['event_id'] ) ) {
			return;
		}

		$work_order = cwchoice_get_work_order( $event['order_id'] );

		if ( null !== $work_order && $work_order['revision'] === $event['revision'] ) {
			my_plugin_send( $work_order, 'corrected' === $event['event_type'] );
		}
	}
);
```

| Part of the event | Type | Meaning |
|---|---|---|
| `event_id` | string | UUID made of the order, the revision and the type. Always the same for the same event |
| `event_type` | string | `created` for revision 1, `corrected` for every later one |
| `site_id` | integer | Site in a network, otherwise 1 |
| `order_id` | integer | The order |
| `revision` | integer | A higher number replaces a lower one |

- **The same event can come again**, and events can arrive in another order than they happened, as described [above](#configured-products-in-orders-cwchoice_group_recorded_v1). Compare `event_id` and `revision`.
- A second attempt to pay, a new status and a change in the catalog are no event.
- An order that is cancelled, or gets another status that is not one for pick lists, has no event here. Listen to `woocommerce_order_status_changed` of WooCommerce to stop the work.
- An order of ordinary products only has no event: the plugin leaves such purchases alone. Its revision is counted when somebody prints it or asks for it.
- An order from before this version gets its first event the next time that it is changed. One that was changed in the two days before the daily job runs gets it from that job, without another change.
- When the server ends a request in the middle, for example during a refund, the change is stored and nobody has told of it yet. The daily job of the plugin looks at every order that was changed in the last two days, and sends the event that is missing. Until then, [the route](api.md#work-orders) and the pick list have the new revision already. One case is still missed until the order is changed again: a refund was deleted, or an item was stored without its order, and the request ended right then.

`cwchoice_get_work_order( int $order_id )` returns the order as it is now, with the parts of the [route for work orders](api.md#work-orders), or `null` when it is not one to work on. When its revision is higher than the one of the event, another event follows. In a request, the user has to be staff who may edit the order. A scheduled action needs no user. Private answers are part of it.

## What a shopper sees as one row: `cwchoice_shown_rows()`

Since 0.1.0. A product that comes with an answer is a line of its own in the cart and in the order, and the shopper sees it [as a choice of the main product](cart.md). Ask this function when you show a cart or an order to a customer, or count what they see:

```php
foreach ( WC()->cart->get_cart() as $row ) {
	$rows = cwchoice_shown_rows( $row );

	if ( array() !== $rows ) {
		my_plugin_show( $rows[0], array_sum( array_column( $rows, 'line_total' ) ) );
	}
}
```

`cwchoice_shown_rows( array|WC_Order_Item $row )` takes a row of the cart or an item of an order, and returns a list of the same kind:

| Row | Result |
|---|---|
| A main product | Itself first, then what is shown as its choices |
| A choice | An empty list |
| Any other, also an accessory, a part of a kit or what a question [shows as an item](fields.md#what-every-field-can-have) | Only itself |

It changes nothing. A row of the cart needs its `key`; one that is not in the cart comes back alone, and so does every item of an order from before the shop showed answers as choices.

## Templates

Since 0.1.0. A theme can replace each part of the form with a file of the same name in its folder `casoware-custom-choices/`.

| Template | Shows |
|---|---|
| `configurator.php` | The frame: messages, controls, price |
| `fields/text.php` | A short text, an email address or a web address |
| `fields/textarea.php`, `fields/number.php`, `fields/select.php`, `fields/toggle.php` | A long text; a number or an amount; a list; a yes or no |
| `fields/options.php` | Radio buttons, checkboxes, swatches and images |
| `fields/slot.php` | Products to choose from |
| `fields/display.php` | Titles, texts, images and lines between the controls |
| `parts/label.php`, `parts/foot.php` | Name of a control; help, reason and error below it |
| `parts/hint.php` | What an answer may be, and what it costs |
| `parts/asks.php` | Attributes of a product that comes with a choice, such as its color |
| `parts/details.php` | Quantity and questions of a chosen product |
| `parts/messages.php`, `parts/summary.php` | What is wrong; the price and its notes |
| `parts/removed.php` | Answers that the form had to remove, with the reasons, and numbers that are others now |
| `parts/changes.php` | What is different since the order that is [repeated](orders.md#order-again) |
| `reorder.php` | Above the cart: configured products of an earlier order that wait for a review |
| `elsewhere.php` | What a product page shows when [the form is on another page](placement.md) |
| `paused.php` | In place of the choices while [new configurations are paused](operate.md) |
| `on-hold.php` | In place of the choices while a definition that brings needed parts [is paused](operate.md#pause-or-remove-one-definition) |

Each file gets its data in the array `$view`, which its first comment describes. Keep the names of the fields and every attribute that starts with `data-cwchoice`: the server and the script rely on them. A field for a number is named `cwchoice[numbers][...]`, which is read with the separators of the shop, and one for several answers ends in `[]`.

In `fields/options.php`, `columns` is the width of a column in characters, or 0 when each option has a row.

`parts/summary.php` shows the price without its lines. They are in `$view['summary']['lines']` for a theme that wants them, as in the [quote](api.md#quote). The script writes the total, its title and its notes into the elements with `data-cwchoice-total`, `-title`, `-suffix` and `-notes`, and no lines: a theme that shows them updates them with the event `cwchoice:quote`.

## Events in the browser

Since 0.1.0. The element with the attribute `data-cwchoice-configurator` sends these events. They bubble, and `event.detail.version` is 1. They inform and cannot change a price.

| Event | When | In `event.detail` |
|---|---|---|
| `cwchoice:ready` | The form reacts to changes | |
| `cwchoice:changed` | The shopper changed a choice | `selection` |
| `cwchoice:invalidated` | The price on the page is out of date | |
| `cwchoice:quote` | A new price, or what is still missing | `quote`, as the [quote route](api.md#quote) answers |
| `cwchoice:committed` | The product is in the cart | `selection` |

After an add, the events of WooCommerce follow, so that a mini-cart shows the new content.
