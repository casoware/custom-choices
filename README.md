# Casoware Custom Choices

Product options and accessories for WooCommerce, in which every paid or supplied choice is a real product with its own SKU, price and stock.

For shops that sell things people put together or have made for them: a lamp with a longer arm, a mug with an engraving, a bike with lights, a gift box to fill. The choices are on the product page, and the parts behind them are counted, taxed and picked like everything else in the shop.

<img src="docs/images/first-product.png" width="420" alt="The product page of a desk lamp with a longer arm, a dimmer, an engraving and a bulb, the price of each and the subtotal">

## What it does

- **Fields:** text, numbers, amounts, dropdowns, radio buttons, swatches, images, checkboxes and yes/no questions, with rules that hide, disable or require them. No dates, times or file uploads.
- **Accessories:** offered at a product, with a price of their own and, if you like, a discount on the main product.
- **Kits and boxes:** a product made of parts, or a box that the shopper fills, with a stock for every part.
- **Component-only products:** parts and services that are sold only as part of another product.
- **Cart and orders:** every choice that costs or supplies something is its own item with SKU, stock and tax. The shopper sees one product with its answers and one price. The shopper edits or removes the configured product as a whole.
- **Refunds:** refund single units or an amount of a configured product; the money is divided for you.
- **Order again:** the customer reviews an earlier configured product, at the price and stock of today, before it goes into the cart.
- **Pick lists and build sheets:** on paper or as CSV.
- **Operation:** a pause for new configured products, checks in Site Health, export and erasure of private answers, and commands for WP-CLI.
- **Import of old dropdowns:** turns option lists stored in the product field `_product_addons` into choices, one product at a time, after a price comparison, and can be taken back. Percentage and flat fees, other field types and groups for many products are not converted.

It has no guided, step-by-step builds.

**[Documentation](https://casoware.github.io/custom-choices/)**: [installation](https://casoware.github.io/custom-choices/install/), [first configuration](https://casoware.github.io/custom-choices/first-configuration/) and [limits and compatibility](https://casoware.github.io/custom-choices/limits/).

## Requirements

PHP 8.3, WordPress 7.1 and WooCommerce 11.3, or newer. Tested with WordPress 7.1.5 and WooCommerce 11.3.2, and with WordPress 7.2.0 and WooCommerce 11.4.1.

## Install

1. Download `casoware-custom-choices.zip` from the [latest release](https://github.com/casoware/custom-choices/releases/latest). GitHub's "Source code" archives do not work: they lack the compiled scripts.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the zip, install it and activate it.
3. Open **Casoware → Custom Choices** and follow the [first configuration](https://casoware.github.io/custom-choices/first-configuration/).

New versions appear on the **Plugins** screen like those of any other plugin.

## Development

You need Docker and Node 24; PHP runs in containers.

```bash
bin/composer install
bin/composer check
npm ci
npm run check
```

[CONTRIBUTING.md](CONTRIBUTING.md) has the rules for changes and the release process.

## License

[MIT](LICENSE)
