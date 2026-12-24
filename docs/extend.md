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
- A product without a catalog price stays unavailable, also when the list names it.
- A result that breaks a rule is ignored as a whole. The catalog prices apply, and the WooCommerce log says so under `casoware-custom-choices`.
- The filter runs for every calculation. Read your prices in one query and not one by one.

Price filters of WooCommerce itself, such as `woocommerce_product_get_price`, are respected as well.
