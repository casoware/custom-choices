# Limits and compatibility

## Status

The plugin is in development. It has no screens for staff yet, so choices cannot be set up without code. Orders do not show yet which items belong together.

## Compatibility

| | Required | Highest version named |
|---|---|---|
| PHP | 8.3 | 8.5 (static checks and unit tests) |
| WordPress | 7.1 | 7.2 |
| WooCommerce | 11.3 | 11.4 |

The plugin does not yet declare compatibility with High-Performance Order Storage or with the Cart and Checkout blocks, so WooCommerce may list it as untested with those features. The declarations follow once tests on a running store pass.

## Products

- Every product and variation that is sold through a choice needs a SKU that no other product uses. A variation without its own SKU uses the one of its parent product. Extensions that give several products the same SKU on purpose, for example one per language, are not supported.
- A unit price with more decimals than the currency is rounded half up before it is multiplied. WooCommerce rounds the row total instead, so the two can differ by a few cents for such prices.
- Only simple and variable products can be hosts or choices.
- Attributes that a single product has on its own must be stored in the format that WooCommerce has used since version 2.4. Saving an old product once converts it.

## Product form

- Lists, yes or no, short texts and products to add have a control. Other kinds of questions are not shown yet.
- The Add to Cart + Options block needs JavaScript to choose a variation. Without JavaScript, use the classic add form for products with variations.
- A page with the price of a shopper is never cached. The product page itself can be cached for guests.
- For each visitor, the shop answers up to 60 price requests, 60 requests for controls and 30 changes of the cart per minute. Visitors without a session share 600 per address and minute. The address is the one of the connection: headers of a proxy do not count.

## Cart

- A configured product is added, changed and removed as a whole. When something fails, the cart is put back as it was. What another extension did in the meantime outside the cart, for example a message that it sent when an item was added, cannot be undone.
- Every row of a configured product is charged what the shopper was shown. When another extension changes such a price in the cart afterwards, the checkout stays closed for that product instead of charging another amount. The log names the product group.
- A price that goes down is applied with a notice. A price that goes up, or a choice that is no longer available, closes the checkout until the shopper agrees or changes the product.
- WooCommerce does not protect a cart that two browser tabs change with its own controls at the same moment: the last one wins. The configured products in it are complete either way.

## Not planned

- A 3D or augmented reality designer
- A booking engine
- An external storage service
- A page builder
- Subscriptions
- Recommendations from order history
