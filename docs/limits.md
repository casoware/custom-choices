# Limits and compatibility

## Status

The plugin is in development. It offers no choices to shoppers and no screens to staff yet.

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

## Not planned

- A 3D or augmented reality designer
- A booking engine
- An external storage service
- A page builder
- Subscriptions
- Recommendations from order history
