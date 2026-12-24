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
| `parts/messages.php`, `parts/summary.php` | What is wrong; the price in lines |
| `parts/removed.php` | Answers that the form had to remove, with the reasons |
| `elsewhere.php` | What a product page shows when [the form is on another page](placement.md) |

Each file gets its data in the array `$view`, which its first comment describes. Keep the names of the fields and every attribute that starts with `data-cwchoice`: the server and the script rely on them. A field for a number is named `cwchoice[numbers][...]`, which is read with the separators of the shop, and one for several answers ends in `[]`.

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
